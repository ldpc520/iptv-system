<?php
// 定时在线备份与恢复：对象存储（R2/OSS/COS）/ 邮箱（SMTP 附件）/ WebDAV / 仅本地
// 配置存 SQLite settings 表（bk_ 前缀，列名 k/v）；备份包内的数据库副本会清除
// 备份密钥、触发令牌、登录失败记录与会员订阅 token。
declare(strict_types=1);

function bk_defaults(): array
{
    return [
        'bk_enabled' => '0', 'bk_interval_days' => '1', 'bk_keep' => '7',
        'bk_content' => 'db', 'bk_target' => 'r2',
        'bk_last_attempt' => '0', 'bk_last_success' => '0',
        'bk_last_status' => '', 'bk_last_msg' => '', 'bk_token' => '',
        'bk_r2_account_id' => '', 'bk_r2_access_key_id' => '', 'bk_r2_secret' => '',
        'bk_r2_bucket' => '', 'bk_r2_prefix' => 'iptv-backup',
        'bk_oss_access_key_id' => '', 'bk_oss_secret' => '', 'bk_oss_endpoint' => '',
        'bk_oss_bucket' => '', 'bk_oss_prefix' => 'iptv-backup',
        'bk_cos_secret_id' => '', 'bk_cos_secret_key' => '', 'bk_cos_region' => '',
        'bk_cos_bucket' => '', 'bk_cos_prefix' => 'iptv-backup',
        'bk_mail_host' => '', 'bk_mail_port' => '465', 'bk_mail_encrypt' => 'ssl',
        'bk_mail_user' => '', 'bk_mail_pass' => '', 'bk_mail_from' => '', 'bk_mail_to' => '',
        'sync_enabled' => '0', 'sync_path' => 'iptv/playlist', 'sync_last' => '', 'sync_msg' => '',
        'bk_dav_url' => '', 'bk_dav_user' => '', 'bk_dav_pass' => '', 'bk_dav_dir' => 'iptv-backup',
    ];
}

function bk_secret_keys(): array
{
    return ['bk_r2_access_key_id', 'bk_r2_secret', 'bk_oss_access_key_id', 'bk_oss_secret',
        'bk_cos_secret_id', 'bk_cos_secret_key', 'bk_mail_pass', 'bk_dav_pass', 'bk_token', 'server_secret'];
}

function bk_settings(): array
{
    $s = bk_defaults();
    foreach (q("SELECT k, v FROM settings WHERE substr(k, 1, 3) = 'bk_' OR substr(k, 1, 5) = 'sync_'") as $r) {
        $s[(string)$r['k']] = (string)$r['v'];
    }
    return $s;
}

function bk_target_label(string $t): string
{
    return ['r2' => 'Cloudflare R2', 'oss' => '阿里云 OSS', 'cos' => '腾讯云 COS',
        'mail' => '邮箱', 'webdav' => 'WebDAV', 'local' => '仅本地'][$t] ?? $t;
}

function bk_required(array $s): array
{
    $map = [
        'r2' => ['bk_r2_account_id' => 'R2 Account ID', 'bk_r2_access_key_id' => 'R2 AccessKey ID',
            'bk_r2_secret' => 'R2 Secret', 'bk_r2_bucket' => 'R2 Bucket'],
        'oss' => ['bk_oss_access_key_id' => 'OSS AccessKey ID', 'bk_oss_secret' => 'OSS AccessKey Secret',
            'bk_oss_endpoint' => 'OSS Endpoint', 'bk_oss_bucket' => 'OSS Bucket'],
        'cos' => ['bk_cos_secret_id' => 'COS SecretId', 'bk_cos_secret_key' => 'COS SecretKey',
            'bk_cos_region' => 'COS Region', 'bk_cos_bucket' => 'COS Bucket'],
        'mail' => ['bk_mail_host' => 'SMTP 服务器', 'bk_mail_user' => '邮箱账号',
            'bk_mail_pass' => '邮箱授权码/密码', 'bk_mail_to' => '收件人'],
        'webdav' => ['bk_dav_url' => 'WebDAV 地址', 'bk_dav_user' => 'WebDAV 账号', 'bk_dav_pass' => 'WebDAV 密码'],
        'local' => [],
    ];
    $missing = [];
    foreach ($map[$s['bk_target'] ?? ''] ?? [] as $k => $label) {
        if (trim((string)($s[$k] ?? '')) === '') $missing[] = $label;
    }
    return $missing;
}

function bk_post_str(string $k): string
{
    $v = $_POST[$k] ?? '';
    return is_scalar($v) ? (string)$v : '';
}

/** 把后台表单合并进设置（密钥留空/掩码=不修改）；$persist 时写入 settings 表（不写 bk_last_* 与 bk_token） */
function bk_apply_form(bool $persist): array
{
    $s = bk_settings();
    $s['bk_enabled'] = isset($_POST['bk_enabled']) ? '1' : '0';
    if (isset($_POST['sync_form'])) { $s['sync_enabled'] = isset($_POST['sync_enabled']) ? '1' : '0'; $sp = trim(bk_post_str('sync_path'), '/'); if ($sp !== '') $s['sync_path'] = $sp; }
    $interval = (int)bk_post_str('bk_interval_days');
    $s['bk_interval_days'] = (string)(in_array($interval, [1, 3, 7, 30], true) ? $interval : 1);
    $s['bk_keep'] = (string)max(1, min(100, (int)(bk_post_str('bk_keep') ?: 7)));
    $s['bk_content'] = bk_post_str('bk_content') === 'db_attach' ? 'db_attach' : 'db';
    $target = bk_post_str('bk_target');
    $s['bk_target'] = in_array($target, ['r2', 'oss', 'cos', 'mail', 'webdav', 'local'], true) ? $target : 'r2';
    $plain = ['bk_r2_account_id', 'bk_r2_bucket', 'bk_r2_prefix', 'bk_oss_endpoint', 'bk_oss_bucket',
        'bk_oss_prefix', 'bk_cos_region', 'bk_cos_bucket', 'bk_cos_prefix', 'bk_mail_host',
        'bk_mail_port', 'bk_mail_encrypt', 'bk_mail_user', 'bk_mail_from', 'bk_mail_to',
        'bk_dav_url', 'bk_dav_user', 'bk_dav_dir'];
    foreach ($plain as $k) {
        if (isset($_POST[$k])) $s[$k] = trim(bk_post_str($k));
    }
    if (!in_array($s['bk_mail_encrypt'], ['ssl', 'tls', 'none'], true)) $s['bk_mail_encrypt'] = 'ssl';
    $port = (int)$s['bk_mail_port'];
    $s['bk_mail_port'] = (string)($port > 0 && $port < 65536 ? $port : 465);
    foreach (bk_secret_keys() as $k) {
        if ($k === 'bk_token') continue;
        $v = bk_post_str($k);
        // 浏览器自动填充的掩码/占位文字不算新密钥
        if ($v !== '' && !preg_match('/^[•·*]{4,}$/u', $v)) $s[$k] = trim($v);
    }
    if ($persist) {
        foreach (bk_defaults() as $k => $_) {
            if (strpos($k, 'bk_last_') === 0 || $k === 'bk_token') continue;
            set_setting($k, (string)$s[$k]);
        }
    }
    return $s;
}

