<?php
// IPTV 管理系统 在线升级：拉清单 → 比版本 → 多源下载 → 校验 → 备份 → 原子覆盖
// 清单地址与下载源写死在代码里（国内源优先），后台不显示、不提供修改入口。
// 覆盖时跳过 data/、config.php、preview/、.git/，数据库与配置永不被升级包动到。
// 每一步写 data/upgrade.log；请求中途断开时，日志最后一行即卡住的位置。
declare(strict_types=1);

/* ---------------- 基础：路径 / 日志 / 版本号 ---------------- */

function up_root(): string { return dirname(__DIR__); }
function up_data_dir(): string { return up_root() . '/data'; }

function up_current_version(): string
{
    return defined('APP_VERSION') ? up_norm_version((string)APP_VERSION) : '0';
}

function up_norm_version(string $v): string
{
    return ltrim(trim($v), 'vV');
}

// 日志限大小：超过 256KB 只保留尾部约 128KB，避免无限增长
function up_log(string $step): void
{
    $dir = up_data_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (!is_dir($dir) || !is_writable($dir)) return;
    $file = $dir . '/upgrade.log';
    if (is_file($file) && filesize($file) > 256 * 1024) {
        $tail = @file_get_contents($file, false, null, max(0, filesize($file) - 128 * 1024));
        if ($tail !== false) {
            $nl = strpos($tail, "\n");
            if ($nl !== false) $tail = substr($tail, $nl + 1); // 从完整一行开始
            @file_put_contents($file, $tail, LOCK_EX);
        }
    }
    @file_put_contents($file, date('Y-m-d H:i:s') . ' ' . $step . PHP_EOL, FILE_APPEND | LOCK_EX);
}

// 返回日志尾部（最多约 8KB），没有日志返回空串
function up_last_log(): string
{
    $file = up_data_dir() . '/upgrade.log';
    if (!is_file($file)) return '';
    $size = filesize($file);
    $text = @file_get_contents($file, false, null, max(0, $size - 8192));
    if ($text === false) return '';
    if ($size > 8192) {
        $nl = strpos($text, "\n");
        if ($nl !== false) $text = substr($text, $nl + 1);
    }
    return trim($text);
}

// 解析 upgrade.log 为条目数组（新→旧）：每行「时间 说明」，按关键词分 成功/失败/检测。
// 日志文件格式不变，只改显示；解析不了的行也原样列出，不丢记录。
function up_log_entries(): array
{
    $file = up_data_dir() . '/upgrade.log';
    if (!is_file($file)) return [];
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    foreach (array_reverse($lines) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $time = ''; $text = $line;
        if (preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})\s+(.*)$/', $line, $m)) {
            $time = $m[1]; $text = $m[2];
        }
        if (preg_match('/失败|无效|不通过|无法|没找到|异常|拒绝|未执行/', $text)) {
            $kind = 'fail'; $label = '失败';
        } elseif (preg_match('/升级完成|下载成功|校验通过|已是最新|已备份|解压完成/', $text)) {
            $kind = 'ok'; $label = '成功';
        } else {
            $kind = 'info'; $label = '检测';
        }
        $out[] = ['time' => $time, 'text' => $text, 'kind' => $kind, 'label' => $label];
    }
    return $out;
}

// 清空升级记录（删日志文件，下次升级自动重建）
function up_clear_log(): bool
{
    $file = up_data_dir() . '/upgrade.log';
    return !is_file($file) || @unlink($file);
}

/* ---------------- 清单 ---------------- */

// 服务器环境变量覆盖（本地测试用）：设了就只用它，下载也只用清单 url
function up_env_manifest(): ?string
{
    $v = getenv('IPTV_UPGRADE_MANIFEST');
    if ($v === false || trim($v) === '') $v = $_SERVER['IPTV_UPGRADE_MANIFEST'] ?? ($_ENV['IPTV_UPGRADE_MANIFEST'] ?? '');
    $v = trim((string)$v);
    return $v !== '' ? $v : null;
}

