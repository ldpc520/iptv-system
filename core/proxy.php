<?php
// 源地址保护代理核心（v1.3.2）：play.php 播放转发 + 后台频道测试共用。
// 设计要点：
// - 超时分段：连接 15 秒、首字节 25 秒、播放列表总 30 秒；直播流不断流就不掐（低速 256B/s 持续 45 秒才断）。
//   旧版连接 10 秒且无首字节概念，慢源/单播源直接 502（curl 28）。
// - 失败重试一次：连接超时/拒绝/接收中断且还没向播放器发字节时，自动再试一次（含证书错误时降级，见下）。
// - TLS：默认校验证书；源站证书过期/自签导致校验失败时，若设置允许（默认开）降级不校验重试一次。
//   取舍：频道地址是管理员自己填的，降级主要防中间人换源，风险远小于会员订阅泄露；介意可在设置关掉。
// - gzip：让 curl 自动解压（旧版一边发 Accept-Encoding: identity 一边开解压，自相矛盾）。
// - m3u8 按内容识别（#EXTM3U），不只看后缀/Content-Type；分片/key/子列表 URI 全部重写为本站签名地址。
// - 错误分级：会员只看简短提示（不泄露源地址）；管理员测试和日志能看到分类原因（DNS/超时/TLS/403…）。

function proxy_error_info(int $errno, int $status, string $curlErr = ''): array {
    // 返回 [分类, 管理员说明, 会员提示]
    if ($status >= 400) {
        $hint = $status === 403 ? '源站拒绝访问（403），多半是 UA/Referer 不对或源站封了服务器 IP'
            : ($status === 404 ? '源站返回 404，地址可能已失效或过期' : "源站返回 HTTP $status");
        return ['http', $hint, '该频道暂时无法播放（源站拒绝）'];
    }
    switch ($errno) {
        case 6:  return ['dns', '域名解析失败（DNS），源地址域名可能写错或已失效', '该频道暂时无法播放'];
        case 7:  return ['connect', '连不上源站（连接被拒/无路由）。可能是运营商单播/内网源，云服务器在网外连不上，建议该频道设「强制直连」', '该频道暂时无法播放'];
        case 28: return ['timeout', '连接源站超时。可能是运营商单播/内网源（只认网内地址，云服务器连不上），建议该频道设「强制直连」；也可能是源站太慢或封了服务器 IP', '该频道暂时无法播放（源站无响应）'];
        case 35: case 51: case 58: case 59: case 60: case 77: case 83:
            return ['tls', 'TLS/证书错误（' . $errno . '），源站证书可能过期或自签。可在设置里开启「代理忽略源站证书错误」', '该频道暂时无法播放'];
        case 47: return ['redirect', '源站重定向次数过多', '该频道暂时无法播放'];
        case 56: case 52: case 18:
            return ['recv', '接收数据中断（源站中途断开）', '该频道暂时无法播放'];
        case 3:  return ['url', '源地址格式不对', '该频道暂时无法播放'];
        default: return ['other', '抓取失败（curl ' . $errno . ($curlErr !== '' ? '：' . $curlErr : '') . '）', '该频道暂时无法播放'];
    }
}

function proxy_log(string $event, int $channelId, int $memberId, string $url, int $errno, int $status, int $ms, string $note = ''): void {
    // 脱敏：只记源站域名，不记完整地址、更不记会员 token
    $host = parse_url($url, PHP_URL_HOST) ?: '-';
    $line = date('Y-m-d H:i:s') . " $event ch=$channelId member=$memberId host=$host errno=$errno http=$status {$ms}ms"
        . ($note !== '' ? ' ' . $note : '') . "\n";
    $file = dirname(__DIR__) . '/data/play-proxy.log';
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    if (@filesize($file) > 1048576) { // 1MB 轮转，只留尾部
        $tail = array_slice(file($file) ?: [], -200);
        @file_put_contents($file, implode('', $tail), LOCK_EX);
    }
}

function resolve_url(string $base, string $rel): string {
    $rel = trim($rel);
    if (preg_match('#^https?://#i', $rel)) return $rel;
    $p = parse_url($base);
    $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (strpos($rel, '//') === 0) return $p['scheme'] . ':' . $rel;
    // 拆出相对地址自带的 query，原样保留
    $query = '';
    $qpos = strpos($rel, '?');
    if ($qpos !== false) { $query = substr($rel, $qpos); $rel = substr($rel, 0, $qpos); }
    if ($rel === '') return $root . ($p['path'] ?? '/') . $query; // 只有 ?query 的相对地址
    if ($rel[0] === '/') $path = $rel;
    else {
        $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');
        $path = $dir . $rel;
    }
    $parts = [];
    foreach (explode('/', $path) as $seg) {
        if ($seg === '..') array_pop($parts);
        elseif ($seg !== '.') $parts[] = $seg;
    }
    $joined = implode('/', $parts);
    if ($joined === '' || $joined[0] !== '/') $joined = '/' . $joined;
    return $root . $joined . $query;
}

