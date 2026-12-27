<?php
// 频道播放代理：play.php?sig=签名（HMAC 绑定会员+频道+过期时间，拉订阅时现生成，
// 有效期后台可调默认 6 小时）。会员 token 不出现在地址里，地址被转发过期自动失效。
// 开启源地址保护（全局或频道强制代理）时，订阅里每条频道都是这个地址，真实源不下发。
// 校验 token/会员到期/频道启用后，服务端带 UA/Referer 抓源：m3u8 重写分片/key/子列表为
// 本站签名地址再输出，其他直播流流式转发。分片只接受本站 HMAC 签名（seg 参数），防 SSRF 跳板。
// 注意：运营商单播源（联通/电信单播）只认网内地址，云服务器在网外连不上会超时，
// 这类频道在后台设「强制直连」，订阅里直接给真实地址，播放器在网内播。
require __DIR__ . '/core/app.php';
require __DIR__ . '/core/proxy.php';
security_headers();
header('X-Robots-Tag: noindex, nofollow');
set_time_limit(0);
ignore_user_abort(false);
$GLOBALS['__proxy_forward_range'] = true; // 分片/点播的 Range 请求透传给源站

function play_fail(int $code, string $msg): void {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg . "\n");
}

$ua = trim(setting('global_ua'));
$referer = '';
$channelId = 0;
$m = null;
if (isset($_GET['seg'])) {
    $seg = seg_verify((string)$_GET['seg']);
    if (!$seg) {
        rate_limited('play_bad:' . client_ip(), 60, 600);
        play_fail(403, '分片地址无效或已过期，请重新打开频道');
    }
    $m = q1("SELECT * FROM members WHERE id=?", [$seg['member_id']]);
    $url = $seg['url'];
} elseif (isset($_GET['sig'])) {
    if (rate_limited('play_bad:' . client_ip(), 60, 600, false)) play_fail(403, '播放地址无效');
    $sig = play_verify((string)$_GET['sig']);
    if (!$sig) {
        rate_limited('play_bad:' . client_ip(), 60, 600);
        play_fail(403, '播放地址已过期或无效，请重新拉取订阅获取新地址');
    }
    $m = q1("SELECT * FROM members WHERE id=?", [$sig['member_id']]);
    $channelId = $sig['channel_id'];
    $ch = q1("SELECT ch.*, c.enabled cat_enabled, c.protect_mode cat_protect_mode FROM channels ch LEFT JOIN categories c ON c.id=ch.cat_id WHERE ch.id=?", [$channelId]);
    if (!$ch || (int)$ch['enabled'] !== 1 || ((int)$ch['cat_id'] !== 0 && (int)$ch['cat_enabled'] !== 1)) {
        play_fail(404, '频道不存在或已停用');
    }
    // 线路：签名绑定了线路就用那条；旧签名（无线）按会员运营商/省份现选一条
    $line = null;
    if (!empty($sig['line_id'])) {
        $line = q1("SELECT * FROM channel_lines WHERE id=? AND channel_id=? AND enabled=1", [$sig['line_id'], $channelId]);
        if (!$line) play_fail(404, '该线路不存在或已停用，请重新拉取订阅');
    } else {
        $memRow = q1("SELECT operator,province FROM members WHERE id=?", [$sig['member_id']]);
        $all = q("SELECT * FROM channel_lines WHERE channel_id=? AND enabled=1 ORDER BY sort ASC,id ASC", [$channelId]);
        $line = $all ? pick_line($all, $memRow['operator'] ?? '全网通', $memRow['province'] ?? '全国') : null;
    }
    $url = $line['url'] ?? $ch['url'];
    $lineUa = trim($line['ua'] ?? ($ch['ua'] ?? ''));
    if ($lineUa !== '') $ua = $lineUa; // 线路 UA 优先，没填用全局 UA
    $referer = trim($line['referer'] ?? ($ch['referer'] ?? ''));
} else {
    // 旧版 token+ch 地址已停用（token 暴露在地址里），重新拉订阅拿签名地址
    play_fail(403, '播放地址已升级为签名地址，请重新拉取订阅获取新地址');
}
if (!$m) play_fail(403, '播放地址无效：会员不存在');
if ((int)$m['status'] !== 1) play_fail(403, '账号已被禁用');
if (!$m['expire_at'] || strtotime($m['expire_at']) <= time()) play_fail(403, '会员已到期，续期后恢复播放');
if (member_ip_over_limit($m)) play_fail(403, '该订阅使用的 IP 数已达上限，如本人使用请联系管理员');
if ($channelId > 0) {
    ex("UPDATE members SET play_count=play_count+1, last_play_at=?, last_play_ip=? WHERE id=?", [now(), client_ip(), $m['id']]);
    ex("INSERT INTO play_logs(member_id,channel_id,ip,created_at) VALUES(?,?,?,?)", [$m['id'], $channelId, client_ip(), now()]);
    // 脚本签名线路（触电类 PHP 代理脚本）：验签后 302 到脚本基础地址并自动附加
    // exp+sign（共用系统签名密钥，有效期同代理地址默认 6 小时），脚本端守卫校验后
    // 才生成 CDN 地址。后台只存基础地址，过期下次拉订阅自动换新，永不手动改。
    // 文件夹脚本（data/proxy-scripts/）：签名已验（会员/频道/线路/时效），服务端 include 执行
    // 原始脚本（不用改脚本），捕获其 302/输出给播放器。无签名到不了这里，脚本不执行。
    if (is_proxy_script_url($url)) {
        $res = run_proxy_script($url);
        if ($res['location'] !== '' && preg_match('#^https?://#i', $res['location'])) {
            header('Location: ' . $res['location'], true, 302);
            exit;
        }
        if ($res['ok'] && $res['body'] !== '') {
            http_response_code($res['code'] >= 200 && $res['code'] < 400 ? $res['code'] : 200);
            header('Content-Type: ' . ($res['content_type'] !== '' ? $res['content_type'] : 'application/vnd.apple.mpegurl; charset=utf-8'));
            echo $res['body'];
            exit;
        }
        proxy_log('script_fail', $channelId, (int)$m['id'], 'proxy-scripts/' . $res['file'], 0, $res['code'], 0, 'script');
        play_fail(502, '频道脚本暂时无法生成播放地址，请稍后重试');
    }
    if (!empty($line['script_sign']) && preg_match('#^https?://#i', $url)) {
        header('Location: ' . script_signed_url($url), true, 302);
        exit;
    }
    // 强制跳转：不抓列表，校验签名/会员后直接 302 真实源，播放器直连（单播源用这个）
    if (effective_protect_mode($ch, $ch['cat_protect_mode'] ?? 'follow', $line ?? null) === 'redirect' && preg_match('#^https?://#i', $url)) {
        header('Location: ' . $url, true, 302);
        exit;
    }
}
if (!preg_match('#^https?://#i', $url)) play_fail(400, '该频道不是 HTTP 源，无法代理播放');
if (!proxy_url_allowed($url)) play_fail(403, '源地址被安全策略拦截（内网地址需管理员在设置里放行）');
if (!function_exists('curl_init')) play_fail(500, '服务器 PHP 未开启 curl 扩展，无法代理播放');
if ($ua === '') $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/';
$light = proxy_mode() === 'light';
$segUrl = function (string $u) use ($base, $m, $light): string {
    // 轻量模式：分片/key 直连源站 CDN（不吃带宽，分片域名会暴露）；
    // 子播放列表仍走签名代理，服务器抓取重写，签名过期一样失效。
    if ($light && !preg_match('#\.m3u8(\?|$)#i', $u)) return $u;
    return $base . 'play.php?seg=' . urlencode(seg_sign($u, (int)$m['id']));
};

[$errno, $status, $ms] = proxy_serve($url, $ua, $referer, $segUrl, $light);
if ($errno === -1) {
    // 轻量模式非播放列表源（flv/ts 直播流）：302 直连源站，服务器不转发流量
    header('Location: ' . $url, true, 302);
    exit;
}
if ($errno !== 0 || $status >= 400) {
    [$cat, $adminMsg, $memberMsg] = proxy_error_info($errno, $status);
    proxy_log('play_fail', $channelId, (int)$m['id'], $url, $errno, $status, $ms, $cat . ($light ? ' fallback302' : ''));
    if ($light && !headers_sent()) {
        // 轻量模式抓列表失败自动降级 302：服务器连不上源（如阿里云连联通单播）时，
        // 让播放器直连真实源，不要直接 502。跳转后真实地址会出现在播放器请求里，
        // 但订阅文件不暴露、签名过期失效。
        header('Location: ' . $url, true, 302);
        exit;
    }
    // 全代理失败：会员只看简短提示，不泄露源地址；详细原因记日志（脱敏）
    if (!headers_sent()) play_fail(502, $memberMsg . '，请稍后重试');
}