function up_manifest_urls(): array
{
    $env = up_env_manifest();
    if ($env !== null) return [$env];
    return [
        'https://img.sdjy.eu.org/Online-Update/iptv-system/version.json',
        'https://gh-proxy.com/https://raw.githubusercontent.com/ldpc520/iptv-system/main/version.json',
        'https://ghproxy.net/https://raw.githubusercontent.com/ldpc520/iptv-system/main/version.json',
        'https://mirror.ghproxy.com/https://raw.githubusercontent.com/ldpc520/iptv-system/main/version.json',
        'https://ghfast.top/https://raw.githubusercontent.com/ldpc520/iptv-system/main/version.json',
        'https://cdn.jsdelivr.net/gh/ldpc520/iptv-system@main/version.json',
        'https://raw.githubusercontent.com/ldpc520/iptv-system/main/version.json',
    ];
}

// 逐个拉取清单（每源超时 8 秒，加时间戳防缓存），json 含 version 才算成功。
// 加速源偶尔缓存旧清单：拿到比当前新的版本直接用；只拿到旧版本时继续查下一个源，
// 避免旧缓存把新版挡住误报「已是最新」。全部查完取版本最高的那个。
function up_fetch_manifest(?array $urls = null): ?array
{
    $best = null;
    foreach ($urls ?? up_manifest_urls() as $u) {
        $sep = strpos($u, '?') === false ? '?' : '&';
        $json = up_http_get($u . $sep . 't=' . time(), 8, 256 * 1024);
        if ($json === null) continue;
        $m = json_decode($json, true);
        if (!is_array($m) || empty($m['version']) || !is_scalar($m['version'])) continue;
        $v = up_norm_version((string)$m['version']);
        if (version_compare($v, up_current_version(), '>')) return $m;
        if ($best === null || version_compare($v, up_norm_version((string)$best['version']), '>')) $best = $m;
    }
    return $best;
}

// 版本检测规则（v1.3.7，Ming 定）：只在首次打开后台或刷新后台时检测一次，
// 切换标签页不检测。结果存 session，渲染只读缓存不阻塞页面；
// 前端在首次打开/刷新时异步调 index.php?r=update_check 刷新缓存并更新角标。
// 升级页保留手动「立即检测」。R2 源仍排第一。
function up_cached_update(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) return null;
    return $_SESSION['up_update'] ?? null;
}
function up_update_checked(): bool
{
    return session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['up_checked_at']);
}
function up_store_update(?array $info): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    $_SESSION['up_update'] = $info;
    $_SESSION['up_checked_at'] = time();
}

// 有新版返回 ['version','notes','url']，否则 null（拉不到清单也返回 null，不打扰后台）
function up_check_update(): ?array
{
    $m = up_fetch_manifest();
    if ($m === null) return null;
    $latest = up_norm_version((string)$m['version']);
    if (!version_compare($latest, up_current_version(), '>')) return null;
    return [
        'version' => $latest,
        'notes'   => isset($m['notes']) && is_scalar($m['notes']) ? (string)$m['notes'] : '',
        'url'     => isset($m['url']) && is_scalar($m['url']) ? (string)$m['url'] : '',
    ];
}

/* ---------------- 远程升级 ---------------- */