function bk_data_dir(): string
{
    return dirname(db_path());
}

function bk_backup_dir(): string
{
    return bk_data_dir() . '/backups';
}

/** 日志写 data/backup.log（超 512KB 清空重写）；调用方须保证消息不含密钥，bk_run 另有脱敏 */
function bk_log(string $msg): void
{
    $dir = bk_data_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (is_dir($dir) && is_writable($dir)) {
        $f = $dir . '/backup.log';
        if (file_exists($f) && filesize($f) > 512 * 1024) @file_put_contents($f, '');
        @file_put_contents($f, date('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL, FILE_APPEND);
    }
}

/** 把消息里可能出现的密钥值（及常见编码形态）替换为 ***，防日志/状态落库泄露 */
function bk_scrub(string $msg, array $s): string
{
    foreach (bk_secret_keys() as $k) {
        $v = trim((string)($s[$k] ?? ''));
        if (strlen($v) < 4) continue;
        $msg = str_replace([$v, base64_encode($v)], '***', $msg);
    }
    $davUser = trim((string)($s['bk_dav_user'] ?? ''));
    $davPass = (string)($s['bk_dav_pass'] ?? '');
    if ($davUser !== '' && $davPass !== '') {
        $msg = str_replace(base64_encode($davUser . ':' . $davPass), '***', $msg);
    }
    return $msg;
}

function bk_http(string $method, string $url, array $headers = [], ?string $body = null,
                 int $timeout = 30): array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return ['code' => $code, 'body' => (string)$resp, 'error' => $err];
    }
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers),
        'content' => $body ?? '', 'timeout' => $timeout, 'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url, false, $ctx);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $h, $m)) $code = (int)$m[1];
    }
    return ['code' => $code, 'body' => (string)$resp,
        'error' => $resp === false ? '请求失败（服务器未开启 curl 扩展）' : ''];
}

function bk_encode_path(string $path): string
{
    return implode('/', array_map('rawurlencode', explode('/', $path)));
}

function bk_prefix(array $s, string $target): string
{
    $p = trim((string)($s['bk_' . $target . '_prefix'] ?? ''), " \t/");
    return $p === '' ? '' : $p . '/';
}

function bk_err_text(array $r, string $what): string
{
    if ($r['error'] !== '') return $what . '失败：' . $r['error'];
    $snippet = trim((string)preg_replace('/\s+/', ' ', strip_tags($r['body'])));
    if (preg_match('/<Code>([^<]+)<\/Code>/', $r['body'], $m)) $snippet = $m[1];
    elseif (preg_match('/<Message>([^<]+)<\/Message>/', $r['body'], $m)) $snippet = $m[1];
    return $what . '失败（HTTP ' . $r['code'] . '）' . ($snippet !== '' ? '：' . mb_substr($snippet, 0, 160) : '');
}

/* ---------------- 对象存储：R2 (S3 SigV4) ---------------- */
function bk_r2_request(array $s, string $method, string $key, ?string $body = null,
                       array $query = []): array
{
    $host = trim((string)$s['bk_r2_account_id']) . '.r2.cloudflarestorage.com';
    $path = '/' . trim((string)$s['bk_r2_bucket']) . ($key !== '' ? '/' . bk_encode_path($key) : '');
    ksort($query);
    $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    $now = gmdate('Ymd\THis\Z');
    $date = gmdate('Ymd');
    $payloadHash = hash('sha256', $body ?? '');
    $canonHeaders = "host:$host\nx-amz-content-sha256:$payloadHash\nx-amz-date:$now\n";
    $signed = 'host;x-amz-content-sha256;x-amz-date';
    $canon = "$method\n$path\n$qs\n$canonHeaders\n$signed\n$payloadHash";
    $scope = "$date/auto/s3/aws4_request";
    $toSign = "AWS4-HMAC-SHA256\n$now\n$scope\n" . hash('sha256', $canon);
    $k = hash_hmac('sha256', $date, 'AWS4' . trim((string)$s['bk_r2_secret']), true);
    $k = hash_hmac('sha256', 'auto', $k, true);
    $k = hash_hmac('sha256', 's3', $k, true);
    $k = hash_hmac('sha256', 'aws4_request', $k, true);
    $sig = hash_hmac('sha256', $toSign, $k);
    $headers = [
        "x-amz-content-sha256: $payloadHash", "x-amz-date: $now",
        'Authorization: AWS4-HMAC-SHA256 Credential=' . trim((string)$s['bk_r2_access_key_id'])
            . "/$scope, SignedHeaders=$signed, Signature=$sig",
    ];
    if ($body !== null) $headers[] = 'Content-Type: application/zip';
    return bk_http($method, "https://$host$path" . ($qs !== '' ? "?$qs" : ''), $headers, $body);
}

/* ---------------- 对象存储：阿里云 OSS (V1 签名) ---------------- */
function bk_oss_request(array $s, string $method, string $key, ?string $body = null,
                        array $query = []): array
{
    $endpoint = (string)preg_replace('#^https?://#', '', trim((string)$s['bk_oss_endpoint']));
    $endpoint = rtrim($endpoint, '/');
    $bucket = trim((string)$s['bk_oss_bucket']);
    $host = strpos($endpoint, $bucket . '.') === 0 ? $endpoint : $bucket . '.' . $endpoint;
    $date = gmdate('D, d M Y H:i:s \G\M\T');
    $ctype = $body !== null ? 'application/zip' : '';
    $resource = '/' . $bucket . ($key !== '' ? '/' . $key : '/');
    $toSign = "$method\n\n$ctype\n$date\n$resource";
    $sig = base64_encode(hash_hmac('sha1', $toSign, trim((string)$s['bk_oss_secret']), true));
    $headers = ["Date: $date", 'Authorization: OSS ' . trim((string)$s['bk_oss_access_key_id']) . ':' . $sig];
    if ($ctype !== '') $headers[] = "Content-Type: $ctype";
    $url = "https://$host" . ($key !== '' ? '/' . bk_encode_path($key) : '/');
    if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    return bk_http($method, $url, $headers, $body);
}

