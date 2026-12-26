<?php
// IPTV 管理系统 v1.1.0 核心：数据库、会话、工具函数
declare(strict_types=1);
date_default_timezone_set('Asia/Shanghai');
define('APP_VERSION', '1.1.0');
define('APP_NAME', 'IPTV 管理系统');

function db_path(): string { return dirname(__DIR__) . '/data/iptv.db'; }
// 关闭静态连接（恢复备份替换数据库文件前调用，下次 db() 重新打开）
function db_reset(): void { $GLOBALS['__iptv_pdo'] = null; }
function db(): PDO {
    if (!empty($GLOBALS['__iptv_pdo'])) return $GLOBALS['__iptv_pdo'];
    $dir = dirname(__DIR__) . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $pdo = new PDO('sqlite:' . $dir . '/iptv.db');
    $GLOBALS['__iptv_pdo'] = $pdo;
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->exec("CREATE TABLE IF NOT EXISTS admins(id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE NOT NULL, pass_hash TEXT NOT NULL, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS members(id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE NOT NULL, pass_hash TEXT NOT NULL, token TEXT UNIQUE NOT NULL, expire_at TEXT, status INTEGER NOT NULL DEFAULT 1, sub_count INTEGER NOT NULL DEFAULT 0, last_sub_at TEXT, last_sub_ip TEXT, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS categories(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, sort INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS channels(id INTEGER PRIMARY KEY AUTOINCREMENT, cat_id INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL, url TEXT NOT NULL, logo TEXT NOT NULL DEFAULT '', ua TEXT NOT NULL DEFAULT '', sort INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cards(id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE NOT NULL, days INTEGER NOT NULL, status INTEGER NOT NULL DEFAULT 0, batch TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', used_by INTEGER, used_at TEXT, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sub_logs(id INTEGER PRIMARY KEY AUTOINCREMENT, member_id INTEGER NOT NULL, type TEXT NOT NULL, ip TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts(id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL, username TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, locked_until TEXT, updated_at TEXT NOT NULL, UNIQUE(ip, username))");
    return $pdo;
}
function q(string $sql, array $p = []): array { $s = db()->prepare($sql); $s->execute($p); return $s->fetchAll(); }
function q1(string $sql, array $p = []) { $r = q($sql, $p); return $r[0] ?? null; }
function ex(string $sql, array $p = []): void { db()->prepare($sql)->execute($p); }
function setting(string $k, string $def = ''): string { $r = q1("SELECT v FROM settings WHERE k=?", [$k]); return $r ? (string)$r['v'] : $def; }
function set_setting(string $k, string $v): void { ex("INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v", [$k, $v]); }
function now(): string { return date('Y-m-d H:i:s'); }
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? ''; }

function session_boot(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/']);
    session_start();
}
function csrf(): string { session_boot(); if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16)); return $_SESSION['csrf']; }
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . csrf() . '">'; }
function csrf_check(): void {
    session_boot();
    if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['_csrf'] ?? '')) { http_response_code(403); exit('请求已过期，请刷新页面重试'); }
}
function flash(string $msg, string $type = 'ok'): void { session_boot(); $_SESSION['flash'] = [$msg, $type]; }
function take_flash(): ?array { session_boot(); $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f; }
function redirect(string $url): void { header('Location: ' . $url); exit; }

// 登录限流：同 IP+用户名 5 次失败锁 10 分钟
function login_locked(string $user): bool {
    $r = q1("SELECT locked_until FROM login_attempts WHERE ip=? AND username=?", [client_ip(), $user]);
    return $r && $r['locked_until'] && strtotime($r['locked_until']) > time();
}
function login_fail(string $user): void {
    $r = q1("SELECT attempts FROM login_attempts WHERE ip=? AND username=?", [client_ip(), $user]);
    $n = ($r ? (int)$r['attempts'] : 0) + 1;
    $lock = $n >= 5 ? date('Y-m-d H:i:s', time() + 600) : null;
    ex("INSERT INTO login_attempts(ip,username,attempts,locked_until,updated_at) VALUES(?,?,?,?,?) ON CONFLICT(ip,username) DO UPDATE SET attempts=excluded.attempts, locked_until=excluded.locked_until, updated_at=excluded.updated_at",
       [client_ip(), $user, $n >= 5 ? 0 : $n, $lock, now()]);
}
function login_ok(string $user): void { ex("DELETE FROM login_attempts WHERE ip=? AND username=?", [client_ip(), $user]); }

function admin(): ?array { session_boot(); $id = $_SESSION['admin_id'] ?? 0; return $id ? q1("SELECT * FROM admins WHERE id=?", [$id]) : null; }
function member(): ?array { session_boot(); $id = $_SESSION['member_id'] ?? 0; return $id ? q1("SELECT * FROM members WHERE id=?", [$id]) : null; }
function new_token(): string { return bin2hex(random_bytes(16)); } // 32 位十六进制
function member_valid(array $m): bool { return (int)$m['status'] === 1 && $m['expire_at'] && strtotime($m['expire_at']) > time(); }
function days_left(array $m): int { if (!$m['expire_at']) return 0; return max(0, (int)ceil((strtotime($m['expire_at']) - time()) / 86400)); }

function gen_card_code(): string {
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // 去掉易混的 I L O 0 1
    $parts = [];
    for ($i = 0; $i < 4; $i++) { $p = ''; for ($j = 0; $j < 4; $j++) $p .= $chars[random_int(0, strlen($chars) - 1)]; $parts[] = $p; }
    return implode('-', $parts);
}