function up_remote_upgrade(): array
{
    if (!class_exists('ZipArchive')) return [false, '升级失败：服务器 PHP 未开启 zip 扩展'];
    // 宝塔 PHP 默认 max_execution_time 常是 30 秒，多源下载慢时会被中途杀掉、
    // 表现为「检测到新版却升不上去」。升级请求放宽到 300 秒（nginx fastcgi 超时另算）。
    @set_time_limit(300);
    up_log('开始远程升级（当前 v' . up_current_version() . '）');

    $m = up_fetch_manifest();
    if ($m === null) {
        up_log('失败：更新清单拉取不到（所有源都连不上）');
        return [false, '远程升级失败：更新清单拉取不到（加速镜像 / CDN / GitHub 都连不上），请稍后再试，或改用上传升级包'];
    }
    $latest = up_norm_version((string)$m['version']);
    up_log('清单版本 v' . $latest);
    if (!version_compare($latest, up_current_version(), '>')) {
        up_log('已是最新版本，无需升级');
        return [true, '已是最新版本 v' . up_current_version() . '（远程清单版本 v' . $latest . '），无需升级'];
    }

    $manifestUrl = isset($m['url']) && is_scalar($m['url']) ? trim((string)$m['url']) : '';
    if ($manifestUrl !== '' && !preg_match('#^https?://#i', $manifestUrl)) {
        up_log('失败：清单里的下载地址不合法');
        return [false, '远程升级失败：清单里的下载地址不合法'];
    }

    // 多源下载顺序（国内优先）。环境变量覆盖模式下只用清单 url（本地测试）。
    if (up_env_manifest() !== null) {
        if ($manifestUrl === '') {
            up_log('失败：清单缺少 url');
            return [false, '远程升级失败：清单缺少下载地址 url'];
        }
        $sources = [$manifestUrl];
    } else {
        $sources = array_values(array_unique(array_filter([
            $manifestUrl,
            'https://img.sdjy.eu.org/Online-Update/iptv-system/iptv-manager-v' . $latest . '.zip',
            'https://gh-proxy.com/https://github.com/ldpc520/iptv-system/archive/refs/heads/main.zip',
            'https://ghproxy.net/https://github.com/ldpc520/iptv-system/archive/refs/heads/main.zip',
            'https://mirror.ghproxy.com/https://github.com/ldpc520/iptv-system/archive/refs/heads/main.zip',
            'https://ghfast.top/https://github.com/ldpc520/iptv-system/archive/refs/heads/main.zip',
            'https://github.com/ldpc520/iptv-system/archive/refs/heads/main.zip',
        ])));
    }

    // sha256 只对「清单 url」下载的包校验，其他源跳过：
    // 各下载源拿到的包字节并不相同：清单 url 可能是发布者打包的 zip，GitHub archive
    // 是平台现打包的（顶层目录名、时间戳、压缩方式都不同），经 gh-proxy / ghfast
    // 转发的也未必与清单 url 逐字节一致，一份 sha256 不可能同时匹配所有源。
    // 清单里的 sha256 是发布者对清单 url 那个包算的，只对它有意义；其他源改靠
    // up_from_zip 的包内版本校验兜底（version.txt 与 APP_VERSION 一致、且必须等于清单版本）。
    $wantSha = isset($m['sha256']) && is_scalar($m['sha256']) ? strtolower(trim((string)$m['sha256'])) : '';

    $zipData = null;
    $usedSource = '';
    $lastErr = '';
    foreach ($sources as $src) {
        // 每源重试一次：加速镜像偶发连接超时/502，重试常能过
        for ($try = 0; $try < 2 && $zipData === null; $try++) {
        up_log('尝试下载：' . $src . ($try ? '（重试）' : ''));
        $data = up_http_get($src, 120, 64 * 1024 * 1024);
        if ($data === null || strlen($data) <= 1000 || substr($data, 0, 2) !== 'PK') {
            $lastErr = $GLOBALS['__up_http_error'] ?? '无响应或不是 zip 包';
            up_log('该源无效（' . $lastErr . '），' . ($try === 0 ? '重试一次' : '换下一个源'));
            continue;
        }
        if ($wantSha !== '' && $src === $manifestUrl
            && !hash_equals($wantSha, hash('sha256', $data))) {
            up_log('清单 url 的包 sha256 校验不通过，换下一个源');
            continue;
        }
        $zipData = $data;
        $usedSource = $src;
        }
    }
    if ($zipData === null) {
        up_log('失败：所有下载源都拿不到有效的升级包，最后错误：' . $lastErr);
        return [false, '远程升级失败：新版压缩包下载失败（所有源都试过了，最后错误：' . $lastErr
            . '）。多半是服务器连不上加速镜像/GitHub，可稍后再试，或改用上传升级包手动覆盖（别覆盖 data/）'];
    }
    up_log('下载成功（' . $usedSource . '，' . strlen($zipData) . ' 字节）');

    $dir = up_data_dir();
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $tmpZip = $dir . '/remote-upgrade-' . $latest . '-' . bin2hex(random_bytes(4)) . '.zip';
    if (@file_put_contents($tmpZip, $zipData) === false) {
        up_log('失败：无法写入 data/ 目录');
        return [false, '远程升级失败：无法写入 data/ 目录，请检查目录权限（需可写）'];
    }
    [$ok, $msg] = up_from_zip($tmpZip, '远程下载 v' . $latest, $latest);
    @unlink($tmpZip);
    if ($ok) up_store_update(null);
    if ($ok && !empty($m['notes']) && is_scalar($m['notes'])) $msg .= ' 更新说明：' . $m['notes'];
    return [$ok, $msg];
}