function rewrite_playlist(string $body, string $finalUrl, callable $segUrl): string {
    $lines = preg_split('/\r\n|\r|\n/', $body);
    foreach ($lines as &$line) {
        $t = trim($line);
        if ($t === '') continue;
        if ($t[0] === '#') {
            // #EXT-X-KEY / #EXT-X-MAP / #EXT-X-MEDIA / #EXT-X-I-FRAME-STREAM-INF 等的 URI="..."（含单引号写法）
            $line = preg_replace_callback('/URI=(?:"([^"]+)"|\'([^\']+)\')/', function ($mm) use ($segUrl, $finalUrl) {
                $u = $mm[1] !== '' ? $mm[1] : $mm[2];
                return 'URI="' . $segUrl(resolve_url($finalUrl, $u)) . '"';
            }, $line);
        } else {
            $line = $segUrl(resolve_url($finalUrl, $t));
        }
    }
    return implode("\n", $lines);
}

function proxy_is_playlist(string $contentType, string $head, string $url): bool {
    $ct = strtolower($contentType);
    if (strpos($ct, 'mpegurl') !== false || strpos($ct, 'm3u') !== false) return true;
    $h = ltrim($head, "\xEF\xBB\xBF \t\r\n");
    if (strpos($h, '#EXTM3U') === 0) return true; // 按内容认，不看后缀
    return false;
}

