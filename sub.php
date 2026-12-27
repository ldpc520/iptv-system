<?php
// 会员订阅地址：sub.php?token=xxx&type=txt|m3u（type 缺省 m3u）
// 开启源地址保护（默认开）时，订阅里每条频道都是带 token 的 play.php 代理地址，真实源不下发。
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
    exit("会员已到期（到期时间：" . ($m['expire_at'] ?: '未开通') . "），续期后订阅自动恢复。\n");
}
if (member_ip_over_limit($m)) {
    http_response_code(403);
    exit("该订阅使用的 IP 数已达上限（疑似地址外泄），如本人使用请联系管理员或重置订阅地址。\n");
}
ex("UPDATE members SET sub_count=sub_count+1, last_sub_at=?, last_sub_ip=? WHERE id=?", [now(), client_ip(), $m['id']]);
ex("INSERT INTO sub_logs(member_id,type,ip,created_at) VALUES(?,?,?,?)", [$m['id'], $type, client_ip(), now()]);
$protect = setting('source_protect', '1') === '1';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/') . '/';
echo build_playlist($type, true, $protect ? $token : '', $base);