/* ---------------- 对象存储：腾讯云 COS (v5 签名) ---------------- */
function bk_cos_request(array $s, string $method, string $key, ?string $body = null,
                        array $query = []): array
{
    $bucket = trim((string)$s['bk_cos_bucket']);
    $host = $bucket . '.cos.' . trim((string)$s['bk_cos_region']) . '.myqcloud.com';
    $path = '/' . bk_encode_path($key);
    $start = time() - 60;
    $end = time() + 3600;
    $keyTime = "$start;$end";
    $signKey = hash_hmac('sha1', $keyTime, trim((string)$s['bk_cos_secret_key']));
    ksort($query);
    $paramList = implode(';', array_map('strtolower', array_keys($query)));
    $paramPairs = [];
    foreach ($query as $k => $v) $paramPairs[] = strtolower((string)$k) . '=' . rawurlencode((string)$v);
    $httpString = strtolower($method) . "\n$path\n" . implode('&', $paramPairs) . "\nhost=$host\n";
    $toSign = "sha1\n$keyTime\n" . sha1($httpString) . "\n";
    $sig = hash_hmac('sha1', $toSign, $signKey);
    $auth = 'q-sign-algorithm=sha1&q-ak=' . trim((string)$s['bk_cos_secret_id'])
        . "&q-sign-time=$keyTime&q-key-time=$keyTime&q-header-list=host"
        . "&q-url-param-list=$paramList&q-signature=$sig";
    $headers = ["Authorization: $auth"];
    if ($body !== null) $headers[] = 'Content-Type: application/zip';
    $url = "https://$host$path";
    if ($query) $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    return bk_http($method, $url, $headers, $body);
}

function bk_storage_request(array $s, string $method, string $key, ?string $body = null,
                            array $query = []): array
{
    if ($s['bk_target'] === 'oss') return bk_oss_request($s, $method, $key, $body, $query);
    if ($s['bk_target'] === 'cos') return bk_cos_request($s, $method, $key, $body, $query);
    return bk_r2_request($s, $method, $key, $body, $query);
}

function bk_parse_keys(string $xml): array
{
    $keys = [];
    if (preg_match_all('/<Key>([^<]+)<\/Key>/', $xml, $m)) {
        foreach ($m[1] as $k) $keys[] = html_entity_decode($k, ENT_XML1, 'UTF-8');
    }
    return $keys;
}

/** 对象存储：上传 + 清理超额旧备份，返回 [ok, msg] */
function bk_upload_storage(array $s, string $zipPath, string $fileName): array
{
    $prefix = bk_prefix($s, (string)$s['bk_target']);
    $key = $prefix . $fileName;
    $body = file_get_contents($zipPath);
    if ($body === false) return [false, '读取本地备份包失败'];
    $r = bk_storage_request($s, 'PUT', $key, $body);
    if (!in_array($r['code'], [200, 201, 204], true)) return [false, bk_err_text($r, '上传到' . bk_target_label((string)$s['bk_target']))];
    // 清理：列前缀下备份，保留最新 keep 份
    $keep = max(1, (int)$s['bk_keep']);
    $q = $s['bk_target'] === 'r2'
        ? ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1000']
        : ['prefix' => $prefix, 'max-keys' => '1000'];
    $lr = bk_storage_request($s, 'GET', '', null, $q);
    $cleanMsg = '';
    if ($lr['code'] === 200) {
        $keys = array_filter(bk_parse_keys($lr['body']), function ($k) {
            return (bool)preg_match('/iptv-backup-\d{8}-\d{6}\.zip$/', $k);
        });
        sort($keys);
        $excess = array_slice($keys, 0, max(0, count($keys) - $keep));
        $deleted = 0;
        foreach ($excess as $old) {
            $dr = bk_storage_request($s, 'DELETE', $old);
            if (in_array($dr['code'], [200, 204], true)) $deleted++;
        }
        if ($deleted) $cleanMsg = "，已清理 $deleted 份旧备份";
    } else {
        $cleanMsg = '（旧备份清理失败：' . bk_err_text($lr, '列表') . '）';
    }
    return [true, '已上传到 ' . bk_target_label((string)$s['bk_target']) . '：' . $key . $cleanMsg];
}

function bk_test_storage(array $s): array
{
    $prefix = bk_prefix($s, (string)$s['bk_target']);
    $q = $s['bk_target'] === 'r2'
        ? ['list-type' => '2', 'prefix' => $prefix, 'max-keys' => '1']
        : ['prefix' => $prefix, 'max-keys' => '1'];
    $r = bk_storage_request($s, 'GET', '', null, $q);
    if ($r['code'] === 200) return [true, bk_target_label((string)$s['bk_target']) . ' 连接成功，Bucket 可访问'];
    return [false, bk_err_text($r, bk_target_label((string)$s['bk_target']) . ' 连接') . '，请检查密钥/Bucket/地域'];
}

/* ---------------- WebDAV ---------------- */
function bk_dav_base(array $s): string
{
    $url = rtrim(trim((string)$s['bk_dav_url']), '/') . '/';
    $dir = trim((string)$s['bk_dav_dir'], " \t/");
    if ($dir !== '') $url .= bk_encode_path($dir) . '/';
    return $url;
}

function bk_dav_request(array $s, string $method, string $url, ?string $body = null,
                        array $extraHeaders = []): array
{
    $headers = array_merge([
        'Authorization: Basic ' . base64_encode(trim((string)$s['bk_dav_user']) . ':' . (string)$s['bk_dav_pass']),
    ], $extraHeaders);
    if ($body !== null) $headers[] = 'Content-Type: application/zip';
    return bk_http($method, $url, $headers, $body);
}

function bk_dav_ensure_dir(array $s): array
{
    $base = rtrim(trim((string)$s['bk_dav_url']), '/') . '/';
    $dir = trim((string)$s['bk_dav_dir'], " \t/");
    if ($dir === '') return [true, ''];
    $cur = $base;
    foreach (explode('/', $dir) as $seg) {
        if ($seg === '') continue;
        $cur .= rawurlencode($seg) . '/';
        $r = bk_dav_request($s, 'MKCOL', $cur);
        if (!in_array($r['code'], [200, 201, 204, 301, 405], true)) {
            // 405=已存在；其他错误再 PROPFIND 确认目录是否可用
            $pr = bk_dav_request($s, 'PROPFIND', $cur, null, ['Depth: 0']);
            if (!in_array($pr['code'], [200, 207], true)) {
                return [false, bk_err_text($r, 'WebDAV 创建目录')];
            }
        }
    }
    return [true, ''];
}

function bk_upload_webdav(array $s, string $zipPath, string $fileName): array
{
    list($ok, $err) = bk_dav_ensure_dir($s);
    if (!$ok) return [false, $err];
    $base = bk_dav_base($s);
    $body = file_get_contents($zipPath);
    if ($body === false) return [false, '读取本地备份包失败'];
    $r = bk_dav_request($s, 'PUT', $base . rawurlencode($fileName), $body);
    if (!in_array($r['code'], [200, 201, 204], true)) return [false, bk_err_text($r, 'WebDAV 上传')];
    // 清理超额
    $keep = max(1, (int)$s['bk_keep']);
    $pr = bk_dav_request($s, 'PROPFIND', $base, null, ['Depth: 1']);
    $cleanMsg = '';
    if (in_array($pr['code'], [200, 207], true)
        && preg_match_all('/<(?:[a-zA-Z0-9]+:)?href>([^<]+)<\/(?:[a-zA-Z0-9]+:)?href>/', $pr['body'], $m)) {
        $names = [];
        foreach ($m[1] as $href) {
            $name = basename(urldecode(rtrim($href, '/')));
            if (preg_match('/^iptv-backup-\d{8}-\d{6}\.zip$/', $name)) $names[] = $name;
        }
        sort($names);
        $deleted = 0;
        foreach (array_slice($names, 0, max(0, count($names) - $keep)) as $old) {
            $dr = bk_dav_request($s, 'DELETE', $base . rawurlencode($old));
            if (in_array($dr['code'], [200, 204], true)) $deleted++;
        }
        if ($deleted) $cleanMsg = "，已清理 $deleted 份旧备份";
    }
    return [true, '已上传到 WebDAV：' . trim((string)$s['bk_dav_dir'], '/') . '/' . $fileName . $cleanMsg];
}

