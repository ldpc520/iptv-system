<?php
// 频道播放代理：play.php?token=会员token&ch=频道ID
// 订阅里每条频道都是这个地址，真实源地址不下发。校验 token/会员到期/频道启用后，
// 服务端带 UA/Referer 抓源：m3u8 重写分片/key/子列表为本站签名地址再输出，
// 其他直播流（flv/ts/mp4）流式转发。分片地址只接受本站 HMAC 签名的（seg 参数），
// 不接受任意 url，防拿服务器当 SSRF 跳板。
// 取舍：转发会吃服务器带宽（每个观众一份流量），但真实源不暴露；302 省带宽但源地址立刻泄露，故不用。
require __DIR__ . '/core/app.php';
security_headers();
header('X-Robots-Tag: noindex, nofollow');
set_time_limit(0);
ignore_user_abort(false);

function play_fail(int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg . "\n");
}

$token = trim($_GET['token'] ?? '');
if ($token === '' || rate_limited('play_bad:' . client_ip(), 60, 600, false)) {
    play_fail(403, '播放地址无效');
}
$m = q1("SELECT * FROM members WHERE token=?", [$token]);
if (!$m) { rate_limited('play_bad:' . client_ip(), 60, 600); play_fail(403, '播放地址无效：token 不存在或已被重置'); }
if ((int)$m['status'] !== 1) play_fail(403, '账号已被禁用');
if (!$m['expire_at'] || strtotime($m['expire_at']) <= time()) play_fail(403, '会员已到期，续期后恢复播放');
if (member_ip_over_limit($m)) play_fail(403, '该订阅使用的 IP 数已达上限，如本人使用请联系管理员');

$ua = trim(setting('global_ua'));
$referer = '';
$channelId = 0;
if (isset($_GET['seg'])) {
    $seg = seg_verify((string)$_GET['seg']);
    if (!$seg || $seg['member_id'] !== (int)$m['id']) play_fail(403, '分片地址无效或已过期，请重新打开频道');
    $url = $seg['url'];
} else {
    $channelId = (int)($_GET['ch'] ?? 0);
    $ch = $channelId ? q1("SELECT ch.*, c.enabled cat_enabled FROM channels ch LEFT JOIN categories c ON c.id=ch.cat_id WHERE ch.id=?", [$channelId]) : null;
    if (!$ch || (int)$ch['enabled'] !== 1 || ((int)$ch['cat_id'] !== 0 && (int)$ch['cat_enabled'] !== 1)) {
        play_fail(404, '频道不存在或已停用');
    }
    $url = $ch['url'];
    if (trim($ch['ua']) !== '') $ua = trim($ch['ua']);
    $referer = trim($ch['referer'] ?? '');
    ex("UPDATE members SET play_count=play_count+1, last_play_at=?, last_play_ip=? WHERE id=?", [now(), client_ip(), $m['id']]);
    ex("INSERT INTO play_logs(member_id,channel_id,ip,created_at) VALUES(?,?,?,?)", [$m['id'], $channelId, client_ip(), now()]);
}
if (!preg_match('#^https?://#i', $url)) play_fail(400, '该频道不是 HTTP 源，无法代理播放');
if (!proxy_url_allowed($url)) play_fail(403, '源地址被安全策略拦截（内网地址需管理员在设置里放行）');
if (!function_exists('curl_init')) play_fail(500, '服务器 PHP 未开启 curl 扩展，无法代理播放');
if ($ua === '') $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/';
$segUrl = fn(string $u): string => $base . 'play.php?token=' . $token . '&seg=' . urlencode(seg_sign($u, (int)$m['id']));