/* ---------------- 上传 / 本地文件升级 ---------------- */

function up_upload(): array
{
    if (!class_exists('ZipArchive')) return [false, '升级失败：服务器 PHP 未开启 zip 扩展'];
    $err = $_FILES['upgrade_file']['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($err !== UPLOAD_ERR_OK || empty($_FILES['upgrade_file']['tmp_name'])
        || !is_uploaded_file($_FILES['upgrade_file']['tmp_name'])) {
        $tips = [
            UPLOAD_ERR_INI_SIZE   => '文件超过 PHP 的 upload_max_filesize 限制',
            UPLOAD_ERR_FORM_SIZE  => '文件超过表单大小限制',
            UPLOAD_ERR_PARTIAL    => '文件只上传了一部分，网络中断',
            UPLOAD_ERR_NO_FILE    => '没有选择文件',
            UPLOAD_ERR_NO_TMP_DIR => '服务器缺少临时目录',
            UPLOAD_ERR_CANT_WRITE => '服务器临时目录不可写',
        ];
        $why = $tips[$err] ?? '错误码 ' . $err;
        up_log('失败：上传出错（' . $why . '）');
        return [false, '升级失败：上传出错（' . $why . '）'];
    }
    $name = basename((string)($_FILES['upgrade_file']['name'] ?? 'upgrade.zip'));
    return up_from_zip($_FILES['upgrade_file']['tmp_name'], '浏览器上传 ' . $name);
}

// 只接受文件名（不接受路径），在站点根目录和 data/ 里找
function up_local(string $name): array
{
    if (!class_exists('ZipArchive')) return [false, '升级失败：服务器 PHP 未开启 zip 扩展'];
    $name = trim($name);
    if ($name === '' || $name !== basename($name)
        || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') {
        return [false, '升级失败：请填写 zip 文件名（只填文件名，如 iptv-system.zip，不要带路径）'];
    }
    foreach ([up_root(), up_data_dir()] as $dir) {
        if (is_file($dir . '/' . $name)) {
            return up_from_zip($dir . '/' . $name, '本地文件 ' . $name);
        }
    }
    up_log('失败：本地文件没找到 ' . $name);
    return [false, '升级失败：站点根目录和 data/ 里都没找到 ' . $name
        . '，请先用宝塔文件管理把 zip 传到站点根目录，再回来点升级'];
}

/* ---------------- 核心：从 zip 升级 ----------------
   校验全部通过前不改动任何现有文件；通过后先备份将被覆盖的文件，再逐个原子替换。 */