function bk_test_webdav(array $s): array
{
    list($ok, $err) = bk_dav_ensure_dir($s);
    if (!$ok) return [false, $err . '，请检查地址/账号/密码'];
    $r = bk_dav_request($s, 'PROPFIND', bk_dav_base($s), null, ['Depth: 0']);
    if (in_array($r['code'], [200, 207], true)) return [true, 'WebDAV 连接成功，目录可访问'];
    return [false, bk_err_text($r, 'WebDAV 连接') . '，请检查地址/账号/密码'];
}

/* ---------------- 邮箱 SMTP ---------------- */
function bk_smtp_read($fp): string
{
    $data = '';
    while (($line = fgets($fp, 1024)) !== false) {
        $data .= $line;
        if (preg_match('/^\d{3} /', $line)) break;
    }
    return $data;
}

function bk_smtp_cmd($fp, string $cmd, array $expect): array
{
    fwrite($fp, $cmd . "\r\n");
    $resp = bk_smtp_read($fp);
    $code = (int)substr($resp, 0, 3);
    return [in_array($code, $expect, true), trim($resp)];
}

/** 连接并登录 SMTP，返回 [fp|null, errMsg] */
function bk_smtp_connect(array $s): array
{
    $host = trim((string)$s['bk_mail_host']);
    $port = (int)$s['bk_mail_port'];
    $encrypt = (string)$s['bk_mail_encrypt'];
    $remote = ($encrypt === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return [null, "连接 SMTP 服务器失败（$host:$port）：$errstr"];
    stream_set_timeout($fp, 20);
    $greet = bk_smtp_read($fp);
    if ((int)substr($greet, 0, 3) !== 220) { fclose($fp); return [null, 'SMTP 服务器拒绝连接：' . trim($greet)]; }
    $ehloHost = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $ehloHost = preg_replace('/[^a-zA-Z0-9.\-]/', '', explode(':', (string)$ehloHost)[0]) ?: 'localhost';
    list($ok, $resp) = bk_smtp_cmd($fp, "EHLO $ehloHost", [250]);
    if (!$ok) { fclose($fp); return [null, 'SMTP EHLO 失败：' . $resp]; }
    if ($encrypt === 'tls') {
        list($ok, $resp) = bk_smtp_cmd($fp, 'STARTTLS', [220]);
        if (!$ok) { fclose($fp); return [null, 'SMTP STARTTLS 失败：' . $resp]; }
        if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
            fclose($fp);
            return [null, 'SMTP TLS 加密协商失败，请确认端口与加密方式匹配（465 用 SSL，587 用 TLS）'];
        }
        list($ok, $resp) = bk_smtp_cmd($fp, "EHLO $ehloHost", [250]);
        if (!$ok) { fclose($fp); return [null, 'SMTP EHLO 失败：' . $resp]; }
    }
    list($ok, $resp) = bk_smtp_cmd($fp, 'AUTH LOGIN', [334]);
    if (!$ok) { fclose($fp); return [null, 'SMTP 不支持 AUTH LOGIN：' . $resp]; }
    list($ok, $resp) = bk_smtp_cmd($fp, base64_encode(trim((string)$s['bk_mail_user'])), [334]);
    if (!$ok) { fclose($fp); return [null, 'SMTP 账号被拒绝：' . $resp]; }
    list($ok, $resp) = bk_smtp_cmd($fp, base64_encode((string)$s['bk_mail_pass']), [235]);
    if (!$ok) { fclose($fp); return [null, 'SMTP 登录失败，请检查账号与授权码：' . $resp]; }
    return [$fp, ''];
}

function bk_mail_from(array $s): string
{
    $from = trim((string)$s['bk_mail_from']);
    return $from !== '' ? $from : trim((string)$s['bk_mail_user']);
}

function bk_mail_recipients(array $s): array
{
    $list = preg_split('/[,;\s]+/', trim((string)$s['bk_mail_to'])) ?: [];
    return array_values(array_filter($list, function ($a) {
        return (bool)filter_var($a, FILTER_VALIDATE_EMAIL);
    }));
}

function bk_send_mail(array $s, string $zipPath, string $fileName): array
{
    $recipients = bk_mail_recipients($s);
    if (!$recipients) return [false, '收件人邮箱格式不正确'];
    $zipBody = file_get_contents($zipPath);
    if ($zipBody === false) return [false, '读取本地备份包失败'];
    list($fp, $err) = bk_smtp_connect($s);
    if (!$fp) return [false, $err];
    $from = bk_mail_from($s);
    $fail = function ($msg) use ($fp) { @fwrite($fp, "QUIT\r\n"); fclose($fp); return [false, $msg]; };
    list($ok, $resp) = bk_smtp_cmd($fp, "MAIL FROM:<$from>", [250]);
    if (!$ok) return $fail('SMTP 发件人被拒绝：' . $resp);
    foreach ($recipients as $to) {
        list($ok, $resp) = bk_smtp_cmd($fp, "RCPT TO:<$to>", [250, 251]);
        if (!$ok) return $fail("SMTP 收件人 $to 被拒绝：" . $resp);
    }
    list($ok, $resp) = bk_smtp_cmd($fp, 'DATA', [354]);
    if (!$ok) return $fail('SMTP DATA 失败：' . $resp);
    $boundary = 'iptvbk_' . bin2hex(random_bytes(8));
    $subject = 'IPTV 管理系统备份 ' . date('Y-m-d H:i:s') . '（' . $fileName . '）';
    $headers = [
        'From: <' . $from . '>',
        'To: ' . implode(', ', $recipients),
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Date: ' . date('r'),
        'MIME-Version: 1.0',
        'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
    ];
    $bodyText = "这是 IPTV 管理系统自动备份，附件为 {$fileName}。\r\n"
        . "恢复：在后台「数据备份」上传该压缩包恢复；或解压后把 iptv.db 覆盖到站点 data/iptv.db，attachments/（如有）覆盖到 data/attachments/，proxy-scripts/（如有）覆盖到 data/proxy-scripts/。\r\n"
        . "备份包内的数据库已清除备份密钥、触发令牌与会员订阅 token，恢复后会员订阅地址会重新生成（旧订阅地址失效），请到后台重新填写备份配置。\r\n";
    $mail = implode("\r\n", $headers) . "\r\n\r\n"
        . "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\n"
        . "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($bodyText)) . "\r\n"
        . "--$boundary\r\nContent-Type: application/zip; name=\"$fileName\"\r\n"
        . "Content-Transfer-Encoding: base64\r\n"
        . "Content-Disposition: attachment; filename=\"$fileName\"\r\n\r\n"
        . chunk_split(base64_encode($zipBody)) . "\r\n"
        . "--$boundary--\r\n";
    // SMTP 点填充：行首的 . 要双写
    $mail = (string)preg_replace('/^\./m', '..', $mail);
    fwrite($fp, $mail . ".\r\n");
    $resp = bk_smtp_read($fp);
    if ((int)substr($resp, 0, 3) !== 250) return $fail('邮件发送失败：' . trim($resp));
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return [true, '备份已发送到邮箱：' . implode(', ', $recipients) . '（邮箱备份无法自动清理旧邮件，请定期手动删除）'];
}

