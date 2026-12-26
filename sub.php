<?php
// 会员订阅地址：sub.php?token=xxx&type=txt|m3u（type 缺省 m3u）
require __DIR__ . '/core/app.php';
$token = trim($_GET['token'] ?? '');
$type = strtolower(trim($_GET['type'] ?? 'm3u'));
if ($type !== 'txt') $type = 'm3u';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

$m = $token !== '' ? q1("SELECT * FROM members WHERE token=?", [$token]) : null;
if (!$m) { http_response_code(403); exit("订阅地址无效：token 不存在或已被重置，请到会员中心复制最新地址。\n"); }
if ((int)$m['status'] !== 1) { http_response_code(403); exit("账号已被禁用，订阅暂停。如有疑问请联系管理员。\n"); }
if (!$m['expire_at'] || strtotime($m['expire_at']) <= time()) {
    http_response_code(403);
    exit("会员已到期（到期时间：" . ($m['expire_at'] ?: '未开通') . "），续期后订阅自动恢复。\n");
}
ex("UPDATE members SET sub_count=sub_count+1, last_sub_at=?, last_sub_ip=? WHERE id=?", [now(), client_ip(), $m['id']]);
ex("INSERT INTO sub_logs(member_id,type,ip,created_at) VALUES(?,?,?,?)", [$m['id'], $type, client_ip(), now()]);
echo build_playlist($type, true);
