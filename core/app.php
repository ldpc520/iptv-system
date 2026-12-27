<?php
// IPTV 管理系统 v1.1.2 核心：数据库、会话、工具函数
declare(strict_types=1);
date_default_timezone_set('Asia/Shanghai');
define('APP_VERSION', '1.1.2');
define('APP_AUTHOR', '风语轮迹');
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
// 8 组素雅双色主题：主色/辅色为原始色值成对使用，其余为同色系派生（文字加深保对比度、侧栏/背景基底）。
// 默认 turquoise（松石+素灰）派生值与 v1.1.0 原样式一致，切换不改变默认外观。
function theme_palettes(): array {
    // [主色名, 辅色名, 主色, 辅色, accent-text, accent-dark, bg, sidebar, sidebar-deep, line, soft, on-accent]
    return [
        'rose'      => ['蔷薇', '湛蓝', '#ED765F', '#1F3D55', '#C8503C', '#A63E2E', '#F6F1EE', '#1F3D55', '#162E40', '#E8D8D2', '#FBE9E4', '#3D1D14'],
        'luodian'   => ['螺甸紫', '芡实白', '#737699', '#E2E2E4', '#5B5E7D', '#454866', '#E2E2E4', '#454866', '#383B52', '#D2D3DC', '#ECECF0', '#FFFFFF'],
        'wasong'    => ['瓦松绿', '凝脂', '#6C8C74', '#F1E7CC', '#4F7058', '#3E5A46', '#F1E7CC', '#40584A', '#33463B', '#D8DCC8', '#E7EFE4', '#FFFFFF'],
        'coral'     => ['珊瑚红', '奶霜白', '#E8877D', '#F6E0C8', '#B44A40', '#93403A', '#F6E0C8', '#6B443F', '#573631', '#ECD2C2', '#FBE3DC', '#40201B'],
        'qiubo'     => ['秋波', '浅米', '#68AEC6', '#F9F9DD', '#37748E', '#2C5E73', '#F9F9DD', '#315E6E', '#274B57', '#D4E2D8', '#E2F0F4', '#17333F'],
        'mihuang'   => ['蜜黄', '月魄', '#FBD159', '#B2B6B5', '#8A6D00', '#6E5700', '#F1F0E4', '#5F6663', '#4C524F', '#DDD8BE', '#FFF0B8', '#4A3A00'],
        'lotus'     => ['荷叶绿', '珍珠灰', '#8CB782', '#F2EFE7', '#527F4B', '#41663C', '#F2EFE7', '#405A3D', '#33482F', '#D5DFCA', '#E6EFE0', '#22331F'],
        'turquoise' => ['松石', '素灰色', '#6CA9AE', '#576570', '#3F7D83', '#2F5F64', '#EEF3F3', '#3D4A52', '#323E45', '#DDE5E7', '#E7F0F0', '#FFFFFF'],
    ];
}
function theme_palette_key(): string {
    $k = setting('theme_palette', 'turquoise');
    return isset(theme_palettes()[$k]) ? $k : 'turquoise';
}
// 输出 :root{} 变量（特异性与 style.css 的 :root 相同且在其后加载，不要改成 html{}）
function theme_style(): string {
    $p = theme_palettes()[theme_palette_key()];
    return '<style>:root{--accent:' . $p[2] . ';--aux:' . $p[3]
        . ';--accent-text:' . $p[4] . ';--accent-dark:' . $p[5]
        . ';--bg:' . $p[6] . ';--sidebar:' . $p[7] . ';--sidebar-deep:' . $p[8]
        . ';--line:' . $p[9] . ';--soft:' . $p[10] . ';--on-accent:' . $p[11] . '}</style>';
}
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