function resolve_url(string $base, string $rel): string {
    if (preg_match('#^https?://#i', $rel)) return $rel;
    $p = parse_url($base);
    $root = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($rel, '//')) return $p['scheme'] . ':' . $rel;
    if (str_starts_with($rel, '/')) return $root . $rel;
    $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');
    $path = $dir . $rel;
    // 处理 ../ 和 ./
    $parts = [];
    foreach (explode('/', $path) as $seg) {
        if ($seg === '..') array_pop($parts);
        elseif ($seg !== '.') $parts[] = $seg;
    }
    return $root . implode('/', $parts);
}
function rewrite_playlist(string $body, string $finalUrl, callable $segUrl): string {
    $lines = preg_split('/\r\n|\r|\n/', $body);
    foreach ($lines as &$line) {
        $t = trim($line);
        if ($t === '') continue;
        if ($t[0] === '#') {
            // #EXT-X-KEY / #EXT-X-MAP / #EXT-X-MEDIA 等的 URI="..."
            $line = preg_replace_callback('/URI="([^"]+)"/', fn($mm) => 'URI="' . $segUrl(resolve_url($finalUrl, $mm[1])) . '"', $line);
        } else {
            $line = $segUrl(resolve_url($finalUrl, $t));
        }
    }
    return implode("\n", $lines);
}

$headers = ['Accept-Encoding: identity'];
if (!empty($_SERVER['HTTP_RANGE'])) $headers[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
$status = 0; $respHeaders = [];
$mode = null; // 'playlist' 缓冲重写 | 'stream' 直接转发
$buffer = ''; $sentHeaders = false;
$sendStreamHeaders = function () use (&$status, &$respHeaders, &$sentHeaders) {
    if ($sentHeaders) return;
    $sentHeaders = true;
    http_response_code($status ?: 200);
    foreach (['content-type', 'content-length', 'content-range', 'accept-ranges'] as $k) {
        if (!empty($respHeaders[$k])) header(ucwords($k, '-') . ': ' . $respHeaders[$k]);
    }
};
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS => 5,
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 0,
    CURLOPT_LOW_SPEED_LIMIT => 512,
    CURLOPT_LOW_SPEED_TIME => 60,
    CURLOPT_USERAGENT => $ua,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_ENCODING => '',
    CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$status, &$respHeaders) {
        $t = trim($line);
        if (preg_match('#^HTTP/#', $t)) { $respHeaders = []; $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); }
        elseif (str_contains($t, ':')) {
            [$k, $v] = explode(':', $t, 2);
            $respHeaders[strtolower(trim($k))] = trim($v);
        }
        return strlen($line);
    },
    CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$mode, &$buffer, &$status, &$respHeaders, $sendStreamHeaders, $url) {
        if ($mode === null) {
            $ct = strtolower($respHeaders['content-type'] ?? '');
            $isPlaylist = str_contains($ct, 'mpegurl') || str_contains($ct, 'm3u')
                || str_starts_with(ltrim($data, "\xEF\xBB\xBF \t\r\n"), '#EXTM3U');
            $mode = ($isPlaylist && $status >= 200 && $status < 300) ? 'playlist' : 'stream';
            if ($mode === 'stream') $sendStreamHeaders();
        }
        if ($mode === 'playlist') {
            $buffer .= $data;
            if (strlen($buffer) > 4194304) return 0; // 播放列表异常大，中止
        } else {
            echo $data;
            if (ob_get_level()) ob_flush();
            flush();
            if (connection_aborted()) return 0;
        }
        return strlen($data);
    },
]);
if ($referer !== '') curl_setopt($ch, CURLOPT_REFERER, $referer);
$ok = curl_exec($ch);
$errno = curl_errno($ch);
$finalUrl = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL) ?: $url;
curl_close($ch);

if ($mode === 'playlist') {
    if (!$ok || $buffer === '') play_fail(502, '源站抓取失败，请稍后重试');
    http_response_code(200);
    header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
    echo rewrite_playlist($buffer, $finalUrl, $segUrl);
} elseif ($mode === null) {
    play_fail(502, '源站连接失败（' . ($errno ?: '无响应') . '），请稍后重试');
}