function up_from_zip(string $zipPath, string $label, ?string $expectedVersion = null): array
{
    $root = up_root();
    up_log('开始升级（来源：' . $label . '，当前 v' . up_current_version() . '）');

    if (!class_exists('ZipArchive')) {
        up_log('失败：PHP 未开启 zip 扩展');
        return [false, '升级失败：服务器 PHP 未开启 zip 扩展'];
    }
    if (!is_file($zipPath) || !is_readable($zipPath)) {
        up_log('失败：升级包文件不存在或不可读');
        return [false, '升级失败：升级包文件不存在或不可读'];
    }
    $head = @file_get_contents($zipPath, false, null, 0, 4);
    if ($head === false || substr($head, 0, 2) !== 'PK') {
        up_log('失败：不是 zip 包（文件头不是 PK）');
        return [false, '升级失败：这不是 zip 压缩包，请确认上传的是本程序的源码 zip'];
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        up_log('失败：压缩包无法打开');
        return [false, '升级失败：压缩包无法打开（可能已损坏），请重新下载/上传'];
    }

    // 条目安全检查：防路径穿越、防符号链接、防 zip 炸弹（条目数/解压总量上限）
    if ($zip->numFiles === 0 || $zip->numFiles > 5000) {
        $zip->close();
        up_log('失败：压缩包条目数异常（' . $zip->numFiles . '）');
        return [false, '升级失败：压缩包内容异常，已拒绝'];
    }
    $totalSize = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = str_replace('\\', '/', (string)$zip->getNameIndex($i));
        $segments = explode('/', $name);
        if ($name === '' || $name[0] === '/' || preg_match('#^[a-zA-Z]:#', $name)
            || in_array('..', $segments, true)) {
            $zip->close();
            up_log('失败：压缩包包含不安全路径 ' . $name);
            return [false, '升级失败：压缩包包含不安全路径，已拒绝'];
        }
        $opsys = 0;
        $attr = 0;
        $hasAttr = $zip->getExternalAttributesIndex($i, $opsys, $attr);
        if ($hasAttr && $opsys === 3 && (($attr >> 16) & 0170000) === 0120000) {
            $zip->close();
            up_log('失败：压缩包包含符号链接 ' . $name);
            return [false, '升级失败：压缩包包含符号链接，已拒绝'];
        }
        $stat = $zip->statIndex($i);
        if ($stat !== false) $totalSize += (int)$stat['size'];
        if ($totalSize > 200 * 1024 * 1024) {
            $zip->close();
            up_log('失败：压缩包解压后过大（超过 200MB）');
            return [false, '升级失败：压缩包解压后过大，已拒绝'];
        }
    }

    // 解压到 data/ 下的临时目录（随机后缀防同秒冲突）
    $dataDir = up_data_dir();
    if (!is_dir($dataDir)) @mkdir($dataDir, 0775, true);
    $tmpDir = $dataDir . '/upgrade_tmp_' . date('YmdHis') . '_' . bin2hex(random_bytes(4));
    if (!@mkdir($tmpDir, 0775, true)) {
        $zip->close();
        up_log('失败：无法在 data/ 下创建临时目录');
        return [false, '升级失败：无法在 data/ 下创建临时目录，请检查 data/ 目录权限（需可写）'];
    }
    if (!$zip->extractTo($tmpDir)) {
        $zip->close();
        up_rrmdir($tmpDir);
        up_log('失败：解压失败');
        return [false, '升级失败：解压失败，请检查 data/ 目录权限和磁盘空间'];
    }
    $zip->close();
    up_log('解压完成，开始校验包内容');

    // 定位源码根：根目录有 index.php + core/app.php，
    // 或单层子目录（如 GitHub archive 的 iptv-system-main/）内有
    $isSrcRoot = static function (string $dir): bool {
        return is_file($dir . '/index.php') && is_file($dir . '/core/app.php');
    };
    $src = null;
    if ($isSrcRoot($tmpDir)) {
        $src = $tmpDir;
    } else {
        $candidates = [];
        foreach (scandir($tmpDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            if (is_dir($tmpDir . '/' . $entry) && $isSrcRoot($tmpDir . '/' . $entry)) {
                $candidates[] = $tmpDir . '/' . $entry;
            }
        }
        if (count($candidates) === 1) $src = $candidates[0];
    }
    if ($src === null) {
        up_rrmdir($tmpDir);
        up_log('失败：包里没找到 index.php + core/app.php');
        return [false, '升级失败：压缩包里没找到本程序的源码（缺 index.php 或 core/app.php），请确认是本程序的源码包'];
    }

    // 版本校验：version.txt 与 core/app.php 里 APP_VERSION 必须一致；
    // 远程升级时还必须等于清单版本（多源下载不查 sha256 时靠这个兜底）
    $pkgVersion = is_file($src . '/version.txt')
        ? up_norm_version((string)file_get_contents($src . '/version.txt')) : '';
    $appCode = (string)@file_get_contents($src . '/core/app.php');
    $appVersion = '';
    if (preg_match('/define\(\s*[\'"]APP_VERSION[\'"]\s*,\s*[\'"]([^\'"]+)[\'"]\s*\)/', $appCode, $mm)) {
        $appVersion = up_norm_version($mm[1]);
    }
    if ($pkgVersion === '' || $appVersion === '' || $pkgVersion !== $appVersion) {
        up_rrmdir($tmpDir);
        up_log("失败：包内版本不一致（version.txt={$pkgVersion}，APP_VERSION={$appVersion}）");
        return [false, '升级失败：升级包内版本不一致（version.txt 是 '
            . ($pkgVersion !== '' ? 'v' . $pkgVersion : '缺失') . '，core/app.php 里 APP_VERSION 是 '
            . ($appVersion !== '' ? 'v' . $appVersion : '缺失') . '），已拒绝，现有文件未改动'];
    }
    if ($expectedVersion !== null && up_norm_version($expectedVersion) !== $pkgVersion) {
        up_rrmdir($tmpDir);
        up_log('失败：包内版本 v' . $pkgVersion . ' 与清单版本 v' . up_norm_version($expectedVersion) . ' 不一致');
        return [false, '升级失败：下载到的包是 v' . $pkgVersion . '，与清单版本 v'
            . up_norm_version($expectedVersion) . ' 不一致，已拒绝，现有文件未改动'];
    }
    up_log('包内版本校验通过：v' . $pkgVersion);

    // 所有 .php 文件必须以 <?php 开头（防下载到 HTML 错误页冒充源码）
    $files = up_collect_files($src, $src);
    foreach ($files as $rel) {
        if (strtolower(pathinfo($rel, PATHINFO_EXTENSION)) !== 'php') continue;
        $code = (string)@file_get_contents($src . '/' . $rel, false, null, 0, 8);
        if (substr($code, 0, 3) === "\xEF\xBB\xBF") $code = substr($code, 3); // 容忍 BOM
        if (substr($code, 0, 5) !== '<?php') {
            up_rrmdir($tmpDir);
            up_log('失败：包内 ' . $rel . ' 不是 PHP 源码（不以 <?php 开头）');
            return [false, '升级失败：升级包内 ' . $rel . ' 不是有效的 PHP 源码，已拒绝，现有文件未改动'];
        }
    }

    // 覆盖清单：跳过 data/、config.php、preview/、.git/；index.php 最后覆盖
    $ordered = [];
    foreach ($files as $rel) {
        if (!up_is_skip($rel) && $rel !== 'index.php') $ordered[] = $rel;
    }
    if (in_array('index.php', $files, true)) $ordered[] = 'index.php';
    if ($ordered === []) {
        up_rrmdir($tmpDir);
        up_log('失败：包里没有可覆盖的文件');
        return [false, '升级失败：升级包里没有可更新的文件，已拒绝'];
    }

    // 升级前备份将被覆盖的现有程序文件；备份失败则中止，不冒险
    $backupDir = $dataDir . '/backups';
    if (!is_dir($backupDir)) @mkdir($backupDir, 0775, true);
    $backupName = 'before-upgrade-' . date('Ymd-His') . '.zip';
    if (is_file($backupDir . '/' . $backupName)) {
        $backupName = 'before-upgrade-' . date('Ymd-His') . '-' . bin2hex(random_bytes(2)) . '.zip';
    }
    $backupFile = $backupDir . '/' . $backupName;
    $bz = new ZipArchive();
    if ($bz->open($backupFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        up_rrmdir($tmpDir);
        up_log('失败：无法创建备份文件 data/backups/' . $backupName);
        return [false, '升级失败：无法在 data/backups/ 创建备份文件，请检查 data/ 目录权限（需可写）。现有文件未改动'];
    }
    $bz->addFromString('backup-info.txt',
        'IPTV 管理系统 升级前备份' . PHP_EOL
        . '时间：' . date('Y-m-d H:i:s') . PHP_EOL
        . '从 v' . up_current_version() . ' 升级到 v' . $pkgVersion . '（来源：' . $label . '）' . PHP_EOL
        . '本包只含将被覆盖的旧程序文件，数据库与配置不在升级范围内。' . PHP_EOL);
    $backedUp = 0;
    foreach ($ordered as $rel) {
        $old = $root . '/' . $rel;
        if (is_file($old) && $bz->addFile($old, $rel)) $backedUp++;
    }
    if (!$bz->close()) {
        up_rrmdir($tmpDir);
        @unlink($backupFile);
        up_log('失败：备份文件写入失败');
        return [false, '升级失败：备份文件写入失败（磁盘空间或权限问题），已中止，现有文件未改动'];
    }
    up_log('旧文件已备份到 data/backups/' . $backupName . '（' . $backedUp . ' 个文件）');

    // 逐文件写临时文件再 rename 原子替换，避免中途断开留下半截文件
    $updated = 0;
    $failed = [];
    foreach ($ordered as $rel) {
        $dest = $root . '/' . $rel;
        $dir = dirname($dest);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $tmpFile = $dest . '.upgrade-tmp-' . bin2hex(random_bytes(3));
        if (@copy($src . '/' . $rel, $tmpFile)) {
            $perms = is_file($dest) ? (fileperms($dest) & 0777) : 0644;
            @chmod($tmpFile, $perms ?: 0644);
            if (@rename($tmpFile, $dest)) {
                $updated++;
                continue;
            }
        }
        @unlink($tmpFile);
        $failed[] = $rel;
    }
    up_rrmdir($tmpDir);
    if (function_exists('opcache_reset')) @opcache_reset();

    if ($failed !== []) {
        up_log('升级部分失败：更新 ' . $updated . ' 个，失败 ' . implode('、', $failed));
        return [false, '升级未完全成功：已更新 ' . $updated . ' 个文件到 v' . $pkgVersion
            . '，但以下文件覆盖失败（多半是权限问题）：' . implode('、', $failed)
            . '。旧文件备份在 data/backups/' . $backupName . '，修好权限后可重新升级'];
    }
    up_log('升级完成：更新 ' . $updated . ' 个文件，版本 v' . $pkgVersion);
    return [true, '升级成功：已更新 ' . $updated . ' 个文件，当前版本 v' . $pkgVersion
        . '。旧文件备份在 data/backups/' . $backupName . '，请刷新页面查看'];
}

/* ---------------- 内部工具 ---------------- */

// 覆盖时跳过：数据、配置、预览图、版本库（升级包里带了也不动现有的）
function up_is_skip(string $rel): bool
{
    $rel = str_replace('\\', '/', $rel);
    return $rel === 'config.php' || $rel === '.git'
        || strpos($rel, 'data/') === 0
        || strpos($rel, 'preview/') === 0
        || strpos($rel, 'proxy-scripts/') === 0
        || strpos($rel, '.git/') === 0
        || substr($rel, -12) === '.upgrade-tmp';
}

function up_collect_files(string $dir, string $base): array
{
    $out = [];
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $dir . '/' . $entry;
        if (is_link($path)) continue;
        if (is_dir($path)) {
            $out = array_merge($out, up_collect_files($path, $base));
        } else {
            $out[] = ltrim(str_replace($base, '', $path), '/');
        }
    }
    return $out;
}