// 一次抓取尝试。$onData(status, headers, chunk): 返回 false 中止。
// 返回 [errno, status, headers, finalUrl, ms, curlErr, redirects]
function proxy_attempt(string $url, string $ua, string $referer, bool $insecureTls, callable $onHeader, callable $onData, ?callable $shouldAbort = null): array {
    $headers = [];
    if (!empty($_SERVER['HTTP_RANGE']) && ($GLOBALS['__proxy_forward_range'] ?? false)) {
        $headers[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
    }
    $ch = curl_init($url);
    $opts = [
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 10,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 0, // 总时长靠首字节/低速/播放列表期限控制，直播流不能掐总时长
        CURLOPT_LOW_SPEED_LIMIT => 256,
        CURLOPT_LOW_SPEED_TIME => 45,
        CURLOPT_USERAGENT => $ua,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_ENCODING => '', // 自动 gzip 解压（带 Range 时 curl 不会发 gzip 接受头，见下）
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_HEADERFUNCTION => $onHeader,
        CURLOPT_WRITEFUNCTION => function ($ch, string $data) use ($onData) {
            return $onData($data) ? strlen($data) : 0;
        },
    ];
    if ($insecureTls) { $opts[CURLOPT_SSL_VERIFYPEER] = false; $opts[CURLOPT_SSL_VERIFYHOST] = 0; }
    if (setting('proxy_ipv4', '0') === '1' && defined('CURL_IPRESOLVE_V4')) $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
    if ($shouldAbort) {
        $opts[CURLOPT_NOPROGRESS] = false;
        $opts[CURLOPT_PROGRESSFUNCTION] = function () use ($shouldAbort) { return $shouldAbort() ? 1 : 0; };
    }
    curl_setopt_array($ch, $opts);
    if ($referer !== '') curl_setopt($ch, CURLOPT_REFERER, $referer);
    $t0 = microtime(true);
    curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $final = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $url;
    $redirects = (int)curl_getinfo($ch, CURLINFO_REDIRECT_COUNT);
    curl_close($ch);
    return [$errno, $status, $final, (int)round((microtime(true) - $t0) * 1000), $err, $redirects];
}

function proxy_retryable(int $errno): bool {
    return in_array($errno, [7, 28, 52, 56, 18], true); // 连接被拒/超时/空响应/接收中断
}
function proxy_tls_errno(int $errno): bool {
    return in_array($errno, [35, 51, 58, 59, 60, 77, 83], true);
}

// 探测抓取（后台测试用）：只取前 64KB，带重试与证书降级，返回结构化结果
function proxy_probe(string $url, string $ua, string $referer): array {
    $result = ['ok' => false, 'status' => 0, 'content_type' => '', 'final_host' => '', 'ms' => 0,
        'errno' => 0, 'error_cat' => '', 'error_msg' => '', 'is_playlist' => false,
        'segments' => 0, 'redirects' => 0, 'tls_fallback' => false, 'retried' => false, 'bytes' => 0, 'body' => '', 'final_url' => ''];
    if (!preg_match('#^https?://#i', $url)) {
        $result['error_cat'] = 'url'; $result['error_msg'] = '不是 HTTP 源，代理/测试只支持 http/https';
        return $result;
    }
    if (!proxy_url_allowed($url)) {
        $result['error_cat'] = 'blocked';
        $result['error_msg'] = '源地址被安全策略拦截（内网/保留地址）。自家 udpxy 等内网源要在设置里开「允许内网源」；运营商单播源服务器连不上，建议该频道设「强制直连」';
        return $result;
    }
    $insecure = false;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $status = 0; $respHeaders = []; $body = ''; $capped = false;
        $onHeader = function ($ch, string $line) use (&$status, &$respHeaders) {
            $t = trim($line);
            if (preg_match('#^HTTP/#', $t)) { $respHeaders = []; $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); }
            elseif (strpos($t, ':') !== false) { [$k, $v] = explode(':', $t, 2); $respHeaders[strtolower(trim($k))] = trim($v); }
            return strlen($line);
        };
        $onData = function (string $data) use (&$body, &$capped) {
            $body .= $data;
            if (strlen($body) >= 65536) { $capped = true; return false; }
            return true;
        };
        $t0 = microtime(true);
        $abort = function () use (&$body, $t0) {
            // 首字节 20 秒 / 探测总 25 秒
            return ($body === '' && microtime(true) - $t0 > 20) || (microtime(true) - $t0 > 25);
        };
        [$errno, $status2, $final, $ms, $err, $redirects] = proxy_attempt($url, $ua, $referer, $insecure, $onHeader, $onData, $abort);
        if ($capped && $errno === 23) $errno = 0; // 主动截断不算失败
        if ($errno === 42 && $body === '') $errno = 28; // 首字节超时归类为超时
        $result = array_merge($result, ['status' => $status2 ?: $status, 'ms' => $ms, 'errno' => $errno,
            'content_type' => $respHeaders['content-type'] ?? '', 'final_host' => parse_url($final, PHP_URL_HOST) ?: '',
            'redirects' => $redirects, 'bytes' => strlen($body), 'tls_fallback' => $insecure, 'retried' => $attempt > 0, 'body' => $body, 'final_url' => $final]);
        if ($errno === 0 && $result['status'] >= 200 && $result['status'] < 400) {
            $result['ok'] = true;
            $result['is_playlist'] = proxy_is_playlist($result['content_type'], $body, $final);
            if ($result['is_playlist']) {
                $n = 0;
                foreach (preg_split('/\r\n|\r|\n/', $body) as $line) {
                    $t = trim($line);
                    if ($t !== '' && $t[0] !== '#') $n++;
                }
                $result['segments'] = $n;
            }
            return $result;
        }
        // 证书错误 -> 降级不校验重试（设置允许时）
        if (proxy_tls_errno($errno) && !$insecure && setting('proxy_tls_fallback', '1') === '1') { $insecure = true; continue; }
        // 连接类失败 -> 重试一次
        if (proxy_retryable($errno) && $attempt === 0 && !($lightMode && $errno === 28)) continue;
        break;
    }
    [$cat, $msg] = proxy_error_info($result['errno'], $result['status']);
    $result['error_cat'] = $cat; $result['error_msg'] = $msg;
    return $result;
}