function bk_test_mail(array $s): array
{
    if (!bk_mail_recipients($s)) return [false, '收件人邮箱格式不正确'];
    list($fp, $err) = bk_smtp_connect($s);
    if (!$fp) return [false, $err];
    @fwrite($fp, "QUIT\r\n");
    fclose($fp);
    return [true, 'SMTP 连接与登录成功（测试不发送邮件）'];
}

function bk_test_target(array $s): array
{
    $s = array_merge(bk_defaults(), $s);
    $target = (string)$s['bk_target'];
    if (!in_array($target, ['r2', 'oss', 'cos', 'mail', 'webdav', 'local'], true)) {
        return [false, '未知的备份目标：' . $target];
    }
    $missing = bk_required($s);
    if ($missing) return [false, '请先填写：' . implode('、', $missing)];
    try {
        if ($target === 'local') {
            $dir = bk_backup_dir();
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            if (!is_dir($dir) || !is_writable($dir)) return [false, '本地备份目录 data/backups/ 不可写，请检查目录权限'];
            return [true, '仅本地备份可用，备份包将保存在 data/backups/（与站点同一服务器，建议另选远程目标防服务器故障丢失）'];
        }
        if ($target === 'mail') return bk_test_mail($s);
        if ($target === 'webdav') return bk_test_webdav($s);
        return bk_test_storage($s);
    } catch (Throwable $ex) {
        return [false, bk_scrub('测试失败：' . $ex->getMessage(), $s)];
    }
}

/* ---------------- 打包与执行 ---------------- */
/** 生成备份包，返回 [ok, 附件文件数|错误信息] */
function bk_make_zip(array $s, string $zipPath): array
{
    if (!class_exists('ZipArchive')) return [false, '服务器 PHP 未开启 zip 扩展，无法打包备份'];
    $tmpDb = $zipPath . '.tmpdb';
    @unlink($tmpDb);
    try {
        // VACUUM INTO 生成一致性副本
        db()->exec('VACUUM INTO ' . db()->quote($tmpDb));
    } catch (Throwable $ex) {
        // 老 SQLite 不支持时退回复制
        if (!@copy(db_path(), $tmpDb)) return [false, '复制数据库失败：' . $ex->getMessage()];
    }
    // 清除副本里的备份密钥、触发令牌、登录失败记录与会员 token，避免备份包泄露；
    // secure_delete + VACUUM 保证被删内容不以残留字节留在文件里
    try {
        $copy = new PDO('sqlite:' . $tmpDb);
        $copy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $copy->exec('PRAGMA secure_delete=ON');
        $tables = [];
        foreach ($copy->query("SELECT name FROM sqlite_master WHERE type='table'") as $r) {
            $tables[(string)$r['name']] = true;
        }
        if (isset($tables['settings'])) {
            $in = implode(',', array_map(function ($k) use ($copy) { return $copy->quote($k); }, bk_secret_keys()));
            $copy->exec("DELETE FROM settings WHERE k IN ($in)");
        }
        if (isset($tables['login_attempts'])) $copy->exec('DELETE FROM login_attempts');
        // token 列 UNIQUE，用 stripped-<id> 占位避免冲突；恢复时重新生成
        if (isset($tables['members'])) $copy->exec("UPDATE members SET token='stripped-'||id");
        $copy->exec('VACUUM');
        $copy = null;
    } catch (Throwable $ex) {
        @unlink($tmpDb);
        return [false, '处理数据库副本失败：' . $ex->getMessage()];
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpDb);
        return [false, '创建备份压缩包失败，请检查 data/ 目录写权限'];
    }
    $zip->addFile($tmpDb, 'iptv.db');
    $attachCount = 0;
    $attachNote = '';
    if (($s['bk_content'] ?? 'db') === 'db_attach') {
        $attachDir = bk_data_dir() . '/attachments';
        if (is_dir($attachDir)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($attachDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ($it as $file) {
                if ($file->isLink() || !$file->isFile()) continue;
                $full = $file->getPathname();
                $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($full, strlen($attachDir) + 1));
                if ($rel === '' || basename($rel) === '.gitkeep') continue;
                $zip->addFile($full, 'attachments/' . $rel);
                $attachCount++;
            }
            if ($attachCount === 0) $attachNote = '附件：data/attachments/ 为空，本次未打包附件文件。';
        }
        // 文件夹脚本（data/proxy-scripts/*.php）随附件一起备份，恢复时放回原处；
        // 脚本可能含接口凭据，备份包本身要妥善保管（说明.txt 已警告不要公开分享）
        if (function_exists('list_proxy_scripts')) {
            foreach (list_proxy_scripts() as $sc) {
                $zip->addFile(proxy_scripts_dir() . '/' . $sc['name'], 'proxy-scripts/' . $sc['name']);
                $attachCount++;
            }
        }
    }
    $contentLine = ($s['bk_content'] ?? 'db') === 'db_attach'
        ? '数据库 iptv.db' . ($attachCount > 0 ? " + 附件/文件夹脚本（$attachCount 个文件）" : '')
        : '仅数据库 iptv.db';
    $zip->addFromString('说明.txt',
        'IPTV 管理系统备份 ' . date('Y-m-d H:i:s') . "\r\n"
        . '内容：' . $contentLine . "\r\n"
        . ($attachNote !== '' ? $attachNote . "\r\n" : '')
        . "恢复：在后台「数据备份」上传本压缩包恢复；或手动解压，把 iptv.db 覆盖到站点 data/iptv.db"
        . ($attachCount > 0 ? '，attachments/ 覆盖到 data/attachments/，proxy-scripts/ 覆盖到 data/proxy-scripts/' : '') . "。\r\n"
        . "注意：备份包内数据库已清除备份密钥、触发令牌、登录失败记录与会员订阅 token，恢复后会员订阅地址会重新生成（旧订阅地址失效），备份配置需在后台「数据备份」重新填写。\r\n"
        . "备份含站点全部数据（含管理员/会员密码哈希、卡密与频道地址），请妥善保管，不要公开分享。\r\n");
    $zip->close();
    @unlink($tmpDb);
    return [true, $attachCount];
}

