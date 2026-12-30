<?php
// IPTV 管理系统 v1.3.19 核心：数据库、会话、工具函数
declare(strict_types=1);
date_default_timezone_set('Asia/Shanghai');
define('APP_VERSION', '1.3.19');
define('APP_AUTHOR', '风语轮迹');
define('APP_NAME', 'IPTV 管理系统');
// 页面 gzip 压缩：NAS 小带宽/弱 CPU 下明显减少传输量（下载类接口自行 header，gzhandler 自动跳过已设 Content-Encoding 的响应）
if (PHP_SAPI !== 'cli' && !headers_sent() && stripos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false
    && !in_array($_GET['r'] ?? '', ['export','backup_download','script_download','download_guard','export_cards'], true)) {
    ob_start('ob_gzhandler');
}

function db_path(): string { return dirname(__DIR__) . '/data/iptv.db'; }
function data_migrate(): void {
    $dir = dirname(__DIR__) . '/data';
    if (!is_file("$dir/index.html")) @file_put_contents("$dir/index.html", '');
    if (!is_file("$dir/.htaccess")) @file_put_contents("$dir/.htaccess", "Require all denied\nDeny from all\n");
    proxy_scripts_ensure();
}
// 安全自检：从公网视角试下载自己的数据库。Apache 靠 data/.htaccess 挡，
// Nginx 必须配 location ^~ /data/ { deny all; }，没配的话整个库（token/卡密/密码哈希）会被人下走。
// 结果缓存 1 天防总览频繁自测拖慢页面；设置页进入和「重新检测」强制实测（$force），
// 避免加了 Nginx deny 后警告还挂着旧结果。
function data_exposure_status(bool $force = false): string {
    $cached = setting('data_check_result'); $at = (int)setting('data_check_at', '0');
    if (!$force && $cached !== '' && time() - $at < 86400) return $cached;
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $dir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
    $url = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/data/iptv.db';
    $result = 'unknown';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_RANGE => '0-15', CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body !== false) $result = (str_starts_with((string)$body, 'SQLite format 3')) ? 'exposed' : 'safe';
        elseif ($code === 403 || $code === 404) $result = 'safe';
    }
    set_setting('data_check_result', $result); set_setting('data_check_at', (string)time());
    return $result;
}
function db_reset(): void { $GLOBALS['__iptv_pdo'] = null; }
function db(): PDO {
    if (!empty($GLOBALS['__iptv_pdo'])) return $GLOBALS['__iptv_pdo'];
    $dir = dirname(__DIR__) . '/data';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    data_migrate();
    $pdo = new PDO('sqlite:' . db_path());
    $GLOBALS['__iptv_pdo'] = $pdo;
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    // 性能：WAL 并发读、NORMAL 同步、页缓存、内存临时表、忙等待
    $pdo->exec("PRAGMA journal_mode=WAL");
    $pdo->exec("PRAGMA synchronous=NORMAL");
    $pdo->exec("PRAGMA cache_size=-8000");
    $pdo->exec("PRAGMA temp_store=MEMORY");
    $pdo->exec("PRAGMA busy_timeout=5000");
    // 结构版本守卫：已迁移过的库跳过全部建表/PRAGMA 检查，每请求少跑约 20 条 DDL
    if ((int)$pdo->query("PRAGMA user_version")->fetchColumn() >= 1319) return $pdo;
    $pdo->exec("CREATE TABLE IF NOT EXISTS admins(id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE NOT NULL, pass_hash TEXT NOT NULL, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS members(id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT UNIQUE NOT NULL, pass_hash TEXT NOT NULL, token TEXT UNIQUE NOT NULL, expire_at TEXT, status INTEGER NOT NULL DEFAULT 1, sub_count INTEGER NOT NULL DEFAULT 0, last_sub_at TEXT, last_sub_ip TEXT, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS categories(id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, sort INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS channels(id INTEGER PRIMARY KEY AUTOINCREMENT, cat_id INTEGER NOT NULL DEFAULT 0, name TEXT NOT NULL, url TEXT NOT NULL, logo TEXT NOT NULL DEFAULT '', ua TEXT NOT NULL DEFAULT '', sort INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 1)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS cards(id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE NOT NULL, days INTEGER NOT NULL, status INTEGER NOT NULL DEFAULT 0, batch TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', used_by INTEGER, used_at TEXT, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS settings(k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT '')");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sub_logs(id INTEGER PRIMARY KEY AUTOINCREMENT, member_id INTEGER NOT NULL, type TEXT NOT NULL, ip TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts(id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL, username TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, locked_until TEXT, updated_at TEXT NOT NULL, UNIQUE(ip, username))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS rate_limits(k TEXT PRIMARY KEY, n INTEGER NOT NULL DEFAULT 0, window_start INTEGER NOT NULL DEFAULT 0)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS play_logs(id INTEGER PRIMARY KEY AUTOINCREMENT, member_id INTEGER NOT NULL, channel_id INTEGER NOT NULL DEFAULT 0, ip TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL)");
    // 增量迁移（旧库补列）
    $cols = array_column($pdo->query("PRAGMA table_info(channels)")->fetchAll(), 'name');
    if (!in_array('referer', $cols, true)) $pdo->exec("ALTER TABLE channels ADD COLUMN referer TEXT NOT NULL DEFAULT ''");
    // v1.3.2 频道级源地址保护三态：follow 跟随全局 / proxy 强制代理 / direct 强制直连。
    // 运营商单播源（如联通单播）只认网内地址，云服务器代理连不上，这类频道设 direct，
    // 即使全局开代理订阅里也是直连地址；公网源可设 proxy 防盗。导入默认 follow。
    if (!in_array('protect_mode', $cols, true)) $pdo->exec("ALTER TABLE channels ADD COLUMN protect_mode TEXT NOT NULL DEFAULT 'follow'");
    // v1.3.5 分类级代理模式：整类设强制跳转/代理/直连（如联通/电信/移动单播分类设强制跳转秒开，
    // 不用逐频道改）。优先级：频道强制设置 > 分类模式 > 全局开关。导入分类默认 follow。
    $cols = array_column($pdo->query("PRAGMA table_info(categories)")->fetchAll(), 'name');
    if (!in_array('protect_mode', $cols, true)) $pdo->exec("ALTER TABLE categories ADD COLUMN protect_mode TEXT NOT NULL DEFAULT 'follow'");
    $cols = array_column($pdo->query("PRAGMA table_info(members)")->fetchAll(), 'name');
    if (!in_array('play_count', $cols, true)) $pdo->exec("ALTER TABLE members ADD COLUMN play_count INTEGER NOT NULL DEFAULT 0");
    if (!in_array('last_play_at', $cols, true)) $pdo->exec("ALTER TABLE members ADD COLUMN last_play_at TEXT");
    if (!in_array('last_play_ip', $cols, true)) $pdo->exec("ALTER TABLE members ADD COLUMN last_play_ip TEXT");
    if (!in_array('token_rotated_at', $cols, true)) $pdo->exec("ALTER TABLE members ADD COLUMN token_rotated_at TEXT");
    // 卡密使用者用户名快照：会员过期被自动删除后，卡密记录仍能看出是谁用的，不丢审计
    $cols = array_column($pdo->query("PRAGMA table_info(cards)")->fetchAll(), 'name');
    if (!in_array('used_name', $cols, true)) {
        $pdo->exec("ALTER TABLE cards ADD COLUMN used_name TEXT NOT NULL DEFAULT ''");
        $pdo->exec("UPDATE cards SET used_name=COALESCE((SELECT username FROM members WHERE members.id=cards.used_by),'') WHERE used_by IS NOT NULL");
    }
    // v1.3.7 频道多线路：一个频道多条线路，按运营商/省份定向选线。
    // 分类仍是内容分类（央视/卫视），运营商维度放线路标签，不重复建频道。
    $pdo->exec("CREATE TABLE IF NOT EXISTS channel_lines(id INTEGER PRIMARY KEY AUTOINCREMENT, channel_id INTEGER NOT NULL, url TEXT NOT NULL, operator TEXT NOT NULL DEFAULT '全网通', province TEXT NOT NULL DEFAULT '全国', protect_mode TEXT NOT NULL DEFAULT 'follow', ua TEXT NOT NULL DEFAULT '', referer TEXT NOT NULL DEFAULT '', sort INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 1)");
    // v1.3.11 线路「脚本签名」：触电类 PHP 代理脚本线路，play.php 跳转时自动附加时效签名
    $cols = array_column($pdo->query("PRAGMA table_info(channel_lines)")->fetchAll(), 'name');
    if (!in_array('script_sign', $cols, true)) $pdo->exec("ALTER TABLE channel_lines ADD COLUMN script_sign INTEGER NOT NULL DEFAULT 0");
    $cols = array_column($pdo->query("PRAGMA table_info(members)")->fetchAll(), 'name');
    if (!in_array('operator', $cols, true)) $pdo->exec("ALTER TABLE members ADD COLUMN operator TEXT NOT NULL DEFAULT '全网通'");
    if (!in_array('province', $cols, true)) $pdo->exec("ALTER TABLE members ADD COLUMN province TEXT NOT NULL DEFAULT '全国'");
    // 旧频道单 URL 迁移为一条全网通/全国线路，UA/Referer/代理模式一并带过去，数据不丢。
    // 标志位保证只迁一次，之后管理员删光某频道线路不会被自动加回。
    $flag = $pdo->query("SELECT v FROM settings WHERE k='v137_lines_migrated'")->fetch();
    if (!$flag) {
        $pdo->exec("INSERT INTO channel_lines(channel_id,url,operator,province,protect_mode,ua,referer,sort,enabled)
            SELECT id,url,'全网通','全国',protect_mode,ua,referer,0,1 FROM channels
            WHERE url<>'' AND id NOT IN (SELECT channel_id FROM channel_lines)");
        $pdo->exec("INSERT INTO settings(k,v) VALUES('v137_lines_migrated','1') ON CONFLICT(k) DO UPDATE SET v='1'");
    }
    // 常用查询索引（后台列表/订阅/日志统计），建一次后 IF NOT EXISTS 零成本
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_channels_cat ON channels(cat_id,sort,id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_channels_name ON channels(name)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_lines_channel ON channel_lines(channel_id,enabled,sort,id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_sub_logs_member ON sub_logs(member_id,created_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_play_logs_member ON play_logs(member_id,created_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_cards_status ON cards(status,id)");
    // v1.3.0 一次性迁移：代理默认关（不吃带宽）、IP 上限默认 3。老版本存过旧默认的切到新默认，
    // 管理员之后在设置里改的以改的为准（标志位保证只迁一次）。
    $flag = $pdo->query("SELECT v FROM settings WHERE k='v130_defaults'")->fetch();
    if (!$flag) {
        $pdo->exec("INSERT INTO settings(k,v) VALUES('source_protect','0') ON CONFLICT(k) DO UPDATE SET v='0'");
        $cur = $pdo->query("SELECT v FROM settings WHERE k='max_ips_24h'")->fetch();
        if (!$cur || (int)$cur['v'] <= 0) $pdo->exec("INSERT INTO settings(k,v) VALUES('max_ips_24h','3') ON CONFLICT(k) DO UPDATE SET v='3'");
        $pdo->exec("INSERT INTO settings(k,v) VALUES('v130_defaults','1') ON CONFLICT(k) DO UPDATE SET v='1'");
    }
    $pdo->exec("PRAGMA user_version=1319");
    return $pdo;
}
function q(string $sql, array $p = []): array { $s = db()->prepare($sql); $s->execute($p); return $s->fetchAll(); }
function q1(string $sql, array $p = []) { $r = q($sql, $p); return $r[0] ?? null; }
function ex(string $sql, array $p = []): void { db()->prepare($sql)->execute($p); }
// 设置整表请求内缓存：后台一页要读十几次设置，逐个查库在小服务器上明显拖慢，改为一次全读
function settings_all(): array {
    if (!isset($GLOBALS['__iptv_settings'])) {
        $GLOBALS['__iptv_settings'] = [];
        foreach (q("SELECT k,v FROM settings") as $r) $GLOBALS['__iptv_settings'][$r['k']] = (string)$r['v'];
    }
    return $GLOBALS['__iptv_settings'];
}
function setting(string $k, string $def = ''): string { $all = settings_all(); return $all[$k] ?? $def; }
function set_setting(string $k, string $v): void {
    ex("INSERT INTO settings(k,v) VALUES(?,?) ON CONFLICT(k) DO UPDATE SET v=excluded.v", [$k, $v]);
    if (isset($GLOBALS['__iptv_settings'])) $GLOBALS['__iptv_settings'][$k] = $v;
}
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
// token 在 URL 里，Referrer-Policy 防它顺着外链/图片请求漏到第三方；no-store 防缓存
function security_headers(): void {
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store');
}
// 固定窗口限流：窗口内超过 $max 次返回 true（已超限）。用于 token 爆破、卡密兑换爆破、注册刷号
function rate_limited(string $key, int $max, int $windowSec, bool $hit = true): bool {
    $now = time();
    $r = q1("SELECT n, window_start FROM rate_limits WHERE k=?", [$key]);
    if (!$r || $now - (int)$r['window_start'] >= $windowSec) {
        if ($hit) ex("INSERT INTO rate_limits(k,n,window_start) VALUES(?,1,?) ON CONFLICT(k) DO UPDATE SET n=1, window_start=excluded.window_start", [$key, $now]);
        return false;
    }
    if ((int)$r['n'] >= $max) return true;
    if ($hit) ex("UPDATE rate_limits SET n=n+1 WHERE k=?", [$key]);
    return false;
}
// 入库前清洗：去掉换行（防往订阅文件里注入假频道行）、限长
function clean_field(string $s, int $maxLen = 500): string {
    $s = trim(str_replace(["\r", "\n", "\0"], ' ', $s));
    return mb_substr($s, 0, $maxLen);
}
function valid_stream_url(string $url): bool {
    if (strlen($url) > 2000 || preg_match('/\s/', $url)) return false;
    // 文件夹脚本相对路径（如 proxy-scripts/itouchtv.php?id=1197，实际存 data/proxy-scripts/）
    if (is_proxy_script_url($url)) return resolve_proxy_script($url) !== null || !is_file(proxy_scripts_dir() . '/' . basename(parse_url(normalize_line_url($url), PHP_URL_PATH)));
    return (bool)preg_match('#^(https?|rtmp|rtsp|udp)://[^\s]+$#i', $url);
}
// 线路/会员的运营商与省份标签。会员未绑定默认全网通/全国，订阅走全网通线路。
function operators(): array { return ['全网通', '联通', '电信', '移动', '广电', '其它']; }
function provinces(): array {
    return ['全国', '北京', '天津', '河北', '山西', '内蒙古', '辽宁', '吉林', '黑龙江', '上海', '江苏',
        '浙江', '安徽', '福建', '江西', '山东', '河南', '湖北', '湖南', '广东', '广西', '海南', '重庆',
        '四川', '贵州', '云南', '西藏', '陕西', '甘肃', '青海', '宁夏', '新疆', '台湾', '香港', '澳门'];
}
function clean_operator($v): string { return in_array($v, operators(), true) ? $v : '全网通'; }
function clean_province($v): string { return in_array($v, provinces(), true) ? $v : '全国'; }
function line_tag(array $line): string {
    $op = $line['operator'] ?? '全网通'; $pr = $line['province'] ?? '全国';
    return ($pr === '全国' ? '' : $pr) . $op;
}
// 线路可见性（v1.3.8）：全网通线路所有人可见；运营商单播线路只对同运营商、
// 且省份匹配（线路省份=全国 或 与会员省份相同）的会员可见。选全网通的会员
// 看不到单播频道，选运营商的会员能看到该运营商单播 + 全网通频道。
function line_visible(array $line, string $operator, string $province): bool {
    $operator = clean_operator($operator); $province = clean_province($province);
    $op = clean_operator($line['operator'] ?? '全网通'); $pr = clean_province($line['province'] ?? '全国');
    if ($op === '全网通') return true;
    return $operator === $op && ($pr === '全国' || $pr === $province);
}
// 订阅选线：先按可见性过滤，再在可见线路里选：
// 同省同运营商 > 同运营商全国 > 同省全网通 > 全网通全国 > 外省全网通。
// 没有可见线路返回 null，频道不进订阅（不再拿不匹配的单播线路兜底）。
// $lines 应已按 sort,id 排好，同级取靠前的（管理员用排序定主备）。
function pick_line(array $lines, string $operator, string $province): ?array {
    $operator = clean_operator($operator); $province = clean_province($province);
    $score = function (array $l) use ($operator, $province): int {
        $op = $l['operator'] ?? '全网通'; $pr = $l['province'] ?? '全国';
        if ($operator !== '全网通' && $op === $operator && $province !== '全国' && $pr === $province) return 5;
        if ($operator !== '全网通' && $op === $operator && $pr === '全国') return 4;
        if ($op === '全网通' && $province !== '全国' && $pr === $province) return 3;
        if ($op === '全网通' && $pr === '全国') return 2;
        return 1; // 外省全网通线路，人人可见，优先级最低
    };
    $best = null; $bestScore = 0;
    foreach ($lines as $l) {
        if (!line_visible($l, $operator, $province)) continue;
        $sc = $score($l);
        if ($sc > $bestScore) { $bestScore = $sc; $best = $l; }
    }
    return $best;
}
// 某运营商/省份会员订阅里能看到的频道数（后台会员列表/会员中心预览用）
function visible_channel_count(string $operator, string $province): int {
    $linesByCh = [];
    foreach (q("SELECT * FROM channel_lines WHERE enabled=1 ORDER BY channel_id ASC, sort ASC, id ASC") as $l) {
        $linesByCh[(int)$l['channel_id']][] = $l;
    }
    $n = 0;
    foreach (q("SELECT c.id, c.url, c.protect_mode, c.ua, c.referer FROM channels c
                LEFT JOIN categories cat ON cat.id = c.cat_id
                WHERE c.enabled=1 AND (c.cat_id=0 OR cat.enabled=1)") as $ch) {
        $lines = $linesByCh[(int)$ch['id']] ?? [];
        if (!$lines && ($ch['url'] ?? '') !== '') {
            $lines = [['id' => 0, 'url' => $ch['url'], 'operator' => '全网通', 'province' => '全国']];
        }
        if ($lines && pick_line($lines, $operator, $province)) $n++;
    }
    return $n;
}
// 频道主线路同步回 channels 表旧字段（兼容旧导出/测试/回滚旧版），取第一条启用线路
function sync_channel_primary(int $channelId): void {
    $line = q1("SELECT * FROM channel_lines WHERE channel_id=? ORDER BY enabled DESC, sort ASC, id ASC LIMIT 1", [$channelId]);
    if ($line) ex("UPDATE channels SET url=?,ua=?,referer=?,protect_mode=? WHERE id=?",
        [$line['url'], $line['ua'], $line['referer'], $line['protect_mode'], $channelId]);
}
// 服务端签名密钥（分片代理地址签名用），存 settings，备份时清除
function server_secret(): string {
    $s = setting('server_secret');
    if (strlen($s) < 32) { $s = bin2hex(random_bytes(32)); set_setting('server_secret', $s); }
    return $s;
}
function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_decode(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/')); }
// 分片代理地址：只接受本站签发的（HMAC + 过期时间），不接受任意 url 参数，防 SSRF 拿服务器当跳板
function seg_sign(string $url, int $memberId, int $ttl = 0): string {
    $exp = time() + ($ttl > 0 ? $ttl : proxy_url_ttl());
    $payload = $exp . '|' . $memberId . '|' . $url;
    return b64u($payload) . '.' . hash_hmac('sha256', $payload, server_secret());
}
// 代理播放地址签名（v1.3.2）：play.php?sig=...，HMAC 绑定会员+频道+过期时间，
// 每次拉订阅现生成，会员 token 本身不出现在地址里。地址被转发出去，过期自动失效，
// 播放器重新拉订阅拿新地址。有效期后台可调（默认 6 小时）。
// 代理模式：light 轻量（只代理 m3u8 播放列表，分片直连源站 CDN，几乎不吃带宽，
// 但分片域名会暴露）；full 全代理（列表+分片都转发，藏得彻底，每个观众一份流量）。默认轻量。
function proxy_mode(): string { return setting('proxy_mode', 'light') === 'full' ? 'full' : 'light'; }
function proxy_url_ttl(): int {
    $h = (int)setting('proxy_url_ttl_hours', '6');
    return in_array($h, [1, 6, 12, 24], true) ? $h * 3600 : 21600;
}
// 脚本代理时效签名（v1.3.11）：触电类 PHP 脚本基础地址（如 php/itouchtv.php?id=xxx）
// 后台只存基础地址永不改；play.php 跳转前自动附加 exp+sign，签名覆盖脚本全部原始
// 参数+exp，与 play 签名共用同一把 server_secret，轮换密钥后脚本旧地址同步失效。
// 脚本端放 timed-proxy-guard.php 校验（后台设置防盗 TAB 可下载），无签名/过期/篡改 403。
function script_signed_url(string $base, ?int $exp = null): string {
    $parts = parse_url($base);
    if (!$parts || empty($parts['host'])) return $base;
    $params = [];
    if (!empty($parts['query'])) parse_str($parts['query'], $params);
    unset($params['exp'], $params['sign']);
    $params['exp'] = (string)($exp ?? (time() + proxy_url_ttl()));
    ksort($params);
    $params['sign'] = hash_hmac('sha256', http_build_query($params), server_secret());
    $auth = '';
    if (!empty($parts['user'])) $auth = $parts['user'] . (isset($parts['pass']) ? ':' . $parts['pass'] : '') . '@';
    return ($parts['scheme'] ?? 'http') . '://' . $auth . $parts['host']
        . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '/')
        . '?' . http_build_query($params);
}

// ---- proxy-scripts 文件夹脚本（v1.3.13 起放 data/proxy-scripts/）----
// 把正常 PHP 代理源码（如触电 itouchtv.php，未修改、能直接播放那种）在后台
// 「设置 → 文件夹脚本」上传到 data/proxy-scripts/，线路地址填
// proxy-scripts/itouchtv.php?id=1197，系统自动按脚本签名处理：订阅出签名 play
// 地址，play.php 验签（会员/频道/线路/时效）后才在服务端 include 执行脚本，
// 捕获其 302/输出再给播放器。无签名/过期/篡改不执行脚本。不用改脚本、不用部署
// 守卫/key、不用登录宝塔上传。脚本放 data/ 里（本就禁直接访问），不用再为
// proxy-scripts 改 Nginx；data 禁访问仍是安全默认，设置页有直访自检警告。
// v1.3.12 的根目录 proxy-scripts/ 方式废弃：旧脚本首次访问自动搬进 data。
function proxy_scripts_dir(): string { return dirname(__DIR__) . '/data/proxy-scripts'; }
// 自动建目录+保护文件，并把 v1.3.12 根目录 proxy-scripts/ 里的旧脚本搬过来（同名不覆盖）
function proxy_scripts_ensure(): void {
    $dir = proxy_scripts_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (!is_dir($dir)) return;
    if (!is_file("$dir/.htaccess")) @file_put_contents("$dir/.htaccess",
        "# Apache：禁止直接访问本目录所有文件（脚本只能经系统签名地址服务端执行）\nRequire all denied\n<IfModule !mod_authz_core.c>\n  Order deny,allow\n  Deny from all\n</IfModule>\n");
    if (!is_file("$dir/index.php")) @file_put_contents("$dir/index.php",
        "<?php\n// data/proxy-scripts/ 目录守卫：直接访问本目录一律 403。\nhttp_response_code(403);\nheader('Content-Type: text/plain; charset=utf-8');\nexit(\"403 Forbidden\\n\");\n");
    if (!is_file("$dir/index.html")) @file_put_contents("$dir/index.html", '');
    $legacy = dirname(__DIR__) . '/proxy-scripts';
    if (is_dir($legacy) && !is_file("$dir/.legacy-migrated")) {
        foreach (scandir($legacy) ?: [] as $f) {
            if (strtolower($f) === 'index.php' || strtolower(pathinfo($f, PATHINFO_EXTENSION)) !== 'php') continue;
            $src = "$legacy/$f"; $dst = "$dir/$f";
            if (is_file($src) && !is_link($src) && !file_exists($dst)) @copy($src, $dst);
        }
        @file_put_contents("$dir/.legacy-migrated", date('Y-m-d H:i:s') . "\n");
    }
}
// 上传/删除/下载共用的脚本文件名校验：只允许直属 .php，防穿越与保留名
function clean_script_name(string $name): ?string {
    $name = trim($name);
    if (str_contains($name, '/') || str_contains($name, '\\')) return null;
    if ($name === '' || strlen($name) > 120 || $name[0] === '.'
        || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.php$/', $name)
        || str_contains($name, '..') || strtolower($name) === 'index.php') return null;
    return $name;
}
// 归一化线路地址：本站完整 URL 指向 (data/)proxy-scripts/xxx.php 时转成相对路径存库，
// 换域名/端口不用改频道；相对路径去掉 ./ 和前导 /
function normalize_line_url(string $url): string {
    $url = trim($url);
    if (preg_match('#^(?:https?://([^/]+))?/?(?:\./)?(?:data/)?proxy-scripts/([^/?\#]+\.php)(\?[^\#]*)?$#i', $url, $m)) {
        $host = $m[1] ?? '';
        if ($host === '' || strcasecmp($host, $_SERVER['HTTP_HOST'] ?? '') === 0) {
            return 'proxy-scripts/' . rawurldecode($m[2]) . ($m[3] ?? '');
        }
    }
    return $url;
}
function is_proxy_script_url(string $url): bool {
    return (bool)preg_match('#^proxy-scripts/[^/?\#\\\\]+\.php(\?[^\#]*)?$#i', normalize_line_url($url));
}
// 解析并校验脚本文件：只允许 data/proxy-scripts/ 目录内直属 .php，防目录穿越
// （../、绝对路径、URL 编码绕过、子目录、符号链接跳出目录一律拒绝）。
// 返回 [绝对路径, 参数数组]，非法返回 null。
function resolve_proxy_script(string $url): ?array {
    $url = normalize_line_url($url);
    if (!preg_match('#^proxy-scripts/([^/?\#\\\\]+\.php)(\?(.*))?$#i', $url, $m)) return null;
    $file = rawurldecode($m[1]);
    if ($file !== basename($file) || str_contains($file, '..') || str_contains($file, "\0")
        || strtolower($file) === 'index.php') return null;
    proxy_scripts_ensure();
    $dir = realpath(proxy_scripts_dir());
    if ($dir === false) return null;
    $path = realpath($dir . '/' . $file);
    if ($path === false || dirname($path) !== $dir || !is_file($path)
        || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'php') return null;
    $params = [];
    if (!empty($m[3])) parse_str($m[3], $params);
    return [$path, $params, $file];
}
// 后台设置页列已放置脚本（文件名/大小/修改时间），确认放对位置；index.php 是守卫不列
function list_proxy_scripts(): array {
    proxy_scripts_ensure();
    $dir = proxy_scripts_dir();
    if (!is_dir($dir)) return [];
    $out = [];
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..' || strtolower($f) === 'index.php') continue;
        $p = $dir . '/' . $f;
        if (!is_file($p) || strtolower(pathinfo($f, PATHINFO_EXTENSION)) !== 'php') continue;
        $out[] = ['name' => $f, 'size' => filesize($p), 'mtime' => filemtime($p)];
    }
    usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
    return $out;
}
// 服务端执行 proxy-scripts 脚本：传 id 等参数，捕获输出与 Location/Content-Type。
// 脚本若 header('Location:') 后 exit，请求在此直接以 302 结束（播放器拿到跳转）；
// 正常返回则把捕获结果交调用方。脚本内凭据不进订阅/页面/日志（日志只记文件名）。
function run_proxy_script(string $url): array {
    $fail = ['ok' => false, 'location' => '', 'body' => '', 'code' => 0, 'content_type' => '', 'file' => '', 'error' => ''];
    $r = resolve_proxy_script($url);
    if (!$r) { $fail['error'] = '脚本不存在或路径不合法（只允许后台上传到 data/proxy-scripts/ 的 .php 文件）'; return $fail; }
    [$path, $params, $file] = $r;
    $fail['file'] = $file;
    $oldGet = $_GET; $oldReq = $_REQUEST; $oldCwd = getcwd();
    $oldServer = array_intersect_key($_SERVER, array_flip(['QUERY_STRING', 'REQUEST_URI', 'SCRIPT_NAME', 'PHP_SELF']));
    $_GET = $params; $_REQUEST = $params;
    $_SERVER['QUERY_STRING'] = http_build_query($params);
    $_SERVER['REQUEST_URI'] = '/proxy-scripts/' . $file . ($_SERVER['QUERY_STRING'] !== '' ? '?' . $_SERVER['QUERY_STRING'] : '');
    $_SERVER['SCRIPT_NAME'] = '/proxy-scripts/' . $file;
    $_SERVER['PHP_SELF'] = $_SERVER['SCRIPT_NAME'];
    if (!defined('IPTV_PROXY_SCRIPT')) define('IPTV_PROXY_SCRIPT', true);
    $before = headers_list();
    ob_start();
    try {
        chdir(dirname($path)); // 脚本相对 include/读文件按自己目录走
        include $path;
    } catch (Throwable $e) {
        $fail['error'] = '脚本执行出错';
    }
    $body = (string)ob_get_clean();
    chdir($oldCwd);
    $_GET = $oldGet; $_REQUEST = $oldReq;
    foreach ($oldServer as $k => $v) $_SERVER[$k] = $v;
    $location = ''; $ctype = '';
    foreach (array_diff(headers_list(), $before) as $h) {
        if (stripos($h, 'Location:') === 0) $location = trim(substr($h, 9));
        if (stripos($h, 'Content-Type:') === 0) $ctype = trim(substr($h, 13));
    }
    if ($location !== '') @header_remove('Location');
    if ($ctype !== '') @header_remove('Content-Type');
    $code = http_response_code() ?: 200;
    return ['ok' => $fail['error'] === '' && ($location !== '' || $body !== ''),
        'location' => $location, 'body' => $body, 'code' => $code,
        'content_type' => $ctype, 'file' => $file, 'error' => $fail['error']];
}
function play_sign(int $memberId, int $channelId, int $lineId = 0): string {
    // 签名绑定会员+频道+线路：订阅选了哪条线路，播放就走哪条，改参数过不了 HMAC
    $payload = (time() + proxy_url_ttl()) . '|' . $memberId . '|' . $channelId . '|' . $lineId;
    return b64u($payload) . '.' . hash_hmac('sha256', 'play:' . $payload, server_secret());
}
function play_verify(string $sig): ?array {
    $pos = strrpos($sig, '.');
    if ($pos === false) return null;
    $payload = b64u_decode(substr($sig, 0, $pos));
    if (!hash_equals(hash_hmac('sha256', 'play:' . $payload, server_secret()), substr($sig, $pos + 1))) return null;
    $parts = explode('|', $payload, 4);
    if (count($parts) < 3 || (int)$parts[0] < time()) return null;
    return ['member_id' => (int)$parts[1], 'channel_id' => (int)$parts[2], 'line_id' => (int)($parts[3] ?? 0)];
}
function seg_verify(string $sig): ?array {
    $pos = strrpos($sig, '.');
    if ($pos === false) return null;
    $payload = b64u_decode(substr($sig, 0, $pos));
    if (!hash_equals(hash_hmac('sha256', $payload, server_secret()), substr($sig, $pos + 1))) return null;
    $parts = explode('|', $payload, 3);
    if (count($parts) !== 3 || (int)$parts[0] < time()) return null;
    return ['member_id' => (int)$parts[1], 'url' => $parts[2]];
}
// 代理抓取前的安全检查：只 http/https；默认拒绝内网/保留地址（防导入的恶意源把服务器当内网跳板），
// 管理员可在设置里放行内网源（自家 udpxy 等场景）
function proxy_url_allowed(string $url): bool {
    $p = parse_url($url);
    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host'])) return false;
    if (setting('allow_lan_source', '0') === '1') return true;
    $host = trim($p['host'], '[]');
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (str_contains($host, ':')) $ips = [$host]; // IPv6 字面量
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return false;
    }
    return $ips !== [] || !filter_var($host, FILTER_VALIDATE_IP); // 解析不到域名时交给 curl 报错，不在此放行 IP 字面量
}
// 会员 24 小时内不同 IP 数（订阅+播放），后台可见、超限拦截用
function member_ip_count_24h(int $memberId): int {
    $since = date('Y-m-d H:i:s', time() - 86400);
    $r = q1("SELECT COUNT(DISTINCT ip) c FROM (SELECT ip FROM sub_logs WHERE member_id=? AND created_at>? UNION SELECT ip FROM play_logs WHERE member_id=? AND created_at>?)",
        [$memberId, $since, $memberId, $since]);
    return (int)($r['c'] ?? 0);
}
function member_ip_over_limit(array $m): bool {
    $limit = (int)setting('max_ips_24h', '3');
    if ($limit <= 0) return false;
    $ips = member_ip_count_24h((int)$m['id']);
    if ($ips < $limit) return false;
    // 已达上限时，老 IP 放行、新 IP 拦截
    $since = date('Y-m-d H:i:s', time() - 86400);
    $known = q1("SELECT 1 x FROM (SELECT ip FROM sub_logs WHERE member_id=? AND created_at>? UNION SELECT ip FROM play_logs WHERE member_id=? AND created_at>?) WHERE ip=?",
        [$m['id'], $since, $m['id'], $since, client_ip()]);
    return !$known;
}

function session_boot(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/', 'secure' => $https]);
    session_start();
    // 登录态 12 小时无操作过期
    if (!empty($_SESSION['admin_id']) || !empty($_SESSION['member_id'])) {
        if (isset($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > 43200) {
            unset($_SESSION['admin_id'], $_SESSION['member_id']);
        }
        $_SESSION['last_seen'] = time();
    }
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

// 登录限流：同 IP+用户名 5 次失败锁 10 分钟；同 IP 换用户名扫号 20 次也锁
function login_locked(string $user): bool {
    foreach ([$user, '*'] as $u) {
        $r = q1("SELECT locked_until FROM login_attempts WHERE ip=? AND username=?", [client_ip(), $u]);
        if ($r && $r['locked_until'] && strtotime($r['locked_until']) > time()) return true;
    }
    return false;
}
function login_fail(string $user): void {
    foreach ([[$user, 5], ['*', 20]] as [$u, $max]) {
        $r = q1("SELECT attempts FROM login_attempts WHERE ip=? AND username=?", [client_ip(), $u]);
        $n = ($r ? (int)$r['attempts'] : 0) + 1;
        $lock = $n >= $max ? date('Y-m-d H:i:s', time() + 600) : null;
        ex("INSERT INTO login_attempts(ip,username,attempts,locked_until,updated_at) VALUES(?,?,?,?,?) ON CONFLICT(ip,username) DO UPDATE SET attempts=excluded.attempts, locked_until=excluded.locked_until, updated_at=excluded.updated_at",
           [client_ip(), $u, $n >= $max ? 0 : $n, $lock, now()]);
    }
}
function login_ok(string $user): void { ex("DELETE FROM login_attempts WHERE ip=? AND username=?", [client_ip(), $user]); }

function admin(): ?array { session_boot(); $id = $_SESSION['admin_id'] ?? 0; if (!$id) return null; if (($_SESSION['__admin_cache']['id'] ?? 0) == $id) return $_SESSION['__admin_cache']; $a = q1("SELECT * FROM admins WHERE id=?", [$id]); if ($a) $_SESSION['__admin_cache'] = $a; return $a; }
function member(): ?array { session_boot(); $id = $_SESSION['member_id'] ?? 0; return $id ? q1("SELECT * FROM members WHERE id=?", [$id]) : null; }
function new_token(): string { return bin2hex(random_bytes(16)); } // 32 位十六进制
function member_valid(array $m): bool { return (int)$m['status'] === 1 && $m['expire_at'] && strtotime($m['expire_at']) > time(); }
function days_left(array $m): int { if (!$m['expire_at']) return 0; return max(0, (int)ceil((strtotime($m['expire_at']) - time()) / 86400)); }
function member_expired(array $m): bool { return !$m['expire_at'] || strtotime($m['expire_at']) <= time(); }
// 过期保留天数（宽限期）：默认 30 天。过期后这段时间里还能登录兑换续费；
// 超过还没续费，账号自动删除。设 0 = 过期即删（下次清理触发时），会员就没有续费机会，慎用。
function expire_grace_days(): int { return max(0, min(3650, (int)setting('expire_grace_days', '30'))); }
// 过期会员的自动删除时间（未过期或未开通返回 null）
function member_delete_at(array $m): ?int {
    if (!$m['expire_at'] || strtotime($m['expire_at']) > time()) return null;
    return strtotime($m['expire_at']) + expire_grace_days() * 86400;
}
// 自动删除过期超过宽限期的会员：账号、订阅 token、拉取/播放记录一并清掉；
// 卡密记录保留（used_name 快照还在，能看出是谁用的）。管理员在 admins 表，永不受影响。
// 触发：有人访问时伪定时（每小时最多跑一次）、宝塔计划任务触发地址、后台会员列表打开时。
function cleanup_expired_members(bool $force = false): int {
    if (!$force) {
        $last = (int)setting('member_cleanup_at', '0');
        if (time() - $last < 3600) return 0;
    }
    set_setting('member_cleanup_at', (string)time());
    $cutoff = date('Y-m-d H:i:s', time() - expire_grace_days() * 86400);
    $rows = q("SELECT id FROM members WHERE expire_at IS NOT NULL AND expire_at <= ?", [$cutoff]);
    if (!$rows) return 0;
    $pdo = db();
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        foreach ($rows as $r) {
            ex("DELETE FROM sub_logs WHERE member_id=?", [$r['id']]);
            ex("DELETE FROM play_logs WHERE member_id=?", [$r['id']]);
            ex("DELETE FROM members WHERE id=?", [$r['id']]);
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        return 0;
    }
    return count($rows);
}

function gen_card_code(): string {
    $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // 去掉易混的 I L O 0 1
    $parts = [];
    for ($i = 0; $i < 4; $i++) { $p = ''; for ($j = 0; $j < 4; $j++) $p .= $chars[random_int(0, strlen($chars) - 1)]; $parts[] = $p; }
    return implode('-', $parts);
}


// ---- 不吃带宽的防盗：泄露指纹 ----
// 每个会员的订阅在每个分类内做确定性微调：相邻频道按会员种子决定是否交换。
// 顺序看着还是原来的顺序，但每个会员的排列组合不同；订阅被转发泄露时，
// 管理员在后台「泄露溯源」粘贴泄露的订阅，就能比对出是哪个会员的。
function fingerprint_enabled(): bool { return setting('fingerprint', '1') === '1'; }
function fingerprint_code(int $memberId): string {
    $chk = strtoupper(substr(hash_hmac('sha256', 'fp:' . $memberId, server_secret()), 0, 4));
    return 'M' . $memberId . '-' . $chk;
}
function fingerprint_order(array $chs, int $memberId): array {
    $chs = array_values($chs);
    for ($i = 0; $i + 1 < count($chs); $i += 2) {
        $h = hash_hmac('sha256', 'fp:' . $memberId . ':' . $chs[$i]['id'] . ':' . $chs[$i + 1]['id'], server_secret());
        if (hexdec(substr($h, 0, 2)) % 2 === 0) { $t = $chs[$i]; $chs[$i] = $chs[$i + 1]; $chs[$i + 1] = $t; }
    }
    return $chs;
}
// token 自动轮换（默认关）：开启后每 N 天订阅地址自动换新，旧地址失效，
// 防地址被长期转发；代价是会员要到会员中心复制新地址填回播放器。
function token_rotate_due(array $m): bool {
    $days = (int)setting('token_rotate_days', '0');
    if ($days <= 0) return false;
    $at = $m['token_rotated_at'] ?? null;
    if (!$at) { ex("UPDATE members SET token_rotated_at=? WHERE id=?", [now(), $m['id']]); return false; }
    return strtotime($at) + $days * 86400 <= time();
}
function member_pull_count_1h(int $memberId): int {
    $r = q1("SELECT COUNT(*) c FROM sub_logs WHERE member_id=? AND created_at>?", [$memberId, date('Y-m-d H:i:s', time() - 3600)]);
    return (int)($r['c'] ?? 0);
}
function member_pull_count_24h(int $memberId): int {
    $r = q1("SELECT COUNT(*) c FROM sub_logs WHERE member_id=? AND created_at>?", [$memberId, date('Y-m-d H:i:s', time() - 86400)]);
    return (int)($r['c'] ?? 0);
}

// 频道实际是否走代理：频道三态优先于全局开关（follow 才看全局）
// udpxy 组播/TS 直播流识别：http://服务器:10009/udp/239.x.x.x:端口 这类没有 m3u8 列表。
// 轻量模式订阅里仍是签名地址，play.php 校验后 302 跳真实源（不转发、不吃带宽，
// 联通单播源靠播放器在网内直连）；只有管理员明确选全代理才转发（双倍吃带宽）
function channel_is_stream_url(string $url): bool {
    $path = strtolower(parse_url($url, PHP_URL_PATH) ?? '');
    return strpos($path, '/udp/') !== false || strpos($path, '/rtp/') !== false
        || preg_match('#\.(ts|flv|mp4)$#', $path);
}
// 最终模式：线路强制设置 > 频道旧设置 > 分类模式 > 全局开关。返回 proxy/redirect/direct
function effective_protect_mode(array $ch, string $catMode = 'follow', ?array $line = null): string {
    if ($line && in_array($line['protect_mode'] ?? 'follow', ['proxy', 'redirect', 'direct'], true)) return $line['protect_mode'];
    $mode = $ch['protect_mode'] ?? 'follow';
    if (in_array($mode, ['proxy', 'redirect', 'direct'], true)) return $mode;
    if (in_array($catMode, ['proxy', 'redirect', 'direct'], true)) return $catMode;
    return setting('source_protect', '0') === '1' ? 'proxy' : 'direct';
}
function protect_mode_label(string $mode): string {
    return ['proxy' => '强制代理', 'redirect' => '强制跳转', 'direct' => '强制直连'][$mode] ?? '跟随分类/全局';
}
function channel_use_proxy(array $ch, string $catMode = 'follow', ?array $line = null): bool {
    return effective_protect_mode($ch, $catMode, $line) !== 'direct'; // 跳转模式订阅里也是签名地址
}
// 订阅/导出内容生成。$onlyEnabled=true 时只输出启用分类+启用频道+启用线路。
// 会员订阅（$protectMemberId 非空）：按会员运营商/省份过滤频道并每频道选一条线路，
// 没有可见线路的频道不进订阅，分类下频道全被过滤时该分类也不出现。
// 线路模式决定走签名代理地址还是直连真实源。管理员导出：$exportOperator='all' 输出全部线路
// （同名多行，播放器当备线），给具体运营商则按同样的可见性规则过滤+选线输出真实地址。
// 全程 3 条查询（分类/频道/线路）内存分组，不再逐分类查频道。
function build_playlist(string $type, bool $onlyEnabled = true, string $protectMemberId = '', string $baseUrl = '', ?array $fpMember = null, string $exportOperator = '', string $exportProvince = '全国'): string {
    $globalUa = trim(setting('global_ua'));
    $cats = q("SELECT * FROM categories" . ($onlyEnabled ? " WHERE enabled=1" : "") . " ORDER BY sort ASC, id ASC");
    $catMode = []; $catName = [];
    foreach ($cats as $c) { $catMode[(int)$c['id']] = $c['protect_mode'] ?? 'follow'; $catName[(int)$c['id']] = $c['name']; }
    $chs = q("SELECT * FROM channels" . ($onlyEnabled ? " WHERE enabled=1" : "") . " ORDER BY cat_id ASC, sort ASC, id ASC");
    $linesByCh = [];
    foreach (q("SELECT * FROM channel_lines" . ($onlyEnabled ? " WHERE enabled=1" : "") . " ORDER BY channel_id ASC, sort ASC, id ASC") as $l) {
        $linesByCh[(int)$l['channel_id']][] = $l;
    }
    $operator = $fpMember ? clean_operator($fpMember['operator'] ?? '全网通') : clean_operator($exportOperator !== '' && $exportOperator !== 'all' ? $exportOperator : '全网通');
    $province = $fpMember ? clean_province($fpMember['province'] ?? '全国') : clean_province($exportProvince);
    $allLines = $protectMemberId === '' && $exportOperator === 'all';

    // 组装条目：[分类名, 频道, 线路, 分类模式]
    $entries = [];
    $byCat = [];
    foreach ($chs as $ch) {
        $cid = (int)$ch['cat_id'];
        if ($cid !== 0 && !isset($catName[$cid])) continue; // 分类停用/不存在
        $lines = $linesByCh[(int)$ch['id']] ?? [];
        if (!$lines) {
            // 无线路的旧频道兜底：用频道旧字段合成一条（迁移后一般不会走到）
            if (($ch['url'] ?? '') === '') continue;
            $lines = [['id' => 0, 'url' => $ch['url'], 'operator' => '全网通', 'province' => '全国',
                'protect_mode' => $ch['protect_mode'] ?? 'follow', 'ua' => $ch['ua'] ?? '', 'referer' => $ch['referer'] ?? '']];
        }
        $picked = $allLines ? $lines : [pick_line($lines, $operator, $province)];
        foreach ($picked as $line) {
            if ($line) $byCat[$cid][] = [$ch, $line];
        }
    }
    $groups = [];
    foreach ($cats as $c) {
        $cid = (int)$c['id'];
        if (!empty($byCat[$cid])) {
            $items = $byCat[$cid];
            if ($fpMember && fingerprint_enabled() && !$allLines) {
                // 指纹微调按频道顺序：先对频道去重排序再映射回条目（每频道一条时等价旧逻辑）
                $order = fingerprint_order(array_column($items, 0), (int)$fpMember['id']);
                $pos = [];
                foreach ($order as $i => $ch) $pos[(int)$ch['id']] = $i;
                usort($items, fn($a, $b) => $pos[(int)$a[0]['id']] <=> $pos[(int)$b[0]['id']]);
            }
            $groups[] = [$c['name'], $items, $catMode[$cid]];
        }
    }
    if (!empty($byCat[0])) $groups[] = ['未分类', $byCat[0], 'follow'];

    $useProxy = function (array $ch, array $line, string $cm) use ($protectMemberId): bool {
        // 脚本签名线路订阅里也必须是签名 play 地址（play.php 验签后带时效签名跳脚本），
        // 即使代理模式是直连也不下发脚本基础地址
        if ($protectMemberId === '') return false;
        // proxy-scripts/ 文件夹脚本自动签名（不用开开关），订阅永不下发脚本路径
        if (is_proxy_script_url($line['url'])) return true;
        return preg_match('#^https?://#i', $line['url'])
            && (!empty($line['script_sign']) || channel_use_proxy($ch, $cm, $line));
    };
    $entryUrl = function (array $ch, array $line, string $cm) use ($protectMemberId, $baseUrl, $useProxy): string {
        if ($useProxy($ch, $line, $cm)) return $baseUrl . 'play.php?sig=' . play_sign((int)$protectMemberId, (int)$ch['id'], (int)$line['id']);
        return $line['url'];
    };
    $out = [];
    if ($type === 'm3u') {
        $out[] = '#EXTM3U';
        if ($fpMember && fingerprint_enabled()) $out[] = '#FP:' . fingerprint_code((int)$fpMember['id']);
        foreach ($groups as [$name, $items, $cm]) {
            foreach ($items as [$ch, $line]) {
                $logo = $ch['logo'] !== '' ? ' tvg-logo="' . str_replace('"', '', $ch['logo']) . '"' : '';
                $out[] = '#EXTINF:-1' . $logo . ' group-title="' . str_replace('"', '', $name) . '",' . $ch['name'];
                if (!$useProxy($ch, $line, $cm)) {
                    $ua = trim($line['ua'] ?? '') !== '' ? trim($line['ua']) : $globalUa;
                    if ($ua !== '') $out[] = '#EXTVLCOPT:http-user-agent=' . $ua;
                    if (trim($line['referer'] ?? '') !== '') $out[] = '#EXTVLCOPT:http-referrer=' . trim($line['referer']);
                }
                $out[] = $entryUrl($ch, $line, $cm);
            }
        }
    } else {
        $hasDirect = false;
        foreach ($groups as [, $items, $cm]) foreach ($items as [$ch, $line]) if (!$useProxy($ch, $line, $cm)) { $hasDirect = true; break 2; }
        if ($globalUa !== '' && $hasDirect) $out[] = '#UA=' . $globalUa;
        foreach ($groups as [$name, $items, $cm]) {
            $out[] = $name . ',#genre#';
            foreach ($items as [$ch, $line]) $out[] = $ch['name'] . ',' . $entryUrl($ch, $line, $cm);
        }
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
            $pending = ['name' => $name, 'logo' => $logo, 'cat' => $group !== '' ? $group : $cat, 'ua' => '', 'referer' => ''];
            continue;
        }
        if (stripos($line, '#EXTVLCOPT:http-user-agent=') === 0) {
            if ($pending) $pending['ua'] = trim(substr($line, strlen('#EXTVLCOPT:http-user-agent=')));
            continue;
        }
        if (stripos($line, '#EXTVLCOPT:http-referrer=') === 0) {
            if ($pending) $pending['referer'] = trim(substr($line, strlen('#EXTVLCOPT:http-referrer=')));
            continue;
        }
        if ($line[0] === '#') continue;
        if (preg_match('/^(.+?),\s*#genre#\s*$/i', $line, $m)) { $cat = trim($m[1]); continue; }
        if ($pending !== null) {
            if (preg_match('#^https?://#i', $line) || preg_match('#^(rtmp|rtsp|udp)://#i', $line) || is_proxy_script_url($line)) {
                $items[] = ['name' => $pending['name'] !== '' ? $pending['name'] : $line, 'url' => $line, 'logo' => $pending['logo'], 'cat' => $pending['cat'], 'ua' => $pending['ua'], 'referer' => $pending['referer']];
            } else $skipped++;
            $pending = null; continue;
        }
        // txt 行：名称,地址（名称里可能有逗号，取最后一个逗号前为名称需地址以协议开头）
        if (preg_match('/^(.+?),\s*((?:(?:https?|rtmp|rtsp|udp):\/\/|proxy-scripts\/)\S+)\s*$/i', $line, $m)) {
            $items[] = ['name' => trim($m[1]), 'url' => trim($m[2]), 'logo' => '', 'cat' => $cat, 'ua' => '', 'referer' => ''];
        } elseif (preg_match('#^(https?|rtmp|rtsp|udp)://#i', $line) || is_proxy_script_url($line)) {
            $items[] = ['name' => $line, 'url' => $line, 'logo' => '', 'cat' => $cat, 'ua' => '', 'referer' => ''];
        } else $skipped++;
    }
    if ($pending !== null) $skipped++;
    return [$items, $skipped];
}