// 播放转发：成功时直接输出并返回 true；失败（且还没输出字节）返回 [errno,status,ms]
function proxy_serve(string $url, string $ua, string $referer, callable $segUrl, bool $lightMode = false): array {
    $insecure = false;
    $last = [0, 0, 0];
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $status = 0; $respHeaders = []; $mode = null; $buffer = ''; $pending = '';
        $sentHeaders = false; $sentBytes = 0; $t0 = microtime(true);
        $sendStreamHeaders = function () use (&$status, &$respHeaders, &$sentHeaders) {
            if ($sentHeaders) return;
            $sentHeaders = true;
            http_response_code($status ?: 200);
            foreach (['content-type', 'content-range', 'accept-ranges'] as $k) {
                if (!empty($respHeaders[$k])) header(ucwords($k, '-') . ': ' . $respHeaders[$k]);
            }
            // gzip 解压后长度对不上，只在未压缩时透传 content-length
            if (!empty($respHeaders['content-length']) && empty($respHeaders['content-encoding'])) {
                header('Content-Length: ' . $respHeaders['content-length']);
            }
        };
        $onHeader = function ($ch, string $line) use (&$status, &$respHeaders) {
            $t = trim($line);
            if (preg_match('#^HTTP/#', $t)) { $respHeaders = []; $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); }
            elseif (strpos($t, ':') !== false) { [$k, $v] = explode(':', $t, 2); $respHeaders[strtolower(trim($k))] = trim($v); }
            return strlen($line);
        };
        $decide = function () use (&$mode, &$pending, &$buffer, &$status, &$respHeaders, $sendStreamHeaders, $url, $lightMode) {
            // 攒够首字节再按内容判定是不是播放列表（#EXTM3U 可能被拆在两个包里）
            $head = ltrim($pending, "\xEF\xBB\xBF \t\r\n");
            if (strlen($head) < 7 && strpos($pending, "\n") === false) return; // 还不够判定
            $isPlaylist = $status >= 200 && $status < 300
                && proxy_is_playlist($respHeaders['content-type'] ?? '', $pending, $url);
            $mode = $isPlaylist ? 'playlist' : 'stream';
            if ($mode === 'playlist') $buffer = $pending;
            elseif ($lightMode) { /* 轻量模式不转发视频流，中止后 302 直连 */ }
            else { $sendStreamHeaders(); echo $pending; if (ob_get_level()) ob_flush(); flush(); }
            $pending = '';
        };
        $onData = function (string $data) use (&$mode, &$buffer, &$pending, &$sentBytes, $decide, $lightMode) {
            if ($mode === null) {
                $pending .= $data;
                $decide();
                if ($mode === 'stream' && $lightMode) return false; // 中止抓取，改走 302
                if ($mode === 'stream') $sentBytes += strlen($data);
                return true;
            }
            if ($mode === 'playlist') {
                $buffer .= $data;
                return strlen($buffer) <= 4194304; // 播放列表异常大则中止
            }
            echo $data; $sentBytes += strlen($data);
            if (ob_get_level()) ob_flush();
            flush();
            return !connection_aborted();
        };
        $abort = function () use (&$mode, &$sentBytes, &$pending, $t0, $lightMode) {
            $elapsed = microtime(true) - $t0;
            // 轻量模式失败要尽快降级 302，首字节只等 12 秒；全代理给足 25 秒
            if ($sentBytes === 0 && $pending === '' && $elapsed > ($lightMode ? 12 : 25)) return true;
            if ($mode === 'playlist' && $elapsed > ($lightMode ? 20 : 30)) return true;
            return false;
        };
        [$errno, $status2, $final, $ms, $err, $redirects] = proxy_attempt($url, $ua, $referer, $insecure, $onHeader, $onData, $abort);
        $status = $status2 ?: $status;
        if ($mode === null && $pending !== '' && $errno === 0 && $status >= 200 && $status < 300) {
            // 数据太少没触发判定就结束了（如极短的播放列表）：按内容补判定一次
            if (proxy_is_playlist($respHeaders['content-type'] ?? '', $pending, $url)) { $mode = 'playlist'; $buffer = $pending; }
            elseif ($lightMode) { $mode = 'stream'; }
            else { $mode = 'stream'; $sendStreamHeaders(); echo $pending; $sentBytes += strlen($pending); }
            $pending = '';
        }
        if ($errno === 42 && $sentBytes === 0 && $mode !== 'playlist') $errno = 28;
        $last = [$errno, $status, $ms];

        if ($mode === 'playlist') {
            if ($errno === 0 && $buffer !== '') {
                http_response_code(200);
                header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
                echo rewrite_playlist($buffer, $final, $segUrl);
                return [0, 200, $ms];
            }
            // 播放列表抓一半失败：还没输出，可重试
            if (proxy_tls_errno($errno) && !$insecure && setting('proxy_tls_fallback', '1') === '1') { $insecure = true; continue; }
            if (proxy_retryable($errno) && $attempt === 0 && !($lightMode && $errno === 28)) continue;
            return $last;
        }
        if ($mode === 'stream' && $lightMode && $status >= 200 && $status < 400) {
            return [-1, $status, $ms]; // 轻量模式：调用方 302 到源站，不转发流量
        }
        if ($mode === 'stream' && $sentBytes > 0) {
            return [$errno, $status, $ms]; // 已开始转发，成败都只能到此为止
        }
        // 还没输出任何字节：HTTP 错误或连接失败，决定重试还是报错
        if ($status >= 400) return $last;
        if (proxy_tls_errno($errno) && !$insecure && setting('proxy_tls_fallback', '1') === '1') { $insecure = true; continue; }
        if (proxy_retryable($errno) && $attempt === 0 && !($lightMode && $errno === 28)) continue;
        if ($errno === 0 && $status >= 200 && $status < 300) {
            // 源站 200 但没给数据（空响应）
            return [52, $status, $ms];
        }
        return $last;
    }
    return $last;
}
