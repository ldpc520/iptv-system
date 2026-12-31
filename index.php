<?php
require __DIR__ . '/core/app.php';
require __DIR__ . '/core/backup.php';
require __DIR__ . '/core/upgrade.php';
require __DIR__ . '/core/proxy.php';
session_boot();
security_headers();
$siteName = setting('site_name', APP_NAME);
$r = $_GET['r'] ?? '';
$page = $_GET['page'] ?? 'dashboard';
$hasAdmin = (bool)q1("SELECT id FROM admins LIMIT 1");

// ---------- 计划任务触发备份（宝塔计划任务 curl 用，令牌在后台「数据备份」页） ----------
if ($r === 'backup_cron') {
    header('Content-Type: text/plain; charset=utf-8');
    $bk = bk_settings();
    $token = (string)($_GET['token'] ?? '');
    if (($bk['bk_token'] ?? '') === '' || !hash_equals($bk['bk_token'], $token)) {
        http_response_code(403); exit("令牌不对，拒绝执行\n");
    }
    // 计划任务顺带清理过期超宽限期的会员（备份没启用也照样清）
    $deleted = cleanup_expired_members(true);
    $cleanMsg = $deleted ? "已自动删除 $deleted 个过期超保留期的会员\n" : '';
    if (($bk['bk_enabled'] ?? '0') !== '1') exit($cleanMsg . "定时备份未启用\n");
    if (!bk_due($bk) && empty($_GET['force'])) exit($cleanMsg . "未到备份时间，下次 " . date('Y-m-d H:i:s', bk_next_time($bk) ?? time()) . "\n");
    [$ok, $msg] = bk_run('cron', $bk);
    echo $cleanMsg . ($ok ? '备份成功：' : '备份失败：') . $msg . "\n";
    exit;
}
// 伪定时：有人访问时到期自动备份（响应后执行，不拖慢访问）
bk_maybe_run();
// 伪定时：清理过期超过保留天数的会员（每小时最多跑一次）
cleanup_expired_members();