function up_rrmdir(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) return;
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $path = $dir . '/' . $entry;
        (is_dir($path) && !is_link($path)) ? up_rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

// HTTP GET：curl 优先、stream 兜底；校验 TLS 证书；响应大小封顶；失败返回 null
function up_http_get(string $url, int $timeout, int $maxBytes): ?string
{
    $ua = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(15, $timeout), // 国内云服务器连镜像建连慢，5 秒太紧
            CURLOPT_USERAGENT      => $ua,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
            CURLOPT_WRITEFUNCTION  => static function ($ch, string $chunk) use (&$body, $maxBytes): int {
                $body .= $chunk;
                return strlen($body) > $maxBytes ? 0 : strlen($chunk); // 超限中止
            },
        ]);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch); $err = curl_error($ch);
        curl_close($ch);
        if ($ok === false || $code >= 400 || $body === '') {
            $GLOBALS['__up_http_error'] = $errno ? "curl $errno $err" : "HTTP $code";
            return null;
        }
        return $body;
    }
    $ctx = stream_context_create([
        'http' => ['timeout' => $timeout, 'user_agent' => $ua, 'follow_location' => 1, 'max_redirects' => 5],
        'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);
    $body = @file_get_contents($url, false, $ctx, 0, $maxBytes + 1);
    if ($body === false || $body === '' || strlen($body) > $maxBytes) return null;
    return $body;
}