function bk_prune_local(string $dir, int $keep): void
{
    $keep = max(1, $keep);
    $files = array_filter(glob($dir . '/iptv-backup-*.zip') ?: [], function ($f) {
        return (bool)preg_match('/^iptv-backup-\d{8}-\d{6}\.zip$/', basename($f));
    });
    sort($files);
    foreach (array_slice($files, 0, max(0, count($files) - $keep)) as $old) @unlink($old);
}

/** 本地备份列表（新到旧），每项 ['name','size','mtime'] */
function bk_local_backups(): array
{
    $dir = bk_backup_dir();
    $out = [];
    foreach (glob($dir . '/iptv-backup-*.zip') ?: [] as $f) {
        $name = basename($f);
        if (!preg_match('/^iptv-backup-\d{8}-\d{6}\.zip$/', $name)) continue;
        $out[] = ['name' => $name, 'size' => (int)filesize($f), 'mtime' => (int)filemtime($f)];
    }
    usort($out, function ($a, $b) {
        return $b['mtime'] <=> $a['mtime'] ?: strcmp($b['name'], $a['name']);
    });
    return $out;
}

function bk_set_status(string $k, string $v): void
{
    try {
        set_setting($k, $v);
    } catch (Throwable $ex) {
        // 状态落库失败不掩盖备份本身的结果
    }
}

/** 执行一次备份，返回 [ok, msg]；$source: manual/cron/auto */
function bk_run(string $source, ?array $s = null): array
{
    $s = $s ? array_merge(bk_defaults(), $s) : bk_settings();
    $dataDir = bk_data_dir();
    $backupDir = bk_backup_dir();
    if (!is_dir($backupDir)) @mkdir($backupDir, 0775, true);
    $lockFp = @fopen($dataDir . '/backup.lock', 'c');
    if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
        if ($lockFp) fclose($lockFp);
        return [false, '已有备份正在执行，本次跳过'];
    }
    try {
        $now = time();
        bk_set_status('bk_last_attempt', (string)$now);
        $target = (string)($s['bk_target'] ?? '');
        if (!in_array($target, ['r2', 'oss', 'cos', 'mail', 'webdav', 'local'], true)) {
            throw new RuntimeException('未知的备份目标：' . $target);
        }
        // 先打包留本地副本，远程配置不完整/上传失败也不丢备份（本地兜底）
        $missing = bk_required($s);
        // 同一秒内重复执行时等到下一秒，避免覆盖同名备份包
        $fileName = 'iptv-backup-' . date('Ymd-His') . '.zip';
        $zipPath = $backupDir . '/' . $fileName;
        for ($i = 0; file_exists($zipPath) && $i < 3; $i++) {
            sleep(1);
            $fileName = 'iptv-backup-' . date('Ymd-His') . '.zip';
            $zipPath = $backupDir . '/' . $fileName;
        }
        list($ok, $info) = bk_make_zip($s, $zipPath);
        if (!$ok) throw new RuntimeException((string)$info);
        if ($target === 'local') {
            $msg = '备份已保存在本地 data/backups/' . $fileName;
        } elseif ($missing) {
            $msg = '备份已保存在本地 data/backups/' . $fileName
                . '；远程备份未执行，配置不完整，请填写：' . implode('、', $missing);
        } else {
            if ($target === 'mail') {
                list($ok, $msg) = bk_send_mail($s, $zipPath, $fileName);
            } elseif ($target === 'webdav') {
                list($ok, $msg) = bk_upload_webdav($s, $zipPath, $fileName);
            } else {
                list($ok, $msg) = bk_upload_storage($s, $zipPath, $fileName);
            }
            // 远程失败不算备份失败：本地副本已留，状态记成功并在消息里说明
            $msg = $ok
                ? $msg . '；本地副本 data/backups/' . $fileName
                : '备份已保存在本地 data/backups/' . $fileName . '；远程备份失败：' . $msg;
        }
        // 上传成功后再清理本地超额；失败时新旧本地副本都保留
        bk_prune_local($backupDir, max(1, (int)$s['bk_keep']));
        $msg = bk_scrub($msg, $s);
        bk_set_status('bk_last_success', (string)$now);
        bk_set_status('bk_last_status', 'ok');
        bk_set_status('bk_last_msg', $msg);
        bk_log("[$source] 成功 $msg");
        return [true, $msg];
    } catch (Throwable $ex) {
        $msg = bk_scrub($ex->getMessage(), $s);
        bk_set_status('bk_last_status', 'fail');
        bk_set_status('bk_last_msg', $msg);
        bk_log("[$source] 失败 $msg");
        return [false, $msg];
    } finally {
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
}

function bk_due(array $s): bool
{
    if (($s['bk_enabled'] ?? '0') !== '1') return false;
    $last = (int)($s['bk_last_attempt'] ?? 0);
    if ($last <= 0) return true;
    return time() >= $last + max(1, (int)($s['bk_interval_days'] ?? 1)) * 86400;
}

function bk_next_time(array $s): ?int
{
    if (($s['bk_enabled'] ?? '0') !== '1') return null;
    $last = (int)($s['bk_last_attempt'] ?? 0);
    if ($last <= 0) return time();
    return $last + max(1, (int)($s['bk_interval_days'] ?? 1)) * 86400;
}

/** 伪定时：页面响应后检查到期并执行，失败不影响访问 */
function bk_maybe_run(): void
{
    static $registered = false;
    if ($registered) return;
    $registered = true;
    // 节流：伪定时每小时最多检查一次到期状态，不要每次页面加载都读整套备份设置。
    // 定时备份间隔最短每天，小时级检查足够准时；宝塔计划任务触发不受影响。
    $last = (int)setting('bk_maybe_at', '0');
    if (time() - $last < 3600) return;
    set_setting('bk_maybe_at', (string)time());
    register_shutdown_function(function () {
        try {
            $s = bk_settings();
            if (!bk_due($s)) return;
            if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            ignore_user_abort(true);
            bk_run('auto', $s);
        } catch (Throwable $ex) {
            bk_log('[auto] 异常 ' . $ex->getMessage());
        }
    });
}

function bk_trigger_url(array $s): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = strtok($_SERVER['REQUEST_URI'] ?? '/index.php', '?') ?: '/index.php';
    if (substr($path, -4) !== '.php') $path = rtrim($path, '/') . '/index.php';
    return $scheme . '://' . $host . $path . '?r=backup_cron&token=' . urlencode((string)($s['bk_token'] ?? ''));
}