// ---------- 动作处理（POST） ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $a = $_POST['a'] ?? '';
    // 首次创建管理员
    if ($a === 'setup' && !$hasAdmin) {
        $u = trim($_POST['username'] ?? ''); $p = $_POST['password'] ?? '';
        if (mb_strlen($u) < 2 || strlen($p) < 6) { flash('用户名至少 2 位，密码至少 6 位', 'err'); redirect('index.php'); }
        ex("INSERT INTO admins(username,pass_hash,created_at) VALUES(?,?,?)", [$u, password_hash($p, PASSWORD_DEFAULT), now()]);
        $_SESSION['admin_id'] = (int)db()->lastInsertId(); session_regenerate_id(true);
        flash('管理员创建成功'); redirect('index.php?r=admin');
    }
    if ($a === 'admin_login') {
        $u = trim($_POST['username'] ?? ''); $p = $_POST['password'] ?? '';
        if (login_locked($u)) { flash('失败次数过多，已锁定 10 分钟', 'err'); redirect('index.php?r=login&tab=admin'); }
        $row = q1("SELECT * FROM admins WHERE username=?", [$u]);
        if ($row && password_verify($p, $row['pass_hash'])) { login_ok($u); $_SESSION['admin_id'] = (int)$row['id']; session_regenerate_id(true); redirect('index.php?r=admin'); }
        login_fail($u); flash('用户名或密码不对', 'err'); redirect('index.php?r=login&tab=admin');
    }
    if ($a === 'member_login') {
        $u = trim($_POST['username'] ?? ''); $p = $_POST['password'] ?? '';
        if (login_locked($u)) { flash('失败次数过多，已锁定 10 分钟', 'err'); redirect('index.php?r=login'); }
        $row = q1("SELECT * FROM members WHERE username=?", [$u]);
        if ($row && password_verify($p, $row['pass_hash'])) { login_ok($u); $_SESSION['member_id'] = (int)$row['id']; session_regenerate_id(true); redirect('index.php?r=member'); }
        login_fail($u); flash('用户名或密码不对', 'err'); redirect('index.php?r=login');
    }
    if ($a === 'member_register') {
        // 注册必须使用卡密：卡有效才建号并按卡天数开通，卡同时核销；失败不建号、不耗卡
        if (rate_limited('register:' . client_ip(), 20, 86400, false)
            || rate_limited('regcard:' . client_ip(), 10, 3600, false)) {
            flash('注册尝试太频繁，稍后再试', 'err'); redirect('index.php?r=register');
        }
        $u = trim($_POST['username'] ?? ''); $p = $_POST['password'] ?? '';
        $code = strtoupper(trim($_POST['code'] ?? ''));
        $fail = function (string $msg) {
            rate_limited('register:' . client_ip(), 20, 86400);
            rate_limited('regcard:' . client_ip(), 10, 3600);
            flash($msg, 'err'); redirect('index.php?r=register');
        };
        if (!preg_match('/^[A-Za-z0-9_\x{4e00}-\x{9fa5}]{2,20}$/u', $u) || strlen($p) < 6) $fail('用户名 2-20 位（字母/数字/中文/下划线），密码至少 6 位');
        if ($code === '') $fail('注册需要卡密，请先购买卡密再注册');
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if (q1("SELECT id FROM members WHERE username=?", [$u])) { $pdo->exec('ROLLBACK'); $fail('这个用户名已被注册'); }
            $card = q1("SELECT * FROM cards WHERE code=?", [$code]);
            if (!$card || (int)$card['status'] !== 0) {
                $pdo->exec('ROLLBACK');
                $fail(!$card ? '卡密不存在，检查一下有没有输错' : ((int)$card['status'] === 1 ? '这张卡密已经用过了' : '这张卡密已作废'));
            }
            $expire = date('Y-m-d H:i:s', time() + (int)$card['days'] * 86400);
            ex("INSERT INTO members(username,pass_hash,token,expire_at,token_rotated_at,created_at,operator,province) VALUES(?,?,?,?,?,?,?,?)",
               [$u, password_hash($p, PASSWORD_DEFAULT), new_token(), $expire, now(), now(),
                clean_operator($_POST['operator'] ?? '全网通'), clean_province($_POST['province'] ?? '全国')]);
            $mid = (int)$pdo->lastInsertId();
            $st = $pdo->prepare("UPDATE cards SET status=1, used_by=?, used_name=?, used_at=? WHERE id=? AND status=0");
            $st->execute([$mid, $u, now(), $card['id']]);
            if ($st->rowCount() !== 1) { $pdo->exec('ROLLBACK'); $fail('这张卡密已经用过了'); }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            $fail('注册失败，请重试');
        }
        $_SESSION['member_id'] = $mid; session_regenerate_id(true);
        flash('注册成功，已开通 ' . (int)$card['days'] . ' 天，到期时间 ' . $expire);
        redirect('index.php?r=member');
    }
    if ($a === 'logout') { unset($_SESSION['admin_id'], $_SESSION['member_id']); redirect('index.php?r=login'); }

    // 会员动作：查看订阅地址、重置订阅地址、卡密兑换续费。其余不开放（无改密码）
    $me = member();
    if ($me && $a === 'member_password') {
        flash('该功能未开放。忘了密码请联系管理员处理', 'err');
        redirect('index.php?r=member');
    }
    if ($me && $a === 'redeem') {
        // 卡密兑换续费：未过期从当前到期顺延；已过期（宽限期内）从兑换当天起算，订阅恢复
        if (rate_limited('redeem:' . client_ip(), 10, 3600, false)) {
            flash('兑换尝试太频繁，1 小时后再试', 'err'); redirect('index.php?r=member');
        }
        $code = strtoupper(trim($_POST['code'] ?? ''));
        $fail = function (string $msg) {
            rate_limited('redeem:' . client_ip(), 10, 3600);
            flash($msg, 'err'); redirect('index.php?r=member');
        };
        if ($code === '') $fail('请填写卡密');
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $fresh = q1("SELECT * FROM members WHERE id=?", [$me['id']]);
            if (!$fresh) { $pdo->exec('ROLLBACK'); redirect('index.php?r=login'); }
            $card = q1("SELECT * FROM cards WHERE code=?", [$code]);
            if (!$card || (int)$card['status'] !== 0) {
                $pdo->exec('ROLLBACK');
                $fail(!$card ? '卡密不存在，检查一下有没有输错' : ((int)$card['status'] === 1 ? '这张卡密已经用过了' : '这张卡密已作废'));
            }
            $base = ($fresh['expire_at'] && strtotime($fresh['expire_at']) > time()) ? strtotime($fresh['expire_at']) : time();
            $expire = date('Y-m-d H:i:s', $base + (int)$card['days'] * 86400);
            $st = $pdo->prepare("UPDATE cards SET status=1, used_by=?, used_name=?, used_at=? WHERE id=? AND status=0");
            $st->execute([$me['id'], $fresh['username'], now(), $card['id']]);
            if ($st->rowCount() !== 1) { $pdo->exec('ROLLBACK'); $fail('这张卡密已经用过了'); }
            ex("UPDATE members SET expire_at=? WHERE id=?", [$expire, $me['id']]);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
            $fail('兑换失败，请重试');
        }
        flash('兑换成功，续费 ' . (int)$card['days'] . ' 天，到期时间 ' . $expire . '，订阅已恢复');
        redirect('index.php?r=member');
    }
    if ($me && $a === 'reset_my_token') {
        if (member_expired($me)) {
            flash('会员已过期，订阅地址已失效，不能重置。请先在下方兑换卡密续费，恢复后再重置', 'err');
            redirect('index.php?r=member');
        }
        ex("UPDATE members SET token=?, token_rotated_at=? WHERE id=?", [new_token(), now(), $me['id']]);
        flash('订阅地址已重置，旧地址立即失效，请重新复制新地址到播放器');
        redirect('index.php?r=member');
    }

    if ($me && $a === 'member_network') {
        ex("UPDATE members SET operator=?,province=? WHERE id=?",
           [clean_operator($_POST['operator'] ?? '全网通'), clean_province($_POST['province'] ?? '全国'), $me['id']]);
        flash('宽带运营商/省份已保存，重新拉取订阅后按新线路播放');
        redirect('index.php?r=member');
    }

    // 频道测试（管理员，AJAX 返回 JSON）：从服务器测直连源 + 代理链路（抓取+播放列表重写）
    if ($a === 'ch_test' && admin()) {
        header('Content-Type: application/json; charset=utf-8');
        $ch = q1("SELECT * FROM channels WHERE id=?", [(int)($_POST['id'] ?? 0)]);
        if (!$ch) { echo json_encode(['ok' => false, 'msg' => '频道不存在']); exit; }
        // 可测单条线路：传 line_id 测那条，不传测主线路
        $line = null;
        if ((int)($_POST['line_id'] ?? 0) > 0) {
            $line = q1("SELECT * FROM channel_lines WHERE id=? AND channel_id=?", [(int)$_POST['line_id'], $ch['id']]);
            if (!$line) { echo json_encode(['ok' => false, 'msg' => '线路不存在']); exit; }
        } else {
            $line = q1("SELECT * FROM channel_lines WHERE channel_id=? ORDER BY enabled DESC,sort ASC,id ASC LIMIT 1", [$ch['id']]);
        }
        if ($line) { $ch['url'] = $line['url']; $ch['ua'] = $line['ua']; $ch['referer'] = $line['referer']; $ch['protect_mode'] = $line['protect_mode']; }
        // 脚本签名线路带时效签名测（不带签名脚本端守卫会 403，测出来是假失败）
        $scriptSign = !empty($line['script_sign']);
        $folderScript = is_proxy_script_url($ch['url']);
        if ($scriptSign && preg_match('#^https?://#i', $ch['url'])) $ch['url'] = script_signed_url($ch['url']);
        $ua = trim($ch['ua']) !== '' ? trim($ch['ua']) : trim(setting('global_ua'));
        if ($ua === '') $ua = 'Mozilla/5.0';
        if ($folderScript) {
            // 文件夹脚本本地执行测：捕获 302/输出即通过，不走网络探测
            $t0 = microtime(true);
            $res = run_proxy_script($ch['url']);
            $direct = ['ok' => $res['ok'], 'status' => $res['location'] !== '' ? 302 : $res['code'],
                'content_type' => $res['content_type'], 'final_host' => parse_url($res['location'], PHP_URL_HOST) ?: '',
                'ms' => (int)round((microtime(true) - $t0) * 1000), 'errno' => 0,
                'error_cat' => $res['ok'] ? '' : 'script', 'error_msg' => $res['error'],
                'is_playlist' => false, 'segments' => 0, 'redirects' => $res['location'] !== '' ? 1 : 0,
                'tls_fallback' => false, 'retried' => false, 'bytes' => strlen($res['body']),
                'body' => '', 'final_url' => ''];
        } else {
            $direct = proxy_probe($ch['url'], $ua, trim($ch['referer'] ?? ''));
        }
        // 脚本签名线路返回 302 到 CDN 就是成功（守卫通过、已生成地址），
        // 后面 CDN 连不连得上是播放器的事，不算脚本失败
        if ($scriptSign && $direct['status'] >= 200 && $direct['status'] < 400) $direct['ok'] = true;
        // 代理链路：同一抓取 + 若是播放列表则实际重写一遍数分片，验证签名地址生成
        $proxy = $direct;
        if ($direct['ok'] && $direct['is_playlist']) {
            // 实际重写一遍：分片/key/子列表应全部变成本站签名地址
            $rewritten = rewrite_playlist($direct['body'], $direct['final_url'] ?: $ch['url'],
                fn(string $u): string => 'play.php?seg=' . urlencode(seg_sign($u, 0)));
            $proxy['rewrite_ok'] = substr_count($rewritten, 'play.php?seg=') >= $direct['segments'] && $direct['segments'] > 0;
            $proxy['rewritten'] = substr_count($rewritten, 'play.php?seg=');
        }
        unset($direct['body'], $direct['final_url'], $proxy['body'], $proxy['final_url']);
        $mode = $ch['protect_mode'] ?? 'follow';
        $advice = '';
        if ($folderScript) {
            $advice = $direct['ok']
                ? '这是文件夹脚本（data/proxy-scripts/），已在服务端执行测试并生成播放地址。订阅里是签名 play 地址，无签名/过期不会执行脚本；脚本本身不用改。'
                : '这是文件夹脚本，执行失败：确认脚本已在后台「设置 → 文件夹脚本」上传、文件名与线路地址一致，且脚本在服务器上能正常运行。';
        } elseif ($scriptSign) {
            $advice = $direct['ok']
                ? '这是脚本签名线路，已带时效签名测试，脚本端守卫校验通过。订阅里是签名 play 地址，播放时自动附加 exp+sign 跳脚本，后台只存基础地址不用改。'
                : '这是脚本签名线路，已带时效签名测试仍失败：检查脚本同目录 timed-proxy-guard.php 是否放好、timed-proxy-key.php 里的密钥是否与后台系统签名密钥一致（轮换密钥后要同步更新）。';
        } elseif (channel_is_stream_url($ch['url'])) {
            $advice = '这是 TS 组播/flv 直播流（udpxy /udp/ 形式），没有 m3u8 播放列表：轻量模式订阅里是签名地址，播放时服务器校验后 302 跳真实源、不转发不吃带宽；全代理会转发整条流，双倍吃带宽，只有明确需要藏源时才选。';
        }
        if ($advice === '' && !$direct['ok'] && in_array($direct['error_cat'], ['timeout', 'connect'], true)) {
            $advice = '可能是运营商单播/内网源，云服务器连不上，建议该频道设「强制直连」（编辑频道 → 源地址保护），播放器在网内直接播。';
        } elseif ($advice === '' && !$direct['ok'] && $direct['error_cat'] === 'http') {
            $advice = '检查频道 UA/Referer 是否填对，或源站是否封了服务器 IP；直连模式下会员播放器在自己网络里可能不受影响。';
        } elseif ($advice === '' && $direct['ok'] && $mode === 'direct') {
            $advice = '服务器能连上这个源，也可以改「强制代理」防盗（吃带宽）。';
        } elseif ($advice === '' && $direct['ok']) {
            $advice = '服务器能连上，代理播放应该没问题。';
        }
        proxy_log('ch_test', (int)$ch['id'], 0, $ch['url'], $direct['errno'], $direct['status'], $direct['ms'], $direct['error_cat']);
        echo json_encode(['ok' => true, 'name' => $ch['name'] . ($line ? '（' . line_tag($line) . '线路）' : ''), 'mode' => $mode,
            'use_proxy' => $folderScript || $scriptSign || channel_use_proxy($ch), 'direct' => $direct, 'proxy' => $proxy, 'advice' => $advice]);
        exit;
    }

    // 管理员动作
    $adm = admin();
    if ($adm) {
        $back = 'index.php?r=admin&page=' . $page;
        switch ($a) {
            case 'cat_save':
                $id = (int)($_POST['id'] ?? 0); $name = clean_field($_POST['name'] ?? '', 60);
                $sort = (int)($_POST['sort'] ?? 0); $en = isset($_POST['enabled']) ? 1 : 0;
                if ($name === '') { flash('分类名不能为空', 'err'); $back = 'index.php?r=admin&page=categories#add'; break; }
                $pm = in_array($_POST['protect_mode'] ?? 'follow', ['follow', 'proxy', 'redirect', 'direct'], true) ? ($_POST['protect_mode'] ?? 'follow') : 'follow';
                if ($id) ex("UPDATE categories SET name=?,sort=?,enabled=?,protect_mode=? WHERE id=?", [$name, $sort, $en, $pm, $id]);
                else { ex("INSERT INTO categories(name,sort,enabled,protect_mode) VALUES(?,?,?,?)", [$name, $sort, $en, $pm]); $id = (int)db()->lastInsertId(); }
                flash('分类已保存'); $back = 'index.php?r=admin&page=categories&hl=' . $id . '#list'; break;
            case 'cat_batch_mode':
                $ids = array_filter(array_map('intval', $_POST['ids'] ?? []));
                $pm = in_array($_POST['protect_mode'] ?? 'follow', ['follow', 'proxy', 'redirect', 'direct'], true) ? ($_POST['protect_mode'] ?? 'follow') : 'follow';
                if (!$ids) { flash('先勾选要批量设置的分类', 'err'); break; }
                ex("UPDATE categories SET protect_mode=? WHERE id IN (" . implode(',', $ids) . ")", [$pm]);
                flash('已把 ' . count($ids) . ' 个分类设为「' . protect_mode_label($pm) . '」，类内跟随的频道立即生效');
                $back = 'index.php?r=admin&page=categories#list'; break;
            case 'cat_toggle':
                $id = (int)$_POST['id']; $c = q1("SELECT enabled FROM categories WHERE id=?", [$id]);
                if ($c) ex("UPDATE categories SET enabled=? WHERE id=?", [(int)$c['enabled'] ? 0 : 1, $id]);
                flash('已切换状态'); break;
            case 'cat_move':
                $id = (int)$_POST['id']; $dir = ($_POST['dir'] ?? '') === 'up' ? -1 : 1;
                $all = q("SELECT id,sort FROM categories ORDER BY sort ASC,id ASC");
                foreach ($all as $i => $row) {
                    if ((int)$row['id'] === $id) {
                        $j = $i + $dir;
                        if (isset($all[$j])) { ex("UPDATE categories SET sort=? WHERE id=?", [$all[$j]['sort'], $id]); ex("UPDATE categories SET sort=? WHERE id=?", [$row['sort'], $all[$j]['id']]); }
                        break;
                    }
                }
                flash('顺序已调整'); break;
            case 'cat_delete':
                $id = (int)$_POST['id']; $mode = $_POST['mode'] ?? 'move';
                $n = (int)(q1("SELECT COUNT(*) c FROM channels WHERE cat_id=?", [$id])['c'] ?? 0);
                if ($mode === 'delete') {
                    ex("DELETE FROM channel_lines WHERE channel_id IN (SELECT id FROM channels WHERE cat_id=?)", [$id]);
                    ex("DELETE FROM channels WHERE cat_id=?", [$id]);
                }
                else ex("UPDATE channels SET cat_id=0 WHERE cat_id=?", [$id]);
                ex("DELETE FROM categories WHERE id=?", [$id]);
                flash($mode === 'delete' ? "分类已删除，连带删除 $n 个频道" : "分类已删除，$n 个频道移到未分类");
                break;
            case 'ch_save':
                $id = (int)($_POST['id'] ?? 0);
                $name = clean_field($_POST['name'] ?? '', 100);
                if ($name === '') { flash('频道名必填', 'err'); $back = 'index.php?r=admin&page=channels#add'; break; }
                // 线路数组（编辑表单每行一条）；旧表单只传 url 时兼容成一条全网通线路
                $lineUrls = $_POST['line_url'] ?? null;
                $linesIn = [];
                if (is_array($lineUrls)) {
                    foreach ($lineUrls as $i => $u) {
                        $u = normalize_line_url(clean_field((string)$u, 2000));
                        if ($u === '') continue;
                        if (!valid_stream_url($u)) { flash('第 ' . ($i + 1) . ' 条线路地址格式不对，要以 http://、https://、rtmp:// 等开头', 'err'); $back = 'index.php?r=admin&page=channels#add'; break 2; }
                        $linesIn[] = [
                            'id' => (int)(($_POST['line_id'] ?? [])[$i] ?? 0),
                            'url' => $u,
                            'operator' => clean_operator(($_POST['line_operator'] ?? [])[$i] ?? '全网通'),
                            'province' => clean_province(($_POST['line_province'] ?? [])[$i] ?? '全国'),
                            'protect_mode' => in_array(($_POST['line_mode'] ?? [])[$i] ?? 'follow', ['follow', 'proxy', 'redirect', 'direct'], true) ? $_POST['line_mode'][$i] : 'follow',
                            'ua' => clean_field(($_POST['line_ua'] ?? [])[$i] ?? '', 300),
                            'referer' => clean_field(($_POST['line_referer'] ?? [])[$i] ?? '', 1000),
                            'sort' => (int)(($_POST['line_sort'] ?? [])[$i] ?? ($i * 10)),
                            'enabled' => isset(($_POST['line_enabled'] ?? [])[$i]) ? 1 : 0,
                            'script_sign' => (isset(($_POST['line_script_sign'] ?? [])[$i]) || is_proxy_script_url($u)) ? 1 : 0,
                        ];
                    }
                }
                if (!$linesIn) {
                    $url = normalize_line_url(clean_field($_POST['url'] ?? '', 2000));
                    if ($url === '' || !valid_stream_url($url)) { flash('至少填一条线路播放地址（http://、https://、rtmp:// 等开头）', 'err'); $back = 'index.php?r=admin&page=channels#add'; break; }
                    $linesIn[] = ['id' => 0, 'url' => $url, 'operator' => '全网通', 'province' => '全国',
                        'protect_mode' => in_array($_POST['protect_mode'] ?? 'follow', ['follow', 'proxy', 'redirect', 'direct'], true) ? ($_POST['protect_mode'] ?? 'follow') : 'follow',
                        'ua' => clean_field($_POST['ua'] ?? '', 300), 'referer' => clean_field($_POST['referer'] ?? '', 1000),
                        'sort' => 0, 'enabled' => 1, 'script_sign' => 0];
                }
                $catId = (int)($_POST['cat_id'] ?? 0);
                $logo = clean_field($_POST['logo'] ?? '', 1000);
                $sort = (int)($_POST['sort'] ?? 0);
                $en = isset($_POST['enabled']) ? 1 : 0;
                db()->beginTransaction();
                try {
                    if ($id) ex("UPDATE channels SET cat_id=?,name=?,logo=?,sort=?,enabled=? WHERE id=?", [$catId, $name, $logo, $sort, $en, $id]);
                    else { ex("INSERT INTO channels(cat_id,name,url,logo,sort,enabled) VALUES(?,?,?,?,?,?)", [$catId, $name, $linesIn[0]['url'], $logo, $sort, $en]); $id = (int)db()->lastInsertId(); }
                    $keepIds = [];
                    foreach ($linesIn as $ln) {
                        if ($ln['id'] > 0 && q1("SELECT id FROM channel_lines WHERE id=? AND channel_id=?", [$ln['id'], $id])) {
                            ex("UPDATE channel_lines SET url=?,operator=?,province=?,protect_mode=?,ua=?,referer=?,sort=?,enabled=?,script_sign=? WHERE id=?",
                               [$ln['url'], $ln['operator'], $ln['province'], $ln['protect_mode'], $ln['ua'], $ln['referer'], $ln['sort'], $ln['enabled'], $ln['script_sign'] ?? 0, $ln['id']]);
                            $keepIds[] = $ln['id'];
                        } else {
                            ex("INSERT INTO channel_lines(channel_id,url,operator,province,protect_mode,ua,referer,sort,enabled,script_sign) VALUES(?,?,?,?,?,?,?,?,?,?)",
                               [$id, $ln['url'], $ln['operator'], $ln['province'], $ln['protect_mode'], $ln['ua'], $ln['referer'], $ln['sort'], $ln['enabled'], $ln['script_sign'] ?? 0]);
                            $keepIds[] = (int)db()->lastInsertId();
                        }
                    }
                    ex("DELETE FROM channel_lines WHERE channel_id=? AND id NOT IN (" . implode(',', $keepIds) . ")", [$id]);
                    db()->commit();
                } catch (Throwable $e) {
                    try { db()->rollBack(); } catch (Throwable $ignored) {}
                    flash('保存失败，请重试', 'err'); break;
                }
                sync_channel_primary($id);
                flash('频道已保存（' . count($linesIn) . ' 条线路）');
                $back = 'index.php?r=admin&page=channels&q=' . urlencode($_POST['ret_q'] ?? '') . '&cat=' . urlencode($_POST['ret_cat'] ?? '')
                    . '&p=' . max(1, (int)($_POST['ret_p'] ?? 1)) . '&hl=' . $id . '#list'; break;
            case 'ch_toggle':
                $id = (int)$_POST['id']; $c = q1("SELECT enabled FROM channels WHERE id=?", [$id]);
                if ($c) ex("UPDATE channels SET enabled=? WHERE id=?", [(int)$c['enabled'] ? 0 : 1, $id]);
                flash('已切换状态'); break;
            case 'ch_delete':
                ex("DELETE FROM channel_lines WHERE channel_id=?", [(int)$_POST['id']]);
                ex("DELETE FROM channels WHERE id=?", [(int)$_POST['id']]); flash('频道已删除'); break;
            case 'ch_batch_delete':
                $ids = array_filter(array_map('intval', $_POST['ids'] ?? []));
                if ($ids) {
                    ex("DELETE FROM channel_lines WHERE channel_id IN (" . implode(',', $ids) . ")");
                    ex("DELETE FROM channels WHERE id IN (" . implode(',', $ids) . ")");
                }
                flash('已批量删除 ' . count($ids) . ' 个频道'); break;
            case 'import':
                [$items, $skipped] = parse_playlist($_POST['text'] ?? '');
                $dedupe = isset($_POST['dedupe']);
                // 整批打标：导入一整份广东联通单播表时选联通+广东，线路自动带标签
                $impOp = clean_operator($_POST['operator'] ?? '全网通');
                $impPr = clean_province($_POST['province'] ?? '全国');
                $impMode = in_array($_POST['protect_mode'] ?? 'follow', ['follow', 'proxy', 'redirect', 'direct'], true) ? ($_POST['protect_mode'] ?? 'follow') : 'follow';
                $impScriptSign = isset($_POST['script_sign']) ? 1 : 0; // 整批脚本签名（外部触电类脚本表导入时打开）
                $newCh = 0; $merged = 0; $dup = 0;
                db()->beginTransaction();
                foreach ($items as $it) {
                    $catId = 0;
                    if ($it['cat'] !== '' && $it['cat'] !== '未分类') {
                        $it['cat'] = clean_field($it['cat'], 60);
                        $c = q1("SELECT id FROM categories WHERE name=?", [$it['cat']]);
                        if (!$c) { $mx = (int)(q1("SELECT COALESCE(MAX(sort),0) m FROM categories")['m'] ?? 0); ex("INSERT INTO categories(name,sort,enabled) VALUES(?,?,1)", [$it['cat'], $mx + 10]); $catId = (int)db()->lastInsertId(); }
                        else $catId = (int)$c['id'];
                    }
                    $chName = clean_field($it['name'], 100);
                    $url = normalize_line_url(clean_field($it['url'], 2000));
                    $lineSign = ($impScriptSign || is_proxy_script_url($url)) ? 1 : 0;
                    // 同分类同名频道自动合并为多线路（再导一份电信表，同名频道挂第二条线路）
                    $exist = q1("SELECT id FROM channels WHERE cat_id=? AND name=? ORDER BY id ASC LIMIT 1", [$catId, $chName]);
                    if ($exist) {
                        $chId = (int)$exist['id'];
                        $sameLine = q1("SELECT id FROM channel_lines WHERE channel_id=? AND url=?", [$chId, $url]);
                        if ($sameLine) { // 已有同线路：整批脚本签名同样生效，补开开关
                            if ($lineSign) ex("UPDATE channel_lines SET script_sign=1 WHERE id=?", [$sameLine['id']]);
                            $dup++; continue;
                        }
                        if ($dedupe && q1("SELECT id FROM channel_lines WHERE url=? AND operator=? AND province=?", [$url, $impOp, $impPr])) { $dup++; continue; }
                        $mx = (int)(q1("SELECT COALESCE(MAX(sort),0) m FROM channel_lines WHERE channel_id=?", [$chId])['m'] ?? 0);
                        ex("INSERT INTO channel_lines(channel_id,url,operator,province,protect_mode,ua,referer,sort,enabled,script_sign) VALUES(?,?,?,?,?,?,?,?,1,?)",
                           [$chId, $url, $impOp, $impPr, $impMode, clean_field($it['ua'], 300), clean_field($it['referer'] ?? '', 1000), $mx + 10, $lineSign]);
                        $merged++;
                    } else {
                        if ($dedupe && q1("SELECT id FROM channel_lines WHERE url=? AND operator=? AND province=?", [$url, $impOp, $impPr])) { $dup++; continue; }
                        $mx = (int)(q1("SELECT COALESCE(MAX(sort),0) m FROM channels WHERE cat_id=?", [$catId])['m'] ?? 0);
                        ex("INSERT INTO channels(cat_id,name,url,logo,sort,enabled) VALUES(?,?,?,?,?,1)",
                           [$catId, $chName, $url, clean_field($it['logo'], 1000), $mx + 10]);
                        $chId = (int)db()->lastInsertId();
                        ex("INSERT INTO channel_lines(channel_id,url,operator,province,protect_mode,ua,referer,sort,enabled,script_sign) VALUES(?,?,?,?,?,?,?,?,1,?)",
                           [$chId, $url, $impOp, $impPr, $impMode, clean_field($it['ua'], 300), clean_field($it['referer'] ?? '', 1000), 0, $lineSign]);
                        $newCh++;
                    }
                }
                db()->commit();
                flash("导入完成（{$impPr}{$impOp}" . ($impScriptSign ? '，整批脚本签名' : '') . "）：新频道 $newCh 个，合并为线路 $merged 条，跳过 $skipped 行" . ($dup ? "，重复线路跳过 $dup 条" : ''));
                $back = 'index.php?r=admin&page=channels#list'; break;
            case 'settings_save':
                set_setting('site_name', trim($_POST['site_name'] ?? '') ?: APP_NAME);
                set_setting('global_ua', clean_field($_POST['global_ua'] ?? '', 300));
                set_setting('source_protect', isset($_POST['source_protect']) ? '1' : '0');
                set_setting('allow_lan_source', isset($_POST['allow_lan_source']) ? '1' : '0');
                set_setting('proxy_tls_fallback', isset($_POST['proxy_tls_fallback']) ? '1' : '0');
                set_setting('proxy_ipv4', isset($_POST['proxy_ipv4']) ? '1' : '0');
                set_setting('proxy_mode', ($_POST['proxy_mode'] ?? 'light') === 'full' ? 'full' : 'light');
                $ttl = (int)($_POST['proxy_url_ttl_hours'] ?? 6);
                set_setting('proxy_url_ttl_hours', (string)(in_array($ttl, [1, 6, 12, 24], true) ? $ttl : 6));
                set_setting('max_ips_24h', (string)max(0, min(100, (int)($_POST['max_ips_24h'] ?? 3))));
                set_setting('sub_pull_limit_1h', (string)max(0, min(10000, (int)($_POST['sub_pull_limit_1h'] ?? 30))));
                set_setting('token_rotate_days', (string)max(0, min(365, (int)($_POST['token_rotate_days'] ?? 0))));
                set_setting('fingerprint', isset($_POST['fingerprint']) ? '1' : '0');
                set_setting('expire_grace_days', (string)max(0, min(3650, (int)($_POST['expire_grace_days'] ?? 30))));
                $palette = trim($_POST['theme_palette'] ?? 'turquoise');
                if (isset(theme_palettes()[$palette])) set_setting('theme_palette', $palette);
                flash('设置已保存');
                $retTab = in_array($_POST['ret_tab'] ?? 'site', ['site', 'protect', 'scripts', 'member', 'theme'], true) ? $_POST['ret_tab'] : 'site';
                $back = 'index.php?r=admin&page=settings#' . $retTab; break;
            case 'script_upload':
                $back = 'index.php?r=admin&page=settings#scripts';
                $f = $_FILES['script_file'] ?? null;
                if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || empty($f['tmp_name']) || !is_uploaded_file($f['tmp_name'])) {
                    flash('没有收到脚本文件（或文件超过服务器上传上限）', 'err'); break;
                }
                $name = clean_script_name((string)($f['name'] ?? ''));
                if ($name === null) { flash('文件名不合法：只允许字母/数字/._- 开头的 .php 文件（如 itouchtv.php），index.php 为保留名', 'err'); break; }
                if ((int)($f['size'] ?? 0) > 2 * 1024 * 1024) { flash('脚本文件超过 2MB 上限', 'err'); break; }
                $head = (string)@file_get_contents($f['tmp_name'], false, null, 0, 4096);
                if (!str_contains($head, '<?php')) { flash('文件内容不像 PHP 脚本（没找到 <?php）', 'err'); break; }
                proxy_scripts_ensure();
                $dest = proxy_scripts_dir() . '/' . $name;
                if (file_exists($dest) && !isset($_POST['overwrite'])) {
                    flash("已有同名脚本 $name，要覆盖请勾选「同名覆盖」再上传", 'err'); break;
                }
                if (!@move_uploaded_file($f['tmp_name'], $dest)) { flash('保存脚本失败，请检查 data/ 目录写权限', 'err'); break; }
                @chmod($dest, 0644);
                flash("脚本 $name 已上传，线路地址填 proxy-scripts/$name?id=频道参数 即可");
                break;
            case 'script_delete':
                $back = 'index.php?r=admin&page=settings#scripts';
                $name = clean_script_name((string)($_POST['name'] ?? ''));
                if ($name === null || !is_file(proxy_scripts_dir() . '/' . $name)) { flash('脚本不存在', 'err'); break; }
                @unlink(proxy_scripts_dir() . '/' . $name);
                flash("脚本 $name 已删除，引用它的线路将无法播放");
                break;
            case 'rotate_server_secret':
                set_setting('server_secret', bin2hex(random_bytes(32)));
                flash('签名密钥已轮换，旧代理播放地址立即全失效，会员重新拉订阅即可恢复');
                $back = 'index.php?r=admin&page=settings#' . (($_POST['ret'] ?? '') === 'protect' ? 'protect' : 'scripts'); break;
            case 'data_recheck':
                $st = data_exposure_status(true);
                flash($st === 'safe' ? '重新检测：data/ 已挡住，数据库和脚本不能直接下载'
                    : ($st === 'exposed' ? '重新检测：data/ 仍能直接访问，请按页面提示加 Nginx deny 后再测' : '重新检测：暂时测不准，请确认 data deny 配置'),
                    $st === 'exposed' ? 'err' : 'ok');
                $back = 'index.php?r=admin&page=settings#scripts'; break;
            case 'admin_password':
                if (!password_verify($_POST['old'] ?? '', $adm['pass_hash'])) { flash('原密码不对', 'err'); break; }
                if (strlen($_POST['new'] ?? '') < 6) { flash('新密码至少 6 位', 'err'); break; }
                ex("UPDATE admins SET pass_hash=? WHERE id=?", [password_hash($_POST['new'], PASSWORD_DEFAULT), $adm['id']]);
                flash('管理员密码已修改'); break;
            case 'member_create':
                $u = trim($_POST['username'] ?? ''); $p = $_POST['password'] ?? '';
                $days = max(0, min(3650, (int)($_POST['days'] ?? 30)));
                if (!preg_match('/^[A-Za-z0-9_\x{4e00}-\x{9fa5}]{2,20}$/u', $u) || strlen($p) < 6) { flash('用户名 2-20 位，密码至少 6 位', 'err'); $back = 'index.php?r=admin&page=members#add'; break; }
                if (q1("SELECT id FROM members WHERE username=?", [$u])) { flash('这个用户名已被注册', 'err'); $back = 'index.php?r=admin&page=members#add'; break; }
                ex("INSERT INTO members(username,pass_hash,token,expire_at,token_rotated_at,created_at,operator,province) VALUES(?,?,?,?,?,?,?,?)",
                   [$u, password_hash($p, PASSWORD_DEFAULT), new_token(), date('Y-m-d H:i:s', time() + $days * 86400), now(), now(),
                    clean_operator($_POST['operator'] ?? '全网通'), clean_province($_POST['province'] ?? '全国')]);
                flash("会员 $u 已创建，开通 $days 天"); $back = 'index.php?r=admin&page=members#list'; break;
            case 'fingerprint_query':
                $_SESSION['fp_result'] = fingerprint_lookup((string)($_POST['text'] ?? ''));
                $back = 'index.php?r=admin&page=fingerprint#result'; break;
            case 'member_network':
                ex("UPDATE members SET operator=?,province=? WHERE id=?",
                   [clean_operator($_POST['operator'] ?? '全网通'), clean_province($_POST['province'] ?? '全国'), (int)$_POST['id']]);
                flash('会员运营商/省份已保存'); $back = 'index.php?r=admin&page=members#list'; break;
            case 'member_toggle':
                $id = (int)$_POST['id']; $m = q1("SELECT status FROM members WHERE id=?", [$id]);
                if ($m) ex("UPDATE members SET status=? WHERE id=?", [(int)$m['status'] ? 0 : 1, $id]);
                flash('会员状态已切换'); break;
            case 'member_add_days':
                $id = (int)$_POST['id']; $days = max(-3650, min(3650, (int)($_POST['days'] ?? 0))); $m = q1("SELECT expire_at FROM members WHERE id=?", [$id]);
                if ($m && $days !== 0) {
                    $base = ($m['expire_at'] && strtotime($m['expire_at']) > time()) ? strtotime($m['expire_at']) : time();
                    ex("UPDATE members SET expire_at=? WHERE id=?", [date('Y-m-d H:i:s', $base + $days * 86400), $id]);
                    flash("已调整 $days 天");
                }
                break;
            case 'member_reset_token':
                ex("UPDATE members SET token=?, token_rotated_at=? WHERE id=?", [new_token(), now(), (int)$_POST['id']]);
                flash('该会员订阅地址已重置，旧地址失效'); break;
            case 'member_delete':
                ex("DELETE FROM sub_logs WHERE member_id=?", [(int)$_POST['id']]);
                ex("DELETE FROM play_logs WHERE member_id=?", [(int)$_POST['id']]);
                ex("DELETE FROM members WHERE id=?", [(int)$_POST['id']]); flash('会员已删除（卡密使用记录保留）'); break;
            case 'cards_gen':
                $count = max(1, min(1000, (int)($_POST['count'] ?? 1)));
                $days = max(1, min(3650, (int)($_POST['days'] ?? 30)));
                $note = trim($_POST['note'] ?? '');
                $batch = date('YmdHis');
                $made = 0; $tries = 0;
                db()->beginTransaction();
                while ($made < $count && $tries < $count * 20) {
                    $tries++;
                    try { ex("INSERT INTO cards(code,days,batch,note,created_at) VALUES(?,?,?,?,?)", [gen_card_code(), $days, $batch, $note, now()]); $made++; }
                    catch (PDOException $e) { /* 卡号撞了重试 */ }
                }
                db()->commit();
                flash("已生成 {$made} 张卡密（每张 {$days} 天，批次 {$batch}）");
                $back = 'index.php?r=admin&page=cards&batch=' . $batch . '#list'; break;
            case 'card_void':
                ex("UPDATE cards SET status=2 WHERE id=? AND status=0", [(int)$_POST['id']]); flash('卡密已作废'); break;
            case 'sync_save':
                // 只存同步开关/路径，不动备份配置（否则会把备份目标重置回 R2）
                set_setting('sync_enabled', isset($_POST['sync_enabled']) ? '1' : '0');
                $sp = trim((string)($_POST['sync_path'] ?? ''), '/');
                if ($sp !== '') set_setting('sync_path', $sp);
                flash('同步设置已保存');
                $back = 'index.php?r=admin&page=backup'; break;
            case 'sync_now':
                // 联网上传前释放 session 锁：对象存储慢时不堵其他标签页，
                // flash() 会按需重开 session 写提示，登录态已落盘不丢
                if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                $r2 = sync_playlist_to_storage();
                flash($r2['msg'], $r2['ok'] ? 'ok' : 'err');
                $back = 'index.php?r=admin&page=backup'; break;
            case 'bk_save':
            case 'bk_test':
            case 'bk_now':
                $back = 'index.php?r=admin&page=backup&tab=settings';
                // 立即备份页的按钮不带设置表单时，直接用已保存的设置
                $bk = isset($_POST['bk_target']) ? bk_apply_form($a !== 'bk_test') : bk_settings();
                if ($a === 'bk_test') {
                    [$ok, $msg] = bk_test_target($bk);
                    flash($msg, $ok ? 'ok' : 'err');
                } elseif ($a === 'bk_now') {
                    [$ok, $msg] = bk_run('manual', $bk);
                    flash($msg, $ok ? 'ok' : 'err');
                    $back .= '&tab=now';
                } else {
                    $missing = bk_required($bk);
                    if ($bk['bk_enabled'] === '1' && $missing) {
                        set_setting('bk_enabled', '0');
                        flash('设置已保存，但' . bk_target_label($bk['bk_target']) . '还缺：' . implode('、', $missing) . '，定时备份未启用', 'err');
                    } else {
                        flash('备份设置已保存' . ($bk['bk_enabled'] === '1' ? '，定时备份已启用（' . bk_target_label($bk['bk_target']) . '）' : '（定时备份未启用）'));
                    }
                }
                break;
            case 'bk_reset_token':
                set_setting('bk_token', bin2hex(random_bytes(16)));
                flash('计划任务触发令牌已重置，旧地址立即失效，记得更新宝塔计划任务里的地址');
                $back = 'index.php?r=admin&page=backup&tab=settings';
                break;
            case 'bk_restore_upload':
                $back = 'index.php?r=admin&page=backup&tab=restore';
                if (empty($_FILES['restore_file']['tmp_name']) || !is_uploaded_file($_FILES['restore_file']['tmp_name'])) {
                    flash('没有收到备份文件', 'err');
                } else {
                    [$ok, $msg] = bk_restore_from_zip($_FILES['restore_file']['tmp_name']);
                    flash($msg, $ok ? 'ok' : 'err');
                }
                break;
            case 'bk_restore_local':
                $back = 'index.php?r=admin&page=backup&tab=restore';
                $name = basename((string)($_POST['local_name'] ?? ''));
                $valid = array_column(bk_local_backups(), 'name');
                if (!in_array($name, $valid, true)) {
                    flash('本地备份不存在', 'err');
                } else {
                    [$ok, $msg] = bk_restore_from_zip(dirname(db_path()) . '/backups/' . $name);
                    flash($msg, $ok ? 'ok' : 'err');
                }
                break;
            case 'upgrade_check':
                $info = up_check_update();
                up_store_update($info);
                flash($info ? '发现新版本 v' . $info['version'] . '，点「升级」手动升级' : '已是最新版本 v' . APP_VERSION);
                $back = 'index.php?r=admin&page=upgrade#remote';
                break;
            case 'upgrade_remote':
                [$ok, $msg] = up_remote_upgrade();
                flash($msg, $ok ? 'ok' : 'err');
                $back = 'index.php?r=admin&page=upgrade#remote';
                break;
            case 'upgrade_upload':
                [$ok, $msg] = up_upload();
                flash($msg, $ok ? 'ok' : 'err');
                $back = 'index.php?r=admin&page=upgrade#upload';
                break;
            case 'upgrade_log_clear':
                $cleared = up_clear_log();
                flash($cleared ? '升级记录已清空' : '清空失败：日志文件删不掉，请检查 data/ 目录权限', $cleared ? 'ok' : 'err');
                $back = 'index.php?r=admin&page=upgrade#log';
                break;
            case 'upgrade_local':
                [$ok, $msg] = up_local((string)($_POST['local_file'] ?? ''));
                flash($msg, $ok ? 'ok' : 'err');
                $back = 'index.php?r=admin&page=upgrade#local';
                break;
            default:
                // 动作值没传到（如旧版形变按钮禁用后 name/value 丢失）时明确报错，不许闪回无提示
                up_log('失败：收到无法识别的操作（a=' . ($a !== '' ? $a : '空') . '），未执行任何动作');
                flash('操作没有执行：提交的动作无法识别（a=' . ($a !== '' ? $a : '空') . '）。请刷新页面重试；若是升级按钮反复如此，请改用「上传升级包」升级一次到新版修复', 'err');
                break;
        }
        if (in_array($a, ['cat_save','cat_batch_mode','cat_toggle','cat_move','cat_delete','ch_save','ch_toggle','ch_delete','ch_batch_delete','import'], true)
            && setting('sync_enabled', '0') === '1') {
            // 自动同步挪到响应后后台执行：保存频道不被对象存储上传拖住，
            // 也不持 session 锁堵其他标签页（与伪定时备份 bk_maybe_run 同款）。
            // 同步结果写 sync_msg，在「数据备份」页可见。
            // 非 FPM 环境没有 fastcgi_finish_request，靠 Content-Length: 0
            // 让浏览器拿到跳转就走，不等后台同步结束才关连接
            if (!headers_sent()) { header('Connection: close'); header('Content-Length: 0'); }
            register_shutdown_function(function () {
                try {
                    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
                    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                    ignore_user_abort(true);
                    sync_playlist_to_storage();
                } catch (Throwable $ex) {
                    bk_log('[sync] 异常 ' . $ex->getMessage());
                }
            });
        }
        redirect($back);
    }
    redirect('index.php?r=login');
}