// 订阅/导出内容生成。$onlyEnabled=true 时只输出启用分类+启用频道
function build_playlist(string $type, bool $onlyEnabled = true): string {
    $globalUa = trim(setting('global_ua'));
    $cats = q("SELECT * FROM categories" . ($onlyEnabled ? " WHERE enabled=1" : "") . " ORDER BY sort ASC, id ASC");
    $out = [];
    if ($type === 'm3u') {
        $out[] = '#EXTM3U';
        foreach ($cats as $c) {
            $chs = q("SELECT * FROM channels WHERE cat_id=?" . ($onlyEnabled ? " AND enabled=1" : "") . " ORDER BY sort ASC, id ASC", [$c['id']]);
            foreach ($chs as $ch) {
                $logo = $ch['logo'] !== '' ? ' tvg-logo="' . str_replace('"', '', $ch['logo']) . '"' : '';
                $out[] = '#EXTINF:-1' . $logo . ' group-title="' . str_replace('"', '', $c['name']) . '",' . $ch['name'];
                $ua = trim($ch['ua']) !== '' ? trim($ch['ua']) : $globalUa;
                if ($ua !== '') $out[] = '#EXTVLCOPT:http-user-agent=' . $ua;
                $out[] = $ch['url'];
            }
        }
        // 未分类频道
        $chs = q("SELECT * FROM channels WHERE cat_id=0" . ($onlyEnabled ? " AND enabled=1" : "") . " ORDER BY sort ASC, id ASC");
        foreach ($chs as $ch) {
            $logo = $ch['logo'] !== '' ? ' tvg-logo="' . str_replace('"', '', $ch['logo']) . '"' : '';
            $out[] = '#EXTINF:-1' . $logo . ' group-title="未分类",' . $ch['name'];
            $ua = trim($ch['ua']) !== '' ? trim($ch['ua']) : $globalUa;
            if ($ua !== '') $out[] = '#EXTVLCOPT:http-user-agent=' . $ua;
            $out[] = $ch['url'];
        }
    } else {
        if ($globalUa !== '') $out[] = '#UA=' . $globalUa;
        foreach ($cats as $c) {
            $chs = q("SELECT * FROM channels WHERE cat_id=?" . ($onlyEnabled ? " AND enabled=1" : "") . " ORDER BY sort ASC, id ASC", [$c['id']]);
            if (!$chs) continue;
            $out[] = $c['name'] . ',#genre#';
            foreach ($chs as $ch) $out[] = $ch['name'] . ',' . $ch['url'];
        }
        $chs = q("SELECT * FROM channels WHERE cat_id=0" . ($onlyEnabled ? " AND enabled=1" : "") . " ORDER BY sort ASC, id ASC");
        if ($chs) { $out[] = '未分类,#genre#'; foreach ($chs as $ch) $out[] = $ch['name'] . ',' . $ch['url']; }
    }
    return implode("\n", $out) . "\n";
}

// 解析粘贴的 txt/m3u 文本，返回 [频道数组, 跳过数]
function parse_playlist(string $text): array {
    $lines = preg_split('/\r\n|\r|\n/', $text);
    $items = []; $skipped = 0; $cat = '未分类'; $pending = null;
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (stripos($line, '#EXTINF') === 0) {
            $name = ''; $logo = ''; $group = '';
            if (preg_match('/,(.*)$/', $line, $m)) $name = trim($m[1]);
            if (preg_match('/tvg-logo="([^"]*)"/', $line, $m)) $logo = $m[1];
            if (preg_match('/group-title="([^"]*)"/', $line, $m)) $group = $m[1];
            $pending = ['name' => $name, 'logo' => $logo, 'cat' => $group !== '' ? $group : $cat, 'ua' => ''];
            continue;
        }
        if (stripos($line, '#EXTVLCOPT:http-user-agent=') === 0) {
            if ($pending) $pending['ua'] = trim(substr($line, strlen('#EXTVLCOPT:http-user-agent=')));
            continue;
        }
        if ($line[0] === '#') continue;
        if (preg_match('/^(.+?),\s*#genre#\s*$/i', $line, $m)) { $cat = trim($m[1]); continue; }
        if ($pending !== null) {
            if (preg_match('#^https?://#i', $line) || preg_match('#^(rtmp|rtsp|udp)://#i', $line)) {
                $items[] = ['name' => $pending['name'] !== '' ? $pending['name'] : $line, 'url' => $line, 'logo' => $pending['logo'], 'cat' => $pending['cat'], 'ua' => $pending['ua']];
            } else $skipped++;
            $pending = null; continue;
        }
        // txt 行：名称,地址（名称里可能有逗号，取最后一个逗号前为名称需地址以协议开头）
        if (preg_match('/^(.+?),\s*((?:https?|rtmp|rtsp|udp):\/\/\S+)\s*$/i', $line, $m)) {
            $items[] = ['name' => trim($m[1]), 'url' => trim($m[2]), 'logo' => '', 'cat' => $cat, 'ua' => ''];
        } elseif (preg_match('#^(https?|rtmp|rtsp|udp)://#i', $line)) {
            $items[] = ['name' => $line, 'url' => $line, 'logo' => '', 'cat' => $cat, 'ua' => ''];
        } else $skipped++;
    }
    if ($pending !== null) $skipped++;
    return [$items, $skipped];
}