/* ---------------- 恢复 ---------------- */
/** 规范化 zip 条目名；不安全（绝对路径/../穿越/盘符/空字节）返回 null */
function bk_zip_entry_name(string $name): ?string
{
    if (strpos($name, "\0") !== false) return null;
    $name = str_replace('\\', '/', $name);
    while (strpos($name, './') === 0) $name = substr($name, 2);
    if ($name === '' || $name[0] === '/' || preg_match('/^[a-zA-Z]:/', $name)) return null;
    foreach (explode('/', $name) as $seg) {
        if ($seg === '..') return null;
    }
    return $name;
}

function bk_rm_tree(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        if ($file->isDir() && !$file->isLink()) @rmdir($file->getPathname());
        else @unlink($file->getPathname());
    }
    @rmdir($dir);
}

/** 把 zip 条目流式写到目标文件，返回是否成功 */
function bk_zip_extract_entry(ZipArchive $zip, int $index, string $dest): bool
{
    $in = $zip->getStream($zip->getNameIndex($index));
    if ($in === false) return false;
    $dir = dirname($dest);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $out = @fopen($dest, 'wb');
    if (!$out) { fclose($in); return false; }
    $ok = stream_copy_to_stream($in, $out) !== false;
    fclose($in);
    fclose($out);
    return $ok;
}

/**
 * 从备份 zip 恢复，返回 [ok, msg]。
 * 校验通过、当前库另存 before-restore 副本后才原子替换；任何失败不破坏当前库。
 */
function bk_restore_from_zip(string $zipPath): array
{
    if (!class_exists('ZipArchive')) return [false, '服务器 PHP 未开启 zip 扩展，无法恢复'];
    if (!is_file($zipPath)) return [false, '备份文件不存在'];
    $dataDir = bk_data_dir();
    $backupDir = bk_backup_dir();
    if (!is_dir($backupDir)) @mkdir($backupDir, 0775, true);
    if (!is_writable($dataDir)) return [false, 'data/ 目录不可写，无法恢复'];
    $lockFp = @fopen($dataDir . '/backup.lock', 'c');
    if (!$lockFp || !flock($lockFp, LOCK_EX | LOCK_NB)) {
        if ($lockFp) fclose($lockFp);
        return [false, '已有备份或恢复正在执行，本次跳过'];
    }
    $tmpDb = $dataDir . '/.restore-' . bin2hex(random_bytes(6)) . '.tmp.db';
    $stageDir = $dataDir . '/.restore-attach-' . bin2hex(random_bytes(6));
    try {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) throw new RuntimeException('备份包无法打开，可能已损坏或不是 zip 文件');
        try {
            // 枚举条目：任一条目路径不安全则整包拒绝
            $dbIndex = -1;
            $dbCandidates = [];
            $attachEntries = []; // [index, 相对路径, size]
            $attachTotal = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $raw = (string)$zip->getNameIndex($i);
                $name = bk_zip_entry_name($raw);
                if ($name === null) throw new RuntimeException('备份包含有不安全路径条目：' . $raw . '，已拒绝恢复');
                if (substr($name, -1) === '/') continue; // 目录条目
                $stat = $zip->statIndex($i);
                $size = (int)($stat['size'] ?? 0);
                if ($name === 'iptv.db') {
                    $dbIndex = $i;
                } elseif (preg_match('/\.db$/i', $name)) {
                    $dbCandidates[] = $i;
                } elseif (strpos($name, 'proxy-scripts/') === 0) {
                    // 文件夹脚本：只收直属 .php（与后台上传同一校验），恢复到 data/proxy-scripts/
                    $rel = substr($name, strlen('proxy-scripts/'));
                    if (function_exists('clean_script_name') && clean_script_name($rel) === $rel) {
                        if ($size > 2 * 1024 * 1024) throw new RuntimeException('脚本文件过大：' . $name);
                        $attachEntries[] = [$i, 'proxy-scripts/' . $rel];
                    }
                } elseif (strpos($name, 'attachments/') === 0) {
                    $rel = substr($name, strlen('attachments/'));
                    if ($rel === '' || basename($rel) === '.gitkeep') continue;
                    if ($size > 512 * 1024 * 1024) throw new RuntimeException('附件文件过大：' . $name);
                    $attachTotal += $size;
                    if ($attachTotal > 1024 * 1024 * 1024) throw new RuntimeException('备份包附件总大小超过 1GB，已拒绝恢复');
                    $attachEntries[] = [$i, $rel];
                }
                // 说明.txt 等其他条目忽略
            }
            if ($dbIndex < 0) {
                if (count($dbCandidates) === 1) {
                    $dbIndex = $dbCandidates[0];
                } elseif (count($dbCandidates) === 0) {
                    throw new RuntimeException('备份包内未找到 iptv.db，不是有效的 IPTV 管理系统备份');
                } else {
                    throw new RuntimeException('备份包内有多个 .db 文件且无 iptv.db，无法确定要恢复的数据库');
                }
            }
            $dbStat = $zip->statIndex($dbIndex);
            if ((int)($dbStat['size'] ?? 0) > 512 * 1024 * 1024) throw new RuntimeException('备份包内数据库文件过大，已拒绝恢复');
            if (!bk_zip_extract_entry($zip, $dbIndex, $tmpDb)) throw new RuntimeException('解压备份包内数据库失败');
            // 附件先解到暂存目录，数据库替换成功后再落位
            foreach ($attachEntries as list($idx, $rel)) {
                if (!bk_zip_extract_entry($zip, $idx, $stageDir . '/' . $rel)) {
                    throw new RuntimeException('解压附件失败：attachments/' . $rel);
                }
            }
        } finally {
            $zip->close();
        }
        // 校验 SQLite 文件头
        $head = @file_get_contents($tmpDb, false, null, 0, 16);
        if ($head === false || strpos($head, 'SQLite format 3') !== 0) {
            throw new RuntimeException('备份包内数据库不是有效的 SQLite 文件');
        }
        // 校验表结构与完整性
        try {
            $check = new PDO('sqlite:' . $tmpDb);
            $check->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $tables = [];
            foreach ($check->query("SELECT name FROM sqlite_master WHERE type='table'") as $r) {
                $tables[(string)$r['name']] = true;
            }
            $need = ['admins', 'members', 'categories', 'channels', 'cards', 'settings'];
            $lack = array_values(array_filter($need, function ($t) use ($tables) { return !isset($tables[$t]); }));
            if ($lack) {
                $check = null;
                throw new RuntimeException('备份数据库缺少数据表：' . implode('、', $lack) . '，不是有效的 IPTV 管理系统备份');
            }
            $cols = function (string $table) use ($check): array {
                $out = [];
                foreach ($check->query("PRAGMA table_info($table)") as $r) $out[] = (string)$r['name'];
                return $out;
            };
            if (!in_array('token', $cols('members'), true)
                || !in_array('k', $cols('settings'), true)
                || !in_array('v', $cols('settings'), true)) {
                $check = null;
                throw new RuntimeException('备份数据库结构与当前版本不兼容（members.token 或 settings k/v 列缺失）');
            }
            $integrity = (string)$check->query('PRAGMA integrity_check')->fetchColumn();
            if ($integrity !== 'ok') {
                $check = null;
                throw new RuntimeException('备份数据库完整性校验失败：' . $integrity);
            }
            $check->exec('PRAGMA wal_checkpoint(TRUNCATE)');
            $check = null;
        } catch (PDOException $ex) {
            throw new RuntimeException('备份数据库校验失败：' . $ex->getMessage());
        }
        @unlink($tmpDb . '-wal');
        @unlink($tmpDb . '-shm');
        @unlink($tmpDb . '-journal');
        // 恢复前把当前库另存一份（VACUUM INTO 保证一致性，失败退回复制）
        $beforeName = '';
        if (is_file(db_path())) {
            $beforeName = 'before-restore-' . date('Ymd-His') . '.db';
            $beforePath = $backupDir . '/' . $beforeName;
            for ($i = 0; file_exists($beforePath) && $i < 3; $i++) {
                sleep(1);
                $beforeName = 'before-restore-' . date('Ymd-His') . '.db';
                $beforePath = $backupDir . '/' . $beforeName;
            }
            try {
                db()->exec('VACUUM INTO ' . db()->quote($beforePath));
            } catch (Throwable $ex) {
                @unlink($beforePath);
                if (!@copy(db_path(), $beforePath)) {
                    throw new RuntimeException('保存恢复前数据库副本失败，已取消恢复：' . $ex->getMessage());
                }
            }
        }
        // 原子替换：关连接、清旧 WAL/journal 残留、同目录 rename
        db_reset();
        @unlink(db_path() . '-wal');
        @unlink(db_path() . '-shm');
        @unlink(db_path() . '-journal');
        if (!@rename($tmpDb, db_path())) {
            throw new RuntimeException('替换数据库文件失败，请检查 data/ 目录写权限（当前库未被破坏）');
        }
        // 给 token 被清除（stripped- 前缀或空）的会员重新生成 32 位 token
        $regen = 0;
        foreach (q("SELECT id FROM members WHERE token='' OR substr(token, 1, 9)='stripped-'") as $m) {
            for ($try = 0; $try < 5; $try++) {
                $token = function_exists('new_token') ? new_token() : bin2hex(random_bytes(16));
                try {
                    ex('UPDATE members SET token=? WHERE id=?', [$token, $m['id']]);
                    $regen++;
                    break;
                } catch (PDOException $ex) {
                    if ($try === 4) throw $ex;
                }
            }
        }
        // 附件落位（合并覆盖到 data/attachments/）
        $attachMoved = 0;
        $attachFail = 0;
        foreach ($attachEntries as list(, $rel)) {
            $src = $stageDir . '/' . $rel;
            $dest = strpos($rel, 'proxy-scripts/') === 0
                ? $dataDir . '/' . $rel
                : $dataDir . '/attachments/' . $rel;
            $destDir = dirname($dest);
            if (!is_dir($destDir)) @mkdir($destDir, 0775, true);
            if (@rename($src, $dest) || (@copy($src, $dest) && @unlink($src))) $attachMoved++;
            else $attachFail++;
        }
        $msg = '恢复成功';
        if ($beforeName !== '') $msg .= '；恢复前的数据库已保存为 data/backups/' . $beforeName;
        if ($regen > 0) $msg .= "；已为 $regen 名会员重新生成订阅地址（旧订阅地址失效）";
        if ($attachMoved > 0) $msg .= "；已恢复 $attachMoved 个附件/文件夹脚本文件";
        if ($attachFail > 0) $msg .= "；有 $attachFail 个附件恢复失败，请检查 data/attachments/ 写权限";
        $msg .= '；备份密钥未包含在备份包内，请到「数据备份」重新填写备份配置';
        bk_log('[restore] 成功 ' . $msg);
        return [true, $msg];
    } catch (Throwable $ex) {
        $msg = $ex->getMessage();
        bk_log('[restore] 失败 ' . $msg);
        return [false, $msg];
    } finally {
        @unlink($tmpDb);
        @unlink($tmpDb . '-wal');
        @unlink($tmpDb . '-shm');
        @unlink($tmpDb . '-journal');
        bk_rm_tree($stageDir);
        flock($lockFp, LOCK_UN);
        fclose($lockFp);
    }
}