// ---------- 导出（GET，管理员） ----------
if ($r === 'export' && admin()) {
    $type = ($_GET['type'] ?? 'm3u') === 'txt' ? 'txt' : 'm3u';
    // operator=all 导出全部线路；operator=联通&province=广东 按该运营商选线；不传默认全部线路
    $op = $_GET['operator'] ?? 'all';
    if ($op !== 'all') $op = clean_operator($op);
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="iptv.' . $type . '"');
    echo build_playlist($type, false, '', '', null, $op, clean_province($_GET['province'] ?? '全国'));
    exit;
}
// 版本检测异步接口：首次打开/刷新后台时前端调用一次，结果存 session，
// 切换标签页不调用、直接用缓存角标。渲染不阻塞在这里。
if ($r === 'update_check' && admin()) {
    header('Content-Type: application/json; charset=utf-8');
    // 释放 session 锁再联网查版本：查版本慢时不拖住其他标签页（PHP session 独占锁）
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $info = up_check_update();
    session_boot();
    up_store_update($info);
    echo json_encode(['ok' => true, 'update' => $info, 'current' => APP_VERSION]);
    exit;
}
if ($r === 'backup_download' && admin()) {
    $name = basename((string)($_GET['name'] ?? ''));
    $valid = array_column(bk_local_backups(), 'name');
    if (!in_array($name, $valid, true)) { http_response_code(404); exit('备份不存在'); }
    $path = dirname(db_path()) . '/backups/' . $name;
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
// 文件夹脚本下载备份（管理员）
if ($r === 'script_download' && admin()) {
    $name = clean_script_name((string)($_GET['name'] ?? ''));
    $path = $name === null ? '' : proxy_scripts_dir() . '/' . $name;
    if ($name === null || !is_file($path)) { http_response_code(404); exit('脚本不存在'); }
    header('Content-Type: application/x-httpd-php');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
// 脚本代理守卫下载（管理员）：守卫文件不含真实密钥，密钥单独填 timed-proxy-key.php
if ($r === 'download_guard' && admin()) {
    $path = __DIR__ . '/timed-proxy-guard.php';
    header('Content-Type: application/x-httpd-php');
    header('Content-Disposition: attachment; filename="timed-proxy-guard.php"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
if ($r === 'download_key_template' && admin()) {
    header('Content-Type: application/x-httpd-php');
    header('Content-Disposition: attachment; filename="timed-proxy-key.php"');
    echo "<?php\n// 把 IPTV 后台「设置 → 文件夹脚本」里显示的系统签名密钥填到引号里。\n"
        . "// 本文件与 timed-proxy-guard.php、代理脚本放同一目录，不要进仓库、不要外发。\n"
        . "// 后台轮换签名密钥后，这里要同步更新。\nreturn '在这里填系统签名密钥';\n";
    exit;
}
if ($r === 'export_cards' && admin()) {
    $rows = q("SELECT code,days FROM cards WHERE status=0 ORDER BY id ASC");
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Disposition: attachment; filename="cards-unused.txt"');
    foreach ($rows as $row) echo $row['code'] . '  ' . $row['days'] . "天\n";
    exit;
}


// 泄露溯源：粘贴泄露的订阅文本（或 #FP 标识行），定位是哪个会员泄露的
function fingerprint_lookup(string $text): array {
    $result = ['code_member' => null, 'ranking' => [], 'names' => 0];
    if (preg_match('/#FP:M(\d+)-([0-9A-F]{4})/i', $text, $m)) {
        $id = (int)$m[1];
        if (hash_equals(fingerprint_code($id), 'M' . $id . '-' . strtoupper($m[2]))) {
            $result['code_member'] = q1("SELECT id,username FROM members WHERE id=?", [$id]);
        }
    }
    // 解析泄露订阅里的频道名顺序
    $names = [];
    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#UA=') || str_starts_with($line, '#FP:')) continue;
        if (stripos($line, '#EXTINF') === 0) {
            if (preg_match('/,(.*)$/', $line, $mm)) $names[] = trim($mm[1]);
            continue;
        }
        if ($line[0] === '#') continue;
        if (preg_match('/^(.+?),\s*#genre#\s*$/i', $line)) continue;
        if (preg_match('/^(.+?),\s*(?:https?|rtmp|rtsp|udp):\/\//i', $line, $mm)) $names[] = trim($mm[1]);
    }
    $result['names'] = count($names);
    if (count($names) >= 2) {
        // 每个会员的预期顺序（启用分类+频道，指纹微调后）
        $cats = q("SELECT * FROM categories WHERE enabled=1 ORDER BY sort ASC,id ASC");
        $groups = [];
        foreach ($cats as $c) {
            $chs = q("SELECT * FROM channels WHERE cat_id=? AND enabled=1 ORDER BY sort ASC,id ASC", [$c['id']]);
            if ($chs) $groups[] = $chs;
        }
        $chs = q("SELECT * FROM channels WHERE cat_id=0 AND enabled=1 ORDER BY sort ASC,id ASC");
        if ($chs) $groups[] = $chs;
        foreach (q("SELECT id,username FROM members") as $mem) {
            $expected = [];
            foreach ($groups as $g) foreach (fingerprint_order($g, (int)$mem['id']) as $ch) $expected[] = $ch['name'];
            $match = 0; $n = min(count($names), count($expected));
            for ($i = 0; $i < $n; $i++) if ($names[$i] === $expected[$i]) $match++;
            $result['ranking'][] = ['id' => (int)$mem['id'], 'username' => $mem['username'],
                'match' => $match, 'total' => $n, 'pct' => $n ? round($match / $n * 100) : 0];
        }
        usort($result['ranking'], fn($a, $b) => $b['pct'] <=> $a['pct']);
        $result['ranking'] = array_slice($result['ranking'], 0, 5);
    }
    return $result;
}

function operator_options(string $cur): string {
    $out = '';
    foreach (operators() as $op) $out .= '<option value="' . h($op) . '"' . ($cur === $op ? ' selected' : '') . '>' . h($op) . '</option>';
    return $out;
}
function province_options(string $cur): string {
    $out = '';
    foreach (provinces() as $pr) $out .= '<option value="' . h($pr) . '"' . ($cur === $pr ? ' selected' : '') . '>' . h($pr) . '</option>';
    return $out;
}
function layout_head(string $title): void {
    global $siteName;
    $v = @filemtime(__DIR__ . '/assets/style.css') ?: APP_VERSION;
    echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . h($title) . ' - ' . h($siteName) . '</title><link rel="stylesheet" href="assets/style.css?v=' . $v . '">' . theme_style() . '</head><body>';
    $f = take_flash();
    if ($f) echo '<div class="toast ' . ($f[1] === 'err' ? 'toast-err' : '') . '" id="toast">' . h($f[0]) . '</div>';
}
function layout_foot(): void {
    $v = @filemtime(__DIR__ . '/assets/app.js') ?: APP_VERSION;
    echo '<script src="assets/app.js?v=' . $v . '"></script></body></html>';
}
function sub_url(string $token, string $type): string {
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $dir = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/');
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . $dir . '/sub.php?token=' . $token . '&type=' . $type;
}

// ---------- 页面 ----------
if (!$hasAdmin) {
    layout_head('首次设置');
    echo '<div class="auth-wrap"><div class="auth-card rise"><h1>' . h($siteName) . '</h1><p class="muted">首次访问，先创建管理员账号</p>';
    echo '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="setup">';
    echo '<label>管理员用户名<input name="username" required autocomplete="username"></label>';
    echo '<label>密码（至少 6 位）<input type="password" name="password" required autocomplete="new-password"></label>';
    echo '<button class="btn btn-primary morph" type="submit">创建管理员</button></form>';
    echo '<p class="foot">v' . APP_VERSION . ' · 开发者 ' . APP_AUTHOR . '</p></div></div>';
    layout_foot(); exit;
}

if ($r === 'login' || $r === 'register' || $r === '') {
    if ($r === '' && admin()) redirect('index.php?r=admin');
    if ($r === '' && member()) redirect('index.php?r=member');
    // 登录六式第 6 式「标签切换」：顶部 登录/注册 标签切换表单，管理员登录保留底部入口
    $authTab = $r === 'register' ? 'register' : ((($_GET['tab'] ?? '') === 'admin') ? 'admin' : 'login');
    layout_head($authTab === 'register' ? '注册' : '登录');
    echo '<div class="auth-wrap"><div class="auth-deco" aria-hidden="true"><i></i><i></i><i></i></div>';
    echo '<div class="auth-card rise"><div class="auth-brand"><span class="auth-logo"><svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor" aria-hidden="true"><path d="M8 5.5v13l11-6.5z"/></svg></span>';
    echo '<h1>' . h($siteName) . '</h1><p class="muted">直播订阅 · 会员中心</p></div>';
    echo '<div class="tabs auth-tabs" id="loginTabs"><span class="glider"></span>';
    echo '<a class="tab' . ($authTab === 'login' ? ' active' : '') . '" data-auth-tab="login" href="index.php?r=login">登录</a>';
    echo '<a class="tab' . ($authTab === 'register' ? ' active' : '') . '" data-auth-tab="register" href="index.php?r=register">注册</a></div>';
    // 会员登录
    echo '<div class="auth-panel' . ($authTab === 'login' ? ' on' : '') . '" data-auth-panel="login"' . ($authTab === 'login' ? '' : ' hidden') . '>';
    echo '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="member_login">';
    echo '<label>用户名<input name="username" required autocomplete="username" placeholder="会员用户名"></label>';
    echo '<label>密码<input type="password" name="password" required autocomplete="current-password" placeholder="密码"></label>';
    echo '<button class="btn btn-primary morph" type="submit">登录</button></form></div>';
    // 会员注册
    echo '<div class="auth-panel' . ($authTab === 'register' ? ' on' : '') . '" data-auth-panel="register"' . ($authTab === 'register' ? '' : ' hidden') . '>';
    echo '<p class="muted auth-hint">注册需要卡密，没有卡密先购买再注册</p><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="member_register">';
    echo '<label>用户名<input name="username" required autocomplete="username" placeholder="2-20 位字母/数字/中文"></label>';
    echo '<label>密码（至少 6 位）<input type="password" name="password" required autocomplete="new-password" placeholder="设置密码"></label>';
    echo '<label>卡密<input name="code" required autocomplete="off" placeholder="XXXX-XXXX-XXXX-XXXX"></label>';
    echo '<label>宽带运营商（选对了能看到对应单播频道，频道更多）<select name="operator">' . operator_options('全网通') . '</select></label>';
    echo '<label>所在省份<select name="province">' . province_options('全国') . '</select></label>';
    echo '<button class="btn btn-primary morph" type="submit">注册并开通</button></form></div>';
    // 管理员登录
    echo '<div class="auth-panel' . ($authTab === 'admin' ? ' on' : '') . '" data-auth-panel="admin"' . ($authTab === 'admin' ? '' : ' hidden') . '>';
    echo '<p class="muted auth-hint">管理员登录</p><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="admin_login">';
    echo '<label>管理员用户名<input name="username" required autocomplete="username"></label>';
    echo '<label>密码<input type="password" name="password" required autocomplete="current-password"></label>';
    echo '<button class="btn btn-primary morph" type="submit">管理员登录</button></form></div>';
    echo '<p class="auth-admin-link"><a href="index.php?r=login&tab=admin" data-auth-tab="admin"' . ($authTab === 'admin' ? ' hidden' : '') . '>管理员登录</a>';
    echo '<a href="index.php?r=login" data-auth-tab="login"' . ($authTab === 'admin' ? '' : ' hidden') . '>← 返回会员登录</a></p>';
    echo '<p class="foot">v' . APP_VERSION . ' · 开发者 ' . APP_AUTHOR . '</p></div></div>';
    layout_foot(); exit;
}

if ($r === 'member') {
    $me = member();
    if (!$me) redirect('index.php?r=login');
    layout_head('会员中心');
    $valid = member_valid($me);
    echo '<div class="member-wrap"><header class="member-head rise"><div><h1>' . h($siteName) . '</h1><p class="muted">会员中心 · ' . h($me['username']) . '</p></div>';
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="a" value="logout"><button class="btn" type="submit">退出</button></form></header>';
    $expired = member_expired($me);
    echo '<section class="card rise"><h2>会员状态</h2>';
    if ((int)$me['status'] !== 1) echo '<p class="status-bad">账号已被禁用，订阅暂停</p>';
    elseif ($valid) echo '<p class="status-ok">有效 · 到期 ' . h($me['expire_at']) . ' · 剩余 ' . days_left($me) . ' 天</p>';
    else {
        $delAt = member_delete_at($me);
        $delDays = $delAt ? max(0, (int)ceil(($delAt - time()) / 86400)) : 0;
        echo '<p class="status-bad">已过期' . ($me['expire_at'] ? '（到期 ' . h($me['expire_at']) . '）' : '') . '，订阅地址已失效。'
            . ($delDays > 0 ? $delDays . ' 天后账号自动删除，请尽快在下方兑换卡密续费。' : '账号即将自动删除，请立即兑换卡密续费。') . '</p>';
    }
    echo '<p class="muted">订阅拉取 ' . (int)$me['sub_count'] . ' 次' . ($me['last_sub_at'] ? ' · 最后拉取 ' . h($me['last_sub_at']) . '（' . h($me['last_sub_ip']) . '）' : '') . '</p></section>';
    echo '<section class="card rise"><h2>我的订阅地址' . ($expired ? '（已失效）' : '') . '</h2><p class="muted">把地址填到播放器的订阅/直播源里。地址带你的专属 token，不要发给别人。'
        . ($expired ? '当前已过期，地址拉不到频道，兑换续费后自动恢复，不用换地址。' : '') . '</p>';
    foreach (['m3u', 'txt'] as $t) {
        $u = sub_url($me['token'], $t);
        echo '<label class="sub-label">' . strtoupper($t) . ' 订阅' . ($expired ? ' · 已失效' : '') . '</label><div class="copy-row"><input readonly value="' . h($u) . '" id="sub-' . $t . '"><button class="btn copy-btn" data-copy="sub-' . $t . '" type="button">复制</button><a class="btn" href="' . h($u) . '" target="_blank" rel="noopener">预览</a></div>';
    }
    if ($expired) {
        echo '<p><button class="btn btn-danger" type="button" disabled title="过期不能重置">重置订阅地址（已过期，不能重置）</button></p>';
        echo '<p class="muted">先兑换卡密续费，恢复有效后才能重置订阅地址。</p>';
    } else {
        echo '<form method="post" class="inline-form" data-confirm="重置后旧订阅地址立即失效，播放器里要换新地址。确定重置？">' . csrf_field() . '<input type="hidden" name="a" value="reset_my_token"><button class="btn btn-danger" type="submit">重置订阅地址</button></form>';
    }
    echo '</section>';
    echo '<section class="card rise"><h2>我的宽带</h2><p class="muted">订阅按你的运营商和省份显示频道：绑对运营商能看到该运营商的单播频道 + 全网通频道，频道更多；选全网通只显示全网通频道。当前你的订阅有 ' . visible_channel_count(clean_operator($me['operator'] ?? '全网通'), clean_province($me['province'] ?? '全国')) . ' 个频道。换了宽带在这里改，重新拉订阅生效。</p>';
    echo '<form method="post" class="form form-inline">' . csrf_field() . '<input type="hidden" name="a" value="member_network">';
    echo '<label>运营商<select name="operator">' . operator_options(clean_operator($me['operator'] ?? '全网通')) . '</select></label>';
    echo '<label>省份<select name="province">' . province_options(clean_province($me['province'] ?? '全国')) . '</select></label>';
    echo '<button class="btn btn-primary morph" type="submit">保存</button></form></section>';
    echo '<section class="card rise"><h2>卡密兑换续费</h2><p class="muted">填新卡密兑换：未过期从当前到期时间往后顺延；已过期从兑换当天起算，订阅马上恢复。'
        . ((int)$me['status'] !== 1 ? '注意：账号已被禁用，兑换只加天数，不会解除禁用。' : '') . '</p>';
    echo '<form method="post" class="form form-inline">' . csrf_field() . '<input type="hidden" name="a" value="redeem">';
    echo '<label>卡密<input name="code" required autocomplete="off" placeholder="XXXX-XXXX-XXXX-XXXX"></label>';
    echo '<button class="btn btn-primary morph" type="submit">兑换续费</button></form></section>';
    echo '<p class="foot">v' . APP_VERSION . ' · 开发者 ' . APP_AUTHOR . '</p></div>';
    layout_foot(); exit;
}

if ($r === 'admin') {
    $adm = admin();
    if (!$adm) redirect('index.php?r=login&tab=admin');
    $menu = [
        '概览' => [['dashboard', '总览']],
        '频道' => [['categories', '分类管理'], ['channels', '频道列表'], ['import', '批量导入']],
        '会员' => [['members', '会员管理'], ['cards', '卡密管理'], ['fingerprint', '泄露溯源']],
        '系统' => [['settings', '设置'], ['backup', '数据备份'], ['upgrade', '在线升级'], ['password', '修改密码']],
    ];
    $titles = ['dashboard' => '总览', 'categories' => '分类管理', 'channels' => '频道列表', 'import' => '批量导入', 'members' => '会员管理', 'cards' => '卡密管理', 'fingerprint' => '泄露溯源', 'settings' => '设置', 'backup' => '数据备份', 'upgrade' => '在线升级', 'password' => '修改密码'];
    if (!isset($titles[$page])) $page = 'dashboard';
    $updateInfo = up_cached_update(); // 只读 session 缓存渲染，检测由前端首次打开/刷新时异步触发
    layout_head($titles[$page]);
    echo '<div class="admin" id="adminRoot" data-update-checked="' . (up_update_checked() ? '1' : '0') . '" data-current-version="' . APP_VERSION . '"><div class="sb-backdrop" id="sbBackdrop"></div><aside class="sidebar" id="sidebar"><div class="brand">' . h($siteName) . '<span>v' . APP_VERSION . '</span></div><nav class="side-nav" id="sideNav"><span class="glider"></span>';
    foreach ($menu as $group => $items) {
        echo '<div class="nav-group">' . h($group) . '</div>';
        foreach ($items as [$key, $label]) {
            echo '<a class="nav-item' . ($page === $key ? ' active' : '') . '" href="index.php?r=admin&page=' . $key . '">' . $label;
            if ($key === 'upgrade') echo '<em class="update-badge" id="updateBadge"' . ($updateInfo ? '' : ' hidden') . '>' . ($updateInfo ? 'v' . h($updateInfo['version']) : '') . '</em>';
            echo '</a>';
        }
    }
    echo '</nav><div class="side-foot">' . h($adm['username']) . '<span>开发者 ' . APP_AUTHOR . '</span></div></aside>';
    echo '<main class="main"><header class="topbar"><button class="btn btn-icon" id="collapseBtn" type="button" title="收起/展开侧栏">☰</button>';
    echo '<div class="crumb">后台 / <strong>' . $titles[$page] . '</strong></div>';
    echo '<form class="top-search" method="get"><input type="hidden" name="r" value="admin"><input type="hidden" name="page" value="channels"><input name="q" placeholder="搜频道名…" value="' . h($_GET['q'] ?? '') . '"></form>';
    echo '<form method="post">' . csrf_field() . '<input type="hidden" name="a" value="logout"><button class="btn" type="submit">退出</button></form></header>';
    echo '<div class="content">';
    echo '<div class="update-banner" id="updateBanner"' . (($updateInfo && $page !== 'upgrade') ? '' : ' hidden') . '>'
        . ($updateInfo ? '发现新版本 v' . h($updateInfo['version']) . '（当前 v' . APP_VERSION . '）'
            . ($updateInfo['notes'] ? '：' . h($updateInfo['notes']) : '')
            . ' <a href="index.php?r=admin&page=upgrade">去升级 →</a>' : '')
        . '</div>';
    require __DIR__ . '/core/admin_pages.php';
    echo '</div><p class="foot">IPTV 管理系统 v' . APP_VERSION . ' · 开发者 ' . APP_AUTHOR . '</p></main></div>';
    layout_foot(); exit;
}
redirect('index.php?r=login');
