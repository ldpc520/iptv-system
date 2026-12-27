<?php
// 会员订阅地址：sub.php?token=xxx&type=txt|m3u（type 缺省 m3u）
// 源地址保护代理默认关（吃带宽），订阅直连真实源；防盗靠 IP 上限、拉取频率、指纹溯源。
require __DIR__ . '/core/app.php';
security_headers();
header('X-Robots-Tag: noindex, nofollow');
header('Content-Type: text/plain; charset=utf-8');
$token = trim($_GET['token'] ?? '');
$type = strtolower(trim($_GET['type'] ?? 'm3u'));
if ($type !== 'txt') $type = 'm3u';

if ($token === '' || rate_limited('sub_bad:' . client_ip(), 60, 600, false)) {
    http_response_code(403); exit("订阅地址无效\n");
}
$m = q1("SELECT * FROM members WHERE token=?", [$token]);
if (!$m) {
    rate_limited('sub_bad:' . client_ip(), 60, 600); // 无效 token 爆破限流
    http_response_code(403); exit("订阅地址无效：token 不存在或已被重置，请到会员中心复制最新地址。\n");
}
if ((int)$m['status'] !== 1) { http_response_code(403); exit("账号已被禁用，订阅暂停。如有疑问请联系管理员。\n"); }
if (!$m['expire_at'] || strtotime($m['expire_at']) <= time()) {
    http_response_code(403);
    exit("会员已到期（到期时间：" . ($m['expire_at'] ?: '未开通') . "），请登录会员中心兑换卡密续费，恢复后订阅自动可用；超过保留期账号会被自动删除。\n");
}
if (token_rotate_due($m)) {
    ex("UPDATE members SET token=?, token_rotated_at=? WHERE id=?", [new_token(), now(), $m['id']]);
    http_response_code(403);
    exit("订阅地址已按安全策略自动轮换，旧地址失效。请登录会员中心复制新地址填回播放器。\n");
}
$pullLimit = (int)setting('sub_pull_limit_1h', '30');
if ($pullLimit > 0 && member_pull_count_1h((int)$m['id']) >= $pullLimit) {
    http_response_code(429);
    exit("订阅拉取太频繁（1 小时上限 $pullLimit 次），疑似地址外泄。正常播放器几小时才拉一次，如本人使用请稍后再试或联系管理员。\n");
}
if (member_ip_over_limit($m)) {
    http_response_code(403);
    exit("该订阅使用的 IP 数已达上限（疑似地址外泄），如本人使用请联系管理员或重置订阅地址。\n");
}
ex("UPDATE members SET sub_count=sub_count+1, last_sub_at=?, last_sub_ip=? WHERE id=?", [now(), client_ip(), $m['id']]);
ex("INSERT INTO sub_logs(member_id,type,ip,created_at) VALUES(?,?,?,?)", [$m['id'], $type, client_ip(), now()]);
// 每条频道按三态（跟随全局/强制代理/强制直连）决定走代理还是直连，见 build_playlist
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/';
echo build_playlist($type, true, (string)$m['id'], $base, $m); // 代理地址用签名，不带 token