/* ---------------- 频道列表同步到对象存储 ---------------- */
// 复用备份的对象存储配置（R2/OSS/COS），把 txt+m3u 频道列表同步上去，
// 频道/分类/导入变更后自动触发，也可手动同步。文件固定名覆盖，播放器订阅对象存储直链即可。
function sync_playlist_to_storage(): array
{
    // 文件锁串行化：快速连续改频道会触发多次后台同步，排队依次执行，
    // 每次都在拿到锁后才生成列表，保证最后一次同步的是最新数据，
    // 不会出现旧列表后完成、覆盖新列表。
    $dir = bk_data_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $fp = @fopen($dir . '/sync.lock', 'c');
    if ($fp === false) return sync_playlist_to_storage_locked();
    try {
        flock($fp, LOCK_EX);
        return sync_playlist_to_storage_locked();
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function sync_playlist_to_storage_locked(): array
{
    $s = bk_settings();
    if (($s['sync_enabled'] ?? '0') !== '1') return ['ok' => false, 'msg' => '未启用'];
    $target = $s['bk_target'];
    if (!in_array($target, ['r2', 'oss', 'cos'], true)) {
        return ['ok' => false, 'msg' => '同步目标需为对象存储（R2/OSS/COS），当前备份目标是 ' . bk_target_label($target)];
    }
    $missing = bk_required($s);
    if ($missing) return ['ok' => false, 'msg' => '对象存储配置缺：' . implode('、', $missing)];
    $path = trim((string)($s['sync_path'] ?? 'iptv/playlist'), '/');
    if ($path === '') $path = 'iptv/playlist';
    $files = [
        $path . '.txt' => build_playlist('txt', true, '', '', null, 'all'),
        $path . '.m3u' => build_playlist('m3u', true, '', '', null, 'all'),
    ];
    foreach ($files as $key => $body) {
        $r = $target === 'r2' ? bk_r2_request($s, 'PUT', $key, $body)
            : ($target === 'oss' ? bk_oss_request($s, 'PUT', $key, $body)
            : bk_cos_request($s, 'PUT', $key, $body));
        if (($r['code'] ?? 0) < 200 || ($r['code'] ?? 0) >= 300) {
            $msg = '同步失败：' . bk_err_text($r, $key);
            set_setting('sync_msg', $msg);
            return ['ok' => false, 'msg' => $msg];
        }
    }
    $msg = '已同步 ' . date('Y-m-d H:i:s') . ' 到 ' . bk_target_label($target) . '：' . $path . '.txt / .m3u';
    set_setting('sync_last', (string)time());
    set_setting('sync_msg', $msg);
    return ['ok' => true, 'msg' => $msg];
}
