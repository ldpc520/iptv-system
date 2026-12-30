<?php
// 后台各页（由 index.php 引入，$page 已定版）
// 通用 TAB（v1.3.9）：一个菜单页多功能区不上下堆叠，点标签只显示当前区。
// 默认 TAB 由服务端定（编辑时强制编辑 TAB）；URL hash 记住当前 TAB，刷新不跳回。
function page_tabs(string $group, array $tabs, string $default, bool $force = false): void {
    echo '<div class="tabs page-tabs" data-page-tabs="' . h($group) . '" data-default-tab="' . h($default) . '"'
        . ($force ? ' data-force-tab="1"' : '') . ' role="tablist"><span class="glider"></span>';
    foreach ($tabs as $key => $label) {
        echo '<button type="button" class="tab' . ($key === $default ? ' active' : '') . '" role="tab" data-tab="' . h($key) . '">' . h($label) . '</button>';
    }
    echo '</div>';
}
function tab_panel_open(string $group, string $key, string $default): void {
    echo '<div class="tab-panel' . ($key === $default ? ' on' : '') . '" data-tab-group="' . h($group) . '" data-tab-panel="' . h($key) . '">';
}
function tab_panel_close(): void { echo '</div>'; }
if ($page === 'dashboard') {
    $catN = (int)q1("SELECT COUNT(*) c FROM categories")['c'];
    $chN = (int)q1("SELECT COUNT(*) c FROM channels")['c'];
    $chOn = (int)q1("SELECT COUNT(*) c FROM channels WHERE enabled=1")['c'];
    $lineN = (int)q1("SELECT COUNT(*) c FROM channel_lines WHERE enabled=1")['c'];
    $memN = (int)q1("SELECT COUNT(*) c FROM members")['c'];
    $memValid = (int)q1("SELECT COUNT(*) c FROM members WHERE status=1 AND expire_at > ?", [now()])['c'];
    $cardUnused = (int)q1("SELECT COUNT(*) c FROM cards WHERE status=0")['c'];
    $todaySub = (int)q1("SELECT COUNT(*) c FROM sub_logs WHERE date(created_at)=date('now','localtime')")['c'];
    echo '<div class="stat-grid">';
    foreach ([['分类', $catN], ['频道（启用 ' . $chOn . '）', $chN], ['启用线路', $lineN], ['会员（有效 ' . $memValid . '）', $memN], ['未用卡密', $cardUnused], ['今日订阅拉取', $todaySub]] as [$label, $n]) {
        echo '<div class="stat card rise"><div class="stat-num">' . $n . '</div><div class="muted">' . h($label) . '</div></div>';
    }
    echo '</div>';
    $exposure = data_exposure_status();
    if ($exposure === 'exposed') {
        echo '<section class="card rise"><h2 class="status-bad">安全警告：数据库可被直接下载</h2>'
            . '<p>实测 <span class="mono">/data/iptv.db</span> 能从公网下走，里面有会员 token、卡密和密码哈希，必须立刻挡住。'
            . '宝塔 Nginx 站点在配置文件里加：<span class="mono">location ^~ /data/ { deny all; }</span> 后重载；Apache 已自带 data/.htaccess。</p></section>';
    } elseif ($exposure === 'safe') {
        echo '<p class="muted">安全自检：data/ 数据库直下载已被挡住。</p>';
    }
    $rows = q("SELECT c.name, COUNT(ch.id) n FROM categories c LEFT JOIN channels ch ON ch.cat_id=c.id GROUP BY c.id ORDER BY c.sort,c.id");
    $uncat = (int)q1("SELECT COUNT(*) c FROM channels WHERE cat_id=0")['c'];
    if ($uncat > 0) $rows[] = ['name' => '未分类', 'n' => $uncat];
    $max = 1; foreach ($rows as $row) $max = max($max, (int)$row['n']);
    echo '<section class="card rise"><h2>各分类频道数</h2>';
    if (!$rows) echo '<p class="muted">还没有分类，先去<a href="index.php?r=admin&page=categories">建分类</a>，或<a href="index.php?r=admin&page=import">批量导入</a>自动建。</p>';
    foreach ($rows as $row) {
        $w = (int)round((int)$row['n'] / $max * 100);
        echo '<div class="bar-row"><span class="bar-label">' . h($row['name']) . '</span><span class="bar-track"><span class="bar-fill" style="width:' . $w . '%"></span></span><span class="bar-num">' . (int)$row['n'] . '</span></div>';
    }
    echo '</section>';
}

if ($page === 'categories') {
    $edit = isset($_GET['edit']) ? q1("SELECT * FROM categories WHERE id=?", [(int)$_GET['edit']]) : null;
    $ctab = $edit ? 'add' : 'list';
    page_tabs('categories', ['list' => '分类列表', 'add' => $edit ? '编辑分类：' . $edit['name'] : '添加分类'], $ctab, (bool)$edit);
    tab_panel_open('categories', 'add', $ctab);
    echo '<section class="card rise"><h2>' . ($edit ? '编辑分类：' . h($edit['name']) : '添加分类') . '</h2><form method="post" class="form form-inline">' . csrf_field();
    echo '<input type="hidden" name="a" value="cat_save"><input type="hidden" name="id" value="' . (int)($edit['id'] ?? 0) . '">';
    echo '<label>分类名<input name="name" required value="' . h($edit['name'] ?? '') . '" placeholder="如 央视"></label>';
    echo '<label>排序<input type="number" name="sort" value="' . (int)($edit['sort'] ?? 0) . '"></label>';
    $cpm = $edit['protect_mode'] ?? 'follow';
    echo '<label>代理模式<select name="protect_mode">'
        . '<option value="follow"' . ($cpm === 'follow' ? ' selected' : '') . '>跟随全局设置</option>'
        . '<option value="redirect"' . ($cpm === 'redirect' ? ' selected' : '') . '>强制跳转（整类签名地址直接302，运营商单播选这个）</option>'
        . '<option value="proxy"' . ($cpm === 'proxy' ? ' selected' : '') . '>强制代理（整类真实源不下发）</option>'
        . '<option value="direct"' . ($cpm === 'direct' ? ' selected' : '') . '>强制直连（整类订阅显示真实源）</option>'
        . '</select></label>';
    echo '<label class="switch-label">启用<label class="jelly"><input type="checkbox" name="enabled" ' . (!$edit || $edit['enabled'] ? 'checked' : '') . '><span></span></label></label>';
    echo '<button class="btn btn-primary morph" type="submit">保存</button>';
    echo '<p class="muted wide">分类代理模式整类生效，类内频道没单独强制设置的都跟随分类（频道强制设置优先于分类）。运营商单播分类（联通/电信/移动）建议「强制跳转」：订阅是签名地址，打开立即 302 直连，不用等服务器抓列表超时，秒开；公网源分类用轻量代理（跟随全局开保护或强制代理）；组播 udpxy 分类强制跳转或直连。</p>';
    echo '<a class="btn" href="index.php?r=admin&page=categories#list" data-tab-go="categories:list">取消</a>';
    echo '</form></section>'; tab_panel_close();
    $rows = q("SELECT c.*, COUNT(ch.id) n FROM categories c LEFT JOIN channels ch ON ch.cat_id=c.id GROUP BY c.id ORDER BY c.sort ASC,c.id ASC");
    tab_panel_open('categories', 'list', $ctab);
    echo '<section class="card rise"><div class="list-head"><h2>全部分类（' . count($rows) . '）</h2>'
        . '<button class="btn btn-primary" type="button" data-tab-go="categories:add">+ 添加分类</button></div>';
    echo '<form method="post" id="catBatchForm" class="form form-inline filter-form">' . csrf_field() . '<input type="hidden" name="a" value="cat_batch_mode">';
    echo '<label>批量设代理模式<select name="protect_mode"><option value="redirect">强制跳转（单播整类秒开）</option><option value="proxy">强制代理</option><option value="direct">强制直连</option><option value="follow">跟随全局设置</option></select></label>';
    echo '<button class="btn" type="submit">应用到勾选分类</button><span class="muted">勾选下面的分类后点应用，整类立即生效</span></form>';
    echo '<div class="table-wrap"><table><thead><tr><th></th><th>分类名</th><th>频道数</th><th>代理模式</th><th>排序</th><th>启用</th><th>操作</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr id="cat-' . $row['id'] . '"' . ((int)($_GET['hl'] ?? 0) === (int)$row['id'] ? ' class="row-hl"' : '') . '><td><input type="checkbox" form="catBatchForm" name="ids[]" value="' . $row['id'] . '"></td><td>' . h($row['name']) . '</td><td>' . (int)$row['n'] . '</td><td>' . protect_mode_label($row['protect_mode'] ?? 'follow') . '</td><td>' . (int)$row['sort'] . '</td><td>';
        echo '<form method="post" class="inline">' . csrf_field() . '<input type="hidden" name="a" value="cat_toggle"><input type="hidden" name="id" value="' . $row['id'] . '"><label class="jelly"><input type="checkbox" ' . ($row['enabled'] ? 'checked' : '') . ' onchange="this.form.submit()"><span></span></label></form></td>';
        echo '<td class="ops"><div class="ops-cell"><a class="btn btn-sm" href="index.php?r=admin&page=categories&edit=' . $row['id'] . '">编辑</a>';
        echo '<div class="ops-menu"><button class="btn btn-sm ops-toggle" type="button" aria-haspopup="true" aria-expanded="false">操作 ▾</button><div class="ops-pop" hidden>';
        foreach (['up' => '上移', 'down' => '下移'] as $dir => $label) {
            echo '<form method="post">' . csrf_field() . '<input type="hidden" name="a" value="cat_move"><input type="hidden" name="id" value="' . $row['id'] . '"><input type="hidden" name="dir" value="' . $dir . '"><button class="ops-item" type="submit">' . $label . '</button></form>';
        }
        echo '<form method="post" data-confirm="删除分类「' . h($row['name']) . '」？其中 ' . (int)$row['n'] . ' 个频道将移到未分类。">' . csrf_field() . '<input type="hidden" name="a" value="cat_delete"><input type="hidden" name="mode" value="move"><input type="hidden" name="id" value="' . $row['id'] . '"><button class="ops-item ops-danger" type="submit">删除（频道移到未分类）</button></form>';
        echo '<form method="post" data-confirm="连带删除分类「' . h($row['name']) . '」和其中 ' . (int)$row['n'] . ' 个频道？删了找不回。">' . csrf_field() . '<input type="hidden" name="a" value="cat_delete"><input type="hidden" name="mode" value="delete"><input type="hidden" name="id" value="' . $row['id'] . '"><button class="ops-item ops-danger" type="submit">连频道一起删</button></form>';
        echo '</div></div></div></td></tr>';
    }
    echo '</tbody></table></div><p class="muted">停用的分类不会出现在会员订阅里。删分类默认把频道移到未分类，「连频道删」才一起删。代理模式优先级：频道强制设置 &gt; 分类模式 &gt; 全局开关。</p></section>'; tab_panel_close();
}

if ($page === 'channels') {
    $cats = q("SELECT * FROM categories ORDER BY sort ASC,id ASC");
    $edit = isset($_GET['edit']) ? q1("SELECT * FROM channels WHERE id=?", [(int)$_GET['edit']]) : null;
    $chtab = $edit ? 'add' : 'list';
    page_tabs('channels', ['list' => '频道列表', 'add' => $edit ? '编辑频道：' . $edit['name'] : '添加频道'], $chtab, (bool)$edit);
    echo '<div id="chTestResult" class="test-result hidden"></div>'; // 常驻 TAB 外，列表/编辑里点测试都看得到结果
    tab_panel_open('channels', 'add', $chtab);
    echo '<section class="card rise"><h2>' . ($edit ? '编辑频道：' . h($edit['name']) : '添加频道') . '</h2><form method="post" class="form form-grid">' . csrf_field();
    echo '<input type="hidden" name="a" value="ch_save"><input type="hidden" name="id" value="' . (int)($edit['id'] ?? 0) . '">';
    // 保存后回列表 TAB 并保留搜索/筛选/分页状态
    echo '<input type="hidden" name="ret_q" value="' . h($_GET['q'] ?? '') . '"><input type="hidden" name="ret_cat" value="' . h($_GET['cat'] ?? '') . '"><input type="hidden" name="ret_p" value="' . (int)($_GET['p'] ?? 1) . '">';
    echo '<label>频道名<input name="name" required value="' . h($edit['name'] ?? '') . '" placeholder="如 CCTV1 综合"></label>';
    echo '<label>分类<select name="cat_id"><option value="0">未分类</option>';
    foreach ($cats as $c) echo '<option value="' . $c['id'] . '"' . ($edit && (int)$edit['cat_id'] === (int)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    echo '</select></label>';
    echo '<label>台标 logo（可选）<input name="logo" value="' . h($edit['logo'] ?? '') . '" placeholder="https://…/logo.png"></label>';
    echo '<label>排序<input type="number" name="sort" value="' . (int)($edit['sort'] ?? 0) . '"></label>';
    echo '<label class="switch-label">启用<label class="jelly"><input type="checkbox" name="enabled" ' . (!$edit || $edit['enabled'] ? 'checked' : '') . '><span></span></label></label>';
    // 线路编辑器：一个频道多条线路，按运营商/省份定向。订阅按会员宽带自动选一条。
    $editLines = $edit ? q("SELECT * FROM channel_lines WHERE channel_id=? ORDER BY sort ASC,id ASC", [$edit['id']]) : [];
    if (!$editLines) $editLines = [['id' => 0, 'url' => '', 'operator' => '全网通', 'province' => '全国', 'protect_mode' => 'follow', 'ua' => '', 'referer' => '', 'sort' => 0, 'enabled' => 1, 'script_sign' => 0]];
    echo '<div class="wide lines-box"><div class="lines-head"><strong>线路（' . count($editLines) . ' 条）</strong>'
        . '<span class="muted">广东联通用户走广东联通线路，电信/移动同理；没匹配走全网通。单播线路代理模式选「强制跳转」秒开。</span>'
        . '<button class="btn btn-sm" type="button" id="addLineBtn">+ 添加线路</button></div>';
    echo '<div id="linesList">';
    foreach ($editLines as $li => $ln) {
        echo '<fieldset class="line-row"><legend>线路 ' . ($li + 1) . ' · ' . h(line_tag($ln)) . '</legend>';
        echo '<input type="hidden" name="line_id[]" value="' . (int)$ln['id'] . '">';
        echo '<label class="wide">播放地址<input name="line_url[]" value="' . h($ln['url']) . '" placeholder="https://…/index.m3u8 或 proxy-scripts/itouchtv.php?id=1197"></label>';
        echo '<label>运营商<select name="line_operator[]">' . operator_options(clean_operator($ln['operator'])) . '</select></label>';
        echo '<label>省份<select name="line_province[]">' . province_options(clean_province($ln['province'])) . '</select></label>';
        $lpm = $ln['protect_mode'] ?? 'follow';
        echo '<label>代理模式<select name="line_mode[]">'
            . '<option value="follow"' . ($lpm === 'follow' ? ' selected' : '') . '>跟随分类/全局</option>'
            . '<option value="redirect"' . ($lpm === 'redirect' ? ' selected' : '') . '>强制跳转（单播选这个）</option>'
            . '<option value="proxy"' . ($lpm === 'proxy' ? ' selected' : '') . '>强制代理</option>'
            . '<option value="direct"' . ($lpm === 'direct' ? ' selected' : '') . '>强制直连</option></select></label>';
        echo '<label>排序<input type="number" name="line_sort[]" value="' . (int)$ln['sort'] . '"></label>';
        echo '<label>UA（可选）<input name="line_ua[]" value="' . h($ln['ua']) . '" placeholder="留空用全局 UA"></label>';
        echo '<label>Referer（可选）<input name="line_referer[]" value="' . h($ln['referer']) . '" placeholder="源站防盗链要求时填"></label>';
        echo '<label class="switch-label">启用<label class="jelly"><input type="checkbox" name="line_enabled[' . $li . ']" value="1" ' . ($ln['enabled'] ? 'checked' : '') . '><span></span></label></label>';
        echo '<label class="switch-label">脚本签名<label class="jelly"><input type="checkbox" name="line_script_sign[' . $li . ']" value="1" ' . (!empty($ln['script_sign']) ? 'checked' : '') . '><span></span></label></label>';
        echo '<div class="line-ops">';
        if ($edit && (int)$ln['id'] > 0) echo '<button class="btn btn-sm" type="button" data-ch-test="' . $edit['id'] . '" data-line-test="' . (int)$ln['id'] . '" data-ch-name="' . h($edit['name']) . '">测试这条线路</button>';
        echo '<button class="btn btn-sm btn-danger" type="button" data-remove-line>删除线路</button></div>';
        echo '</fieldset>';
    }
    echo '</div></div>';
    echo '<p class="muted wide">订阅按会员运营商过滤频道：全网通会员只看得到有全网通线路的频道，运营商会员能看到该运营商（同省或全国）单播频道 + 全网通频道，其它运营商/省份的单播频道不显示，分类下频道全被过滤时分类也不出现。可见线路内选线优先级：同省同运营商 &gt; 同运营商全国 &gt; 同省全网通 &gt; 全网通全国。运营商单播线路（联通/电信/移动）只认网内地址，代理模式选「强制跳转」：订阅是签名地址，打开立即 302 让播放器在网内直连，秒开；公网全网通线路想防盗选「强制代理」。线路没强制设置时跟随所在分类，分类也没设才看全局。udpxy 组播地址（/udp/239.x.x.x:端口）是 TS 流没有播放列表，轻量模式自动 302；全代理转发整条流双倍吃带宽。触电类 PHP 代理脚本两种用法：①把原始脚本放进站点 proxy-scripts/ 文件夹（不用改脚本），线路地址填 proxy-scripts/itouchtv.php?id=1197，自动签名：订阅是签名 play 地址，验签后系统服务端执行脚本生成播放地址，无签名/过期不执行；②脚本在外部地址，打开该线路「脚本签名」开关，播放时自动附加时效签名（默认 6 小时）跳脚本，脚本端放守卫校验。已放置脚本清单在「设置 → 文件夹脚本」。</p>';
    echo '<div><button class="btn btn-primary morph" type="submit">保存频道</button> ';
    echo '<a class="btn" href="index.php?r=admin&page=channels#list" data-tab-go="channels:list">取消</a>';
    echo '</div></form></section>'; tab_panel_close();

    $qStr = trim($_GET['q'] ?? ''); $catFilter = $_GET['cat'] ?? '';
    $where = []; $params = [];
    if ($qStr !== '') { $where[] = 'ch.name LIKE ?'; $params[] = '%' . $qStr . '%'; }
    if ($catFilter !== '') { $where[] = 'ch.cat_id=?'; $params[] = (int)$catFilter; }
    $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $total = (int)q1("SELECT COUNT(*) c FROM channels ch" . $whereSql, $params)['c'];
    $per = 20; $pages = max(1, (int)ceil($total / $per)); $p = min($pages, max(1, (int)($_GET['p'] ?? 1)));
    $rows = q("SELECT ch.*, c.name cat_name, c.protect_mode cat_protect_mode FROM channels ch LEFT JOIN categories c ON c.id=ch.cat_id" . $whereSql . " ORDER BY ch.cat_id, ch.sort ASC, ch.id ASC LIMIT $per OFFSET " . (($p - 1) * $per), $params);
    $linesByCh = [];
    if ($rows) {
        $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
        foreach (q("SELECT * FROM channel_lines WHERE channel_id IN ($ids) ORDER BY channel_id,sort ASC,id ASC") as $l) $linesByCh[(int)$l['channel_id']][] = $l;
    }
    tab_panel_open('channels', 'list', $chtab);
    echo '<section class="card rise"><div class="list-head"><h2>频道列表（' . $total . '）</h2>'
        . '<button class="btn btn-primary" type="button" data-tab-go="channels:add">+ 添加频道</button></div>';
    echo '<form method="get" class="form form-inline filter-form"><input type="hidden" name="r" value="admin"><input type="hidden" name="page" value="channels">';
    echo '<label>搜索<input name="q" value="' . h($qStr) . '" placeholder="频道名"></label><label>分类<select name="cat"><option value="">全部分类</option><option value="0"' . ($catFilter === '0' ? ' selected' : '') . '>未分类</option>';
    foreach ($cats as $c) echo '<option value="' . $c['id'] . '"' . ($catFilter === (string)$c['id'] ? ' selected' : '') . '>' . h($c['name']) . '</option>';
    echo '</select></label><button class="btn" type="submit">筛选</button>';
    echo '<a class="btn" href="index.php?r=export&type=txt&operator=all">导出全部线路 TXT</a><a class="btn" href="index.php?r=export&type=m3u&operator=all">导出全部线路 M3U</a></form>';
    echo '<form method="get" class="form form-inline filter-form"><input type="hidden" name="r" value="export">'
        . '<label>按运营商导出<select name="operator">' . operator_options('联通') . '</select></label>'
        . '<label>省份<select name="province">' . province_options('全国') . '</select></label>'
        . '<label>格式<select name="type"><option value="m3u">M3U</option><option value="txt">TXT</option></select></label>'
        . '<button class="btn" type="submit">导出该运营商线路</button><span class="muted">与该运营商会员订阅一致：只出看得到的频道，每频道一行</span></form>';
    echo '<form method="post" data-confirm="批量删除选中的频道？">' . csrf_field() . '<input type="hidden" name="a" value="ch_batch_delete">';
    echo '<div class="table-wrap"><table><thead><tr><th><input type="checkbox" id="checkAll"></th><th>频道名</th><th>分类</th><th>线路</th><th>主线路地址</th><th>保护</th><th>启用</th><th>操作</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        echo '<tr id="ch-' . $row['id'] . '"' . ((int)($_GET['hl'] ?? 0) === (int)$row['id'] ? ' class="row-hl"' : '') . '><td><input type="checkbox" class="row-check" name="ids[]" value="' . $row['id'] . '"></td>';
        echo '<td>' . ($row['logo'] ? '<img class="logo" src="' . h($row['logo']) . '" alt="" onerror="this.remove()"> ' : '') . h($row['name']) . '</td>';
        echo '<td>' . h($row['cat_name'] ?? '未分类') . '</td>';
        $rlines = $linesByCh[(int)$row['id']] ?? [];
        $tags = array_map(fn($l) => line_tag($l) . ((int)$l['enabled'] ? '' : '(停)'), $rlines);
        echo '<td>' . count($rlines) . ' 条' . ($tags ? '<br><span class="muted">' . h(implode(' / ', $tags)) . '</span>' : '') . '</td>';
        echo '<td class="url-cell" title="' . h($row['url']) . '">' . h($row['url']) . '</td>';
        $pmLabel = ($row['protect_mode'] ?? 'follow') === 'follow'
            ? '跟随（' . protect_mode_label(effective_protect_mode($row, $row['cat_protect_mode'] ?? 'follow')) . '）'
            : protect_mode_label($row['protect_mode']);
        echo '<td>' . $pmLabel . '</td><td>';
        echo '<label class="jelly"><input type="checkbox" ' . ($row['enabled'] ? 'checked' : '') . ' data-toggle-channel="' . $row['id'] . '"><span></span></label></td>';
        echo '<td class="ops"><a class="btn btn-sm" href="index.php?r=admin&page=channels&edit=' . $row['id'] . '&q=' . urlencode($qStr) . '&cat=' . urlencode($catFilter) . '&p=' . $p . '">编辑</a>';
        echo '<button class="btn btn-sm" type="button" data-ch-test="' . $row['id'] . '" data-ch-name="' . h($row['name']) . '" title="从服务器测直连源和代理链路">测试</button>';
        echo '<button class="btn btn-sm btn-danger hold-btn" type="button" data-hold-action="ch_delete" data-hold-id="' . $row['id'] . '" title="长按删除">长按删除</button></td></tr>';
    }
    echo '</tbody></table></div><button class="btn btn-danger" type="submit">批量删除选中</button></form>';
    if ($pages > 1) {
        echo '<nav class="pager">';
        for ($i = 1; $i <= $pages; $i++) echo '<a class="btn btn-sm' . ($i === $p ? ' btn-primary' : '') . '" href="index.php?r=admin&page=channels&p=' . $i . '&q=' . urlencode($qStr) . '&cat=' . urlencode($catFilter) . '">' . $i . '</a> ';
        echo '</nav>';
    }
    echo '</section>'; tab_panel_close();
    // 隐藏表单：频道开关/长按删除共用
    echo '<form method="post" id="chActionForm" class="hidden">' . csrf_field() . '<input type="hidden" name="a" id="chActionA"><input type="hidden" name="id" id="chActionId"></form>';
}

if ($page === 'import') {
    echo '<section class="card rise"><h2>批量导入频道</h2><p class="muted">粘贴 txt 或 m3u 文本，自动识别。txt 用「分类,#genre#」分段；m3u 读 group-title 和 tvg-logo。没有的分类会自动建。</p>';
    echo '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="import">';
    echo '<label>频道文本<textarea name="text" rows="14" required placeholder="央视,#genre#&#10;CCTV1 综合,https://example.com/cctv1.m3u8&#10;广东卫视,proxy-scripts/itouchtv.php?id=1197&#10;&#10;或 m3u：&#10;#EXTM3U&#10;#EXTINF:-1 group-title=&quot;央视&quot;,CCTV1 综合&#10;https://example.com/cctv1.m3u8"></textarea></label>';
    echo '<div class="form-grid"><label>整批线路运营商（导入广东联通单播表就选联通）<select name="operator">' . operator_options('全网通') . '</select></label>';
    echo '<label>整批线路省份<select name="province">' . province_options('全国') . '</select></label>';
    echo '<label>整批线路代理模式<select name="protect_mode"><option value="follow">跟随分类/全局</option><option value="redirect">强制跳转（单播表选这个）</option><option value="proxy">强制代理</option><option value="direct">强制直连</option></select></label></div>';
    echo '<p class="muted">同分类同名频道会自动合并为多线路：先导全网通表，再导广东联通表，同名频道就挂上第二条广东联通线路，不会重复建频道。会员订阅按自己绑定的运营商/省份过滤频道并选线：全网通会员看不到单播频道，运营商会员看到单播+全网通频道。</p>';
    echo '<p class="muted">触电类 PHP 脚本频道两种用法：①脚本放在站点 <code>proxy-scripts/</code> 文件夹里（原始脚本不用改），导入地址填 <code>proxy-scripts/itouchtv.php?id=1197</code>，自动签名、不用开下面开关；②脚本在外部地址（如 http://你的IP/itouchtv.php?id=1197），打开下面「整批脚本签名」开关，脚本端需放守卫文件校验。两种都是订阅出签名地址、后台只存基础地址永不手动改。</p>';
    echo '<label class="switch-label">整批脚本签名（外部 PHP 代理脚本表打开；文件夹脚本地址 proxy-scripts/… 自动签名不用开）<label class="jelly"><input type="checkbox" name="script_sign"><span></span></label></label>';
    echo '<label class="switch-label">重复线路跳过<label class="jelly"><input type="checkbox" name="dedupe" checked><span></span></label></label>';
    echo '<button class="btn btn-primary morph" type="submit">开始导入</button></form></section>';
}

if ($page === 'members') {
    cleanup_expired_members(true); // 打开会员列表先清理过期超保留期的账号
    $qStr = trim($_GET['q'] ?? '');
    $rows = $qStr !== '' ? q("SELECT * FROM members WHERE username LIKE ? ORDER BY id DESC", ['%' . $qStr . '%']) : q("SELECT * FROM members ORDER BY id DESC");
    page_tabs('members', ['list' => '会员列表', 'add' => '添加会员'], 'list');
    tab_panel_open('members', 'add', 'list');
    echo '<section class="card rise"><h2>手动添加会员</h2><p class="muted">正常会员靠卡密注册；这里手动加号给熟人或补单用。</p>';
    echo '<form method="post" class="form form-inline">' . csrf_field() . '<input type="hidden" name="a" value="member_create">';
    echo '<label>用户名<input name="username" required placeholder="2-20 位"></label>';
    echo '<label>密码<input name="password" required placeholder="至少 6 位"></label>';
    echo '<label>开通天数<input type="number" name="days" value="30" min="0" max="3650"></label>';
    echo '<label>运营商<select name="operator">' . operator_options('全网通') . '</select></label>';
    echo '<label>省份<select name="province">' . province_options('全国') . '</select></label>';
    echo '<button class="btn btn-primary morph" type="submit">添加会员</button> <a class="btn" href="index.php?r=admin&page=members#list" data-tab-go="members:list">取消</a></form></section>'; tab_panel_close();
    tab_panel_open('members', 'list', 'list');
    echo '<section class="card rise"><div class="list-head"><h2>会员管理（' . count($rows) . '）</h2>'
        . '<button class="btn btn-primary" type="button" data-tab-go="members:add">+ 添加会员</button></div>';
    echo '<form method="get" class="form form-inline"><input type="hidden" name="r" value="admin"><input type="hidden" name="page" value="members"><label>搜索用户名<input name="q" value="' . h($qStr) . '"></label><button class="btn" type="submit">搜索</button></form>';
    echo '<div class="table-wrap"><table><thead><tr><th>用户名</th><th>宽带</th><th>订阅频道</th><th>到期时间</th><th>状态</th><th>订阅拉取</th><th>24h 拉取</th><th>播放</th><th>24h IP 数</th><th>最后拉取</th><th>操作</th></tr></thead><tbody>';
    $visCache = [];
    foreach ($rows as $m) {
        $visKey = clean_operator($m['operator'] ?? '全网通') . '|' . clean_province($m['province'] ?? '全国');
        if (!isset($visCache[$visKey])) $visCache[$visKey] = visible_channel_count(clean_operator($m['operator'] ?? '全网通'), clean_province($m['province'] ?? '全国'));
        $valid = member_valid($m);
        $delAt = member_delete_at($m);
        $delNote = $delAt ? '（' . max(0, (int)ceil(($delAt - time()) / 86400)) . ' 天后自动删除）' : '';
        echo '<tr><td>' . h($m['username']) . '</td><td>' . h(clean_province($m['province'] ?? '全国') === '全国' ? clean_operator($m['operator'] ?? '全网通') : clean_province($m['province']) . clean_operator($m['operator'] ?? '全网通')) . '</td><td>' . $visCache[$visKey] . ' 个</td><td>' . h($m['expire_at'] ?? '未开通') . ($valid ? '（剩 ' . days_left($m) . ' 天）' : $delNote) . '</td>';
        echo '<td>' . ((int)$m['status'] !== 1 ? '<span class="status-bad">已禁用</span>' : ($valid ? '<span class="status-ok">有效</span>' : '<span class="status-bad">已到期</span>')) . '</td>';
        echo '<td>' . (int)$m['sub_count'] . ' 次</td>';
        $pull24 = member_pull_count_24h((int)$m['id']); $pullLim = (int)setting('sub_pull_limit_1h', '30');
        echo '<td>' . ($pullLim > 0 && $pull24 > $pullLim * 4 ? '<span class="status-bad">' . $pull24 . ' 次（异常）</span>' : $pull24 . ' 次') . '</td>';
        echo '<td>' . (int)($m['play_count'] ?? 0) . ' 次</td>';
        $ipN = member_ip_count_24h((int)$m['id']); $ipLimit = (int)setting('max_ips_24h', '3');
        echo '<td>' . ($ipLimit > 0 && $ipN >= $ipLimit ? '<span class="status-bad">' . $ipN . '（达上限）</span>' : $ipN) . '</td>'; echo '<td>' . h($m['last_sub_at'] ?? '-') . ($m['last_sub_ip'] ? '<br><span class="muted">' . h($m['last_sub_ip']) . '</span>' : '') . '</td>';
        // 操作列：宽带下拉常驻，其余动作收进「操作 ▾」下拉（Popover），避免按钮挤压重叠
        echo '<td class="ops"><div class="ops-cell">';
        echo '<form method="post" class="net-form">' . csrf_field() . '<input type="hidden" name="a" value="member_network"><input type="hidden" name="id" value="' . $m['id'] . '"><select name="operator" title="运营商">' . operator_options(clean_operator($m['operator'] ?? '全网通')) . '</select><select name="province" title="省份">' . province_options(clean_province($m['province'] ?? '全国')) . '</select><button class="btn btn-sm" type="submit">改宽带</button></form>';
        echo '<div class="ops-menu"><button class="btn btn-sm ops-toggle" type="button" aria-haspopup="true" aria-expanded="false">操作 ▾</button><div class="ops-pop" hidden>';
        echo '<a class="ops-item" href="' . h(sub_url($m['token'], 'm3u')) . '" target="_blank" rel="noopener">预览 M3U 订阅</a>';
        echo '<a class="ops-item" href="' . h(sub_url($m['token'], 'txt')) . '" target="_blank" rel="noopener">预览 TXT 订阅</a>';
        echo '<form method="post" class="ops-days">' . csrf_field() . '<input type="hidden" name="a" value="member_add_days"><input type="hidden" name="id" value="' . $m['id'] . '"><input type="number" name="days" value="30" class="days-input" title="加减天数"><button class="btn btn-sm" type="submit">加天数</button></form>';
        echo '<form method="post">' . csrf_field() . '<input type="hidden" name="a" value="member_toggle"><input type="hidden" name="id" value="' . $m['id'] . '"><button class="ops-item" type="submit">' . ((int)$m['status'] ? '禁用' : '启用') . '</button></form>';
        echo '<form method="post" data-confirm="重置该会员订阅地址？旧地址立即失效。">' . csrf_field() . '<input type="hidden" name="a" value="member_reset_token"><input type="hidden" name="id" value="' . $m['id'] . '"><button class="ops-item" type="submit">重置订阅</button></form>';
        echo '<form method="post" data-confirm="删除会员「' . h($m['username']) . '」？">' . csrf_field() . '<input type="hidden" name="a" value="member_delete"><input type="hidden" name="id" value="' . $m['id'] . '"><button class="ops-item ops-danger" type="submit">删除</button></form>';
        echo '</div></div></div></td></tr>';
    }
    echo '</tbody></table></div></section>'; tab_panel_close();
}

if ($page === 'cards') {
    page_tabs('cards', ['list' => '卡密列表', 'gen' => '生成卡密'], 'list');
    tab_panel_open('cards', 'gen', 'list');
    echo '<section class="card rise"><h2>生成卡密</h2><form method="post" class="form form-inline">' . csrf_field() . '<input type="hidden" name="a" value="cards_gen">';
    echo '<label>数量<input type="number" name="count" value="10" min="1" max="1000"></label>';
    echo '<label>每张天数<input type="number" name="days" value="30" min="1"></label>';
    echo '<label>备注/批次说明<input name="note" placeholder="如 闲鱼第一批"></label>';
    echo '<button class="btn btn-primary morph" type="submit">生成</button>';
    echo '<a class="btn" href="index.php?r=export_cards">导出未用卡密</a></form>';
    echo '<p class="muted">数量填 1 就是单张。卡密格式 XXXX-XXXX-XXXX-XXXX，已去掉易混字符。会员注册时填卡密开通，没有卡密注册不了；续费在会员中心兑换新卡密。</p>'
        . '<p><a class="btn" href="index.php?r=admin&page=cards#list" data-tab-go="cards:list">取消</a></p></section>'; tab_panel_close();
    $status = $_GET['status'] ?? ''; $batch = $_GET['batch'] ?? '';
    $where = []; $params = [];
    if ($status !== '') { $where[] = 'c.status=?'; $params[] = (int)$status; }
    if ($batch !== '') { $where[] = 'c.batch=?'; $params[] = $batch; }
    $rows = q("SELECT c.*, m.username member_name FROM cards c LEFT JOIN members m ON m.id=c.used_by" . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . " ORDER BY c.id DESC LIMIT 200", $params);
    tab_panel_open('cards', 'list', 'list');
    echo '<section class="card rise"><div class="list-head"><h2>卡密列表（' . count($rows) . '）</h2>'
        . '<button class="btn btn-primary" type="button" data-tab-go="cards:gen">+ 生成卡密</button></div>';
    echo '<form method="get" class="form form-inline"><input type="hidden" name="r" value="admin"><input type="hidden" name="page" value="cards">';
    echo '<label>状态<select name="status"><option value="">全部</option>';
    foreach ([0 => '未用', 1 => '已用', 2 => '作废'] as $k => $label) echo '<option value="' . $k . '"' . ($status === (string)$k ? ' selected' : '') . '>' . $label . '</option>';
    echo '</select></label><label>批次<input name="batch" value="' . h($batch) . '" placeholder="批次号"></label><button class="btn" type="submit">筛选</button></form>';
    echo '<div class="table-wrap"><table><thead><tr><th>卡密</th><th>天数</th><th>状态</th><th>批次/备注</th><th>使用者</th><th>使用时间</th><th>操作</th></tr></thead><tbody>';
    foreach ($rows as $c) {
        $st = [0 => '<span class="status-ok">未用</span>', 1 => '<span class="muted">已用</span>', 2 => '<span class="status-bad">作废</span>'][(int)$c['status']];
        echo '<tr><td class="mono">' . h($c['code']) . '</td><td>' . (int)$c['days'] . '</td><td>' . $st . '</td>';
        echo '<td>' . h($c['batch']) . ($c['note'] ? '<br><span class="muted">' . h($c['note']) . '</span>' : '') . '</td>';
        // 使用者优先显示现存会员名；会员已删除时显示快照名并标注，审计不断
        $usedLabel = '-';
        if (!empty($c['member_name'])) $usedLabel = $c['member_name'];
        elseif (!empty($c['used_by']) || trim((string)($c['used_name'] ?? '')) !== '') {
            $snap = trim((string)($c['used_name'] ?? ''));
            $usedLabel = ($snap !== '' ? $snap : '会员#' . (int)$c['used_by']) . '（已删除）';
        }
        echo '<td>' . h($usedLabel) . '</td><td>' . h($c['used_at'] ?? '-') . '</td><td class="ops">';
        if ((int)$c['status'] === 0) echo '<button class="btn btn-sm copy-text" type="button" data-text="' . h($c['code']) . '">复制</button><form method="post" class="inline" data-confirm="作废这张卡密？">' . csrf_field() . '<input type="hidden" name="a" value="card_void"><input type="hidden" name="id" value="' . $c['id'] . '"><button class="btn btn-sm btn-danger" type="submit">作废</button></form>';
        echo '</td></tr>';
    }
    echo '</tbody></table></div></section>'; tab_panel_close();
}

if ($page === 'settings') {
    $presets = [
        'okhttp' => 'okhttp/4.12.0',
        'ExoPlayer' => 'ExoPlayerLib/2.18.1',
        'VLC' => 'VLC/3.0.20 LibVLC/3.0.20',
        '浏览器' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
    ];
    page_tabs('settings', ['site' => '站点与 UA', 'protect' => '防盗与代理', 'scripts' => '文件夹脚本', 'member' => '会员过期', 'theme' => '主题配色'], 'site');
    echo '<section class="card rise"><h2>站点设置</h2><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="settings_save">'
        . '<input type="hidden" name="ret_tab" value="site" data-tab-field="settings">';
    tab_panel_open('settings', 'site', 'site');
    echo '<label>站点名称<input name="site_name" value="' . h(setting('site_name', APP_NAME)) . '"></label>';
    echo '<label>全局 UA（User-Agent）<input name="global_ua" id="globalUa" value="' . h(setting('global_ua')) . '" placeholder="留空则订阅不带 UA"></label>';
    echo '<div class="preset-row"><span class="muted">常用 UA 一键填：</span>';
    foreach ($presets as $label => $ua) echo '<button class="btn btn-sm preset-ua" type="button" data-ua="' . h($ua) . '">' . h($label) . '</button>';
    echo '<button class="btn btn-sm preset-ua" type="button" data-ua="">清空</button></div>';
    echo '<p class="muted">m3u 订阅会带 #EXTVLCOPT:http-user-agent，txt 订阅首行带 #UA= 注释。频道单独填了 UA 时以频道为准。</p>'; tab_panel_close();
    tab_panel_open('settings', 'protect', 'site');
    echo '<div class="palette-field"><span class="palette-title">防盗设置（默认都不吃带宽）</span>';
    echo '<label>每会员 24 小时 IP 上限（默认 3，0=不限）。家里电视+手机+电脑够用了；订阅地址被转发共享时，超限的新 IP 拉不到订阅，老 IP 不受影响<input type="number" name="max_ips_24h" min="0" max="100" value="' . (int)setting('max_ips_24h', '3') . '"></label>';
    echo '<label>每会员每小时订阅拉取上限（默认 30 次，0=不限）。正常播放器几小时才拉一次；地址外泄被一堆人拉时会撞上限被拒<input type="number" name="sub_pull_limit_1h" min="0" max="10000" value="' . (int)setting('sub_pull_limit_1h', '30') . '"></label>';
    echo '<label>订阅地址自动轮换（天，0=关）。开了之后每 N 天地址自动换新、旧的失效，防地址被长期转发；代价是会员要到会员中心复制新地址填回播放器，容易来问你<input type="number" name="token_rotate_days" min="0" max="365" value="' . (int)setting('token_rotate_days', '0') . '"></label>';
    echo '<label class="switch-label">泄露指纹（默认开）：每个会员订阅的频道顺序做轻微的专属微调，m3u 里带一行会员标识注释（播放器忽略）。订阅被转发泄露时，在「泄露溯源」粘贴泄露内容就能定位是哪个会员，查到后禁用或重置他的订阅<label class="jelly"><input type="checkbox" name="fingerprint" ' . (setting('fingerprint', '1') === '1' ? 'checked' : '') . '><span></span></label></label>';
    echo '<label class="switch-label">源地址保护代理（默认关，吃带宽）：订阅里每条频道换成本站代理地址，真实源不下发、过期播放立刻失效。代价是每个观众的播放流量都走你的服务器转发，观众越多带宽吃得越多，不划算一般别开<label class="jelly"><input type="checkbox" name="source_protect" ' . (setting('source_protect', '0') === '1' ? 'checked' : '') . '><span></span></label></label>';
    echo '<label class="switch-label">允许内网源（只对上面的代理生效；自家 udpxy 等 192.168 源才开，关着可防导入的恶意源把服务器当内网跳板）<label class="jelly"><input type="checkbox" name="allow_lan_source" ' . (setting('allow_lan_source', '0') === '1' ? 'checked' : '') . '><span></span></label></label>';
    echo '<label class="switch-label">代理忽略源站证书错误（默认开）：源站 HTTPS 证书过期/自签时，代理先按正常校验抓，失败再降级不校验重试。频道地址是你自己填的，降级风险主要是中间人换源；关掉则证书有问题的源直接播不了<label class="jelly"><input type="checkbox" name="proxy_tls_fallback" ' . (setting('proxy_tls_fallback', '1') === '1' ? 'checked' : '') . '><span></span></label></label>';
    echo '<label class="switch-label">代理强制 IPv4（默认关）：源域名同时有 IPv6 记录且服务器 IPv6 不通时，代理会卡在超时。开了只走 IPv4，源只有 IPv6 时别开<label class="jelly"><input type="checkbox" name="proxy_ipv4" ' . (setting('proxy_ipv4', '0') === '1' ? 'checked' : '') . '><span></span></label></label>';
    echo '<p class="muted">代理模式优先级：频道强制设置 &gt; 分类模式 &gt; 全局开关。运营商单播分类（联通/电信/移动）在「分类管理」整类设「强制跳转」秒开，不用逐频道改；公网源分类跟随全局轻量代理；组播 udpxy 分类强制跳转或直连。频道列表点「测试」能从服务器实测连不连得上。</p>';
    echo '<label>代理模式<select name="proxy_mode">'
        . '<option value="light"' . (proxy_mode() === 'light' ? ' selected' : '') . '>轻量代理（只代理播放列表，几乎不吃带宽，默认）</option>'
        . '<option value="full"' . (proxy_mode() === 'full' ? ' selected' : '') . '>全代理（列表+分片都转发，吃带宽）</option>'
        . '</select></label>';
    echo '<p class="muted">四种方式分清：<br>①轻量列表代理（默认）：服务器只抓 m3u8 列表签名重写，分片直连源站 CDN，几乎不吃带宽；分片域名会暴露。抓列表失败（如阿里云连不上联通单播源）会自动降级 302 跳真实源让播放器直连，不会直接 502。<br>②频道「强制跳转」：订阅是签名地址，打开直接 302 真实源、不抓列表，单播源用这个最稳；跳转后真实地址出现在播放器请求里，懂行的人能抓到，但订阅文件不暴露、签名过期失效。<br>③全代理：列表+分片都转发，藏得彻底，每个观众一份流量吃带宽。<br>④频道「强制直连」：订阅直接显示真实源，最快但完全暴露。<br>udpxy 组播 TS 流没有列表，轻量模式自动 302；全代理转发整条流双倍吃带宽。</p>';
    $ttlH = (int)setting('proxy_url_ttl_hours', '6');
    echo '<label>代理地址有效期（小时）。订阅里的代理播放地址是签名短时效地址（不带会员 token），每次拉订阅现生成；地址被转发出去，过期自动失效，播放器重新拉订阅拿到新地址。有效期越短越防转发，但播放器长时间不拉订阅会播不了、要手动刷新订阅；6 小时一般够用<select name="proxy_url_ttl_hours">';
    foreach ([1, 6, 12, 24] as $h) echo '<option value="' . $h . '"' . ($ttlH === $h ? ' selected' : '') . '>' . $h . ' 小时</option>';
    echo '</select></label>';
    echo '<p class="muted">签名地址解决的是代理地址被转发长期使用的问题；解决不了单播源云服务器连不上的问题，那个靠频道设「强制直连」。</p>';
    echo '<p class="muted">直连模式下真实源地址就在订阅里，会员把订阅转发出去，别人能看，但 IP 上限和拉取上限会卡住共享，指纹能查出是谁发的。真要连源都不给人看，只能开代理吃带宽，二选一。</p></div>';
    echo '<div class="palette-field"><span class="palette-title">签名密钥</span>';
    echo '<p class="muted">代理播放地址、外部脚本时效地址都用这把系统签名密钥签名。密钥截图/转发泄露了立刻轮换：轮换后旧签名地址全部失效（403），会员重新拉订阅拿新地址；外部脚本端 timed-proxy-key.php 要同步更新成新密钥；文件夹脚本（「文件夹脚本」TAB 上传的）不用管，自动跟随新密钥。密钥本身默认打码，在「文件夹脚本」TAB 点「显示密钥」才露。</p>';
    echo '<form method="post" class="inline-form" data-confirm="轮换签名密钥后，所有已发出的签名播放地址立即失效，会员重新拉订阅即可恢复；外部脚本 key 文件要同步更新。确定轮换？">' . csrf_field()
        . '<input type="hidden" name="a" value="rotate_server_secret"><input type="hidden" name="ret" value="protect">'
        . '<button class="btn btn-danger" type="submit">轮换签名密钥（旧签名地址立即全失效）</button></form></div>';
    echo '<div class="palette-field"><span class="palette-title">版本检测与速度</span>';
    echo '<p class="muted">只在首次打开后台或刷新后台时检测一次新版（异步进行，不阻塞页面打开），切换标签页不检测、直接用缓存显示角标；升级页可手动「立即检测」。后台打开慢多半是服务器没开 OPcache：宝塔 → 软件商店 → PHP 设置 → 性能调整/扩展里开启 OPcache 后重启 PHP，页面响应会明显变快。</p></div>'; tab_panel_close();
    tab_panel_open('settings', 'member', 'site');
    echo '<div class="palette-field"><span class="palette-title">会员过期处理</span>';
    echo '<label>过期保留天数（默认 30 天）。过期后订阅马上失效、不能重置地址，但账号先保留这段时间，会员登录兑换新卡密就能续费恢复；超过保留天数还没续费，账号自动删除（卡密使用记录保留）。填 0 = 过期就删，会员没有续费机会，慎用<input type="number" name="expire_grace_days" min="0" max="3650" value="' . expire_grace_days() . '"></label>';
    echo '<p class="muted">自动删除靠有人访问时检查、宝塔计划任务触发地址、打开后台会员列表这三路触发，不用单独挂任务。</p></div>'; tab_panel_close();
    tab_panel_open('settings', 'theme', 'site');
    echo '<div class="palette-field"><span class="palette-title">主题配色（素雅双色，点选即时预览，保存后全站生效）</span><div class="palette-grid" id="paletteGrid">';
    $curPalette = theme_palette_key();
    foreach (theme_palettes() as $key => $p) {
        echo '<label class="palette-choice" data-vars="' . h(json_encode([
            '--accent' => $p[2], '--aux' => $p[3], '--accent-text' => $p[4], '--accent-dark' => $p[5],
            '--bg' => $p[6], '--sidebar' => $p[7], '--sidebar-deep' => $p[8], '--line' => $p[9],
            '--soft' => $p[10], '--on-accent' => $p[11],
        ])) . '">';
        echo '<input type="radio" name="theme_palette" value="' . $key . '"' . ($curPalette === $key ? ' checked' : '') . '>';
        echo '<span class="palette-swatches"><i style="background:' . $p[2] . '"></i><i style="background:' . $p[3] . '"></i></span>';
        echo '<span class="palette-name">' . $p[0] . ' + ' . $p[1] . ($key === 'turquoise' ? '（默认）' : '') . '</span>';
        echo '<small>' . $p[2] . ' / ' . $p[3] . '</small></label>';
    }
    echo '</div></div>'; tab_panel_close();
    echo '<button class="btn btn-primary morph" type="submit" data-tab-hide="settings:scripts">保存设置</button></form>';
    tab_panel_open('settings', 'scripts', 'site');
    echo '<div class="palette-field"><span class="palette-title">文件夹脚本（推荐，脚本不用改，后台直接上传）</span>';
    echo '<p class="muted">把正常 PHP 代理源码（如触电 itouchtv.php，未修改、能直接播放那种）在这里上传，存到 <code>data/proxy-scripts/</code>，不用登录宝塔、不用改 Nginx。频道线路地址填 <code>proxy-scripts/itouchtv.php?id=1197</code> 就行：订阅自动出签名 play 地址，验签（会员/频道/线路/时效默认 6 小时）后系统才在服务端执行脚本生成播放地址；无签名、过期、改参数一律拒绝且不执行脚本。不用改脚本、不用部署守卫和密钥。批量导入填这种地址也自动签名。只上传你信任的脚本：脚本在服务器上以网站用户权限执行。</p>';
    echo '<form method="post" enctype="multipart/form-data" class="form form-inline">' . csrf_field()
        . '<input type="hidden" name="a" value="script_upload">'
        . '<label>选择 PHP 脚本（.php，最大 2MB）<input type="file" name="script_file" accept=".php" required></label>'
        . '<label class="switch-label">同名覆盖<label class="jelly"><input type="checkbox" name="overwrite"><span></span></label></label>'
        . '<button class="btn btn-primary morph" type="submit">上传脚本</button></form>';
    $scripts = list_proxy_scripts();
    if ($scripts) {
        echo '<div class="table-wrap"><table><thead><tr><th>已上传脚本</th><th>大小</th><th>修改时间</th><th>线路地址填法</th><th>操作</th></tr></thead><tbody>';
        foreach ($scripts as $sc) {
            echo '<tr><td>' . h($sc['name']) . '</td><td>' . number_format($sc['size']) . ' 字节</td><td>' . date('Y-m-d H:i:s', $sc['mtime']) . '</td>'
                . '<td><code>proxy-scripts/' . h($sc['name']) . '?id=频道参数</code></td>'
                . '<td class="ops"><a class="btn btn-sm" href="index.php?r=script_download&name=' . urlencode($sc['name']) . '">下载备份</a> '
                . '<form method="post" class="inline" data-confirm="删除脚本「' . h($sc['name']) . '」？引用它的线路将无法播放。">' . csrf_field()
                . '<input type="hidden" name="a" value="script_delete"><input type="hidden" name="name" value="' . h($sc['name']) . '">'
                . '<button class="btn btn-sm btn-danger" type="submit">删除</button></form></td></tr>';
        }
        echo '</tbody></table></div>';
    } else {
        echo '<p class="muted">还没有上传脚本。把 itouchtv.php 这类原始脚本上传上来，清单会立即显示在这里。</p>';
    }
    $dataStatus = data_exposure_status(); // 用缓存，点「重新检测」才实测，避免每次进设置页卡几秒
    echo '<form method="post" class="inline-form">' . csrf_field()
        . '<input type="hidden" name="a" value="data_recheck">'
        . '<button class="btn btn-sm" type="submit">重新检测 data/ 直访</button></form>';
    if ($dataStatus === 'exposed') {
        echo '<p class="muted" style="color:#c0392b"><strong>警告：data/ 目录能被直接访问，数据库和脚本都可能被下载！</strong>Apache 靠 data/.htaccess 已挡；宝塔 Nginx 请在站点配置 server { } 里加 <code>location ^~ /data/ { deny all; }</code> 后重载（这是 data 的安全默认，不是为脚本单独改的），改完点上面「重新检测」。</p>';
    } elseif ($dataStatus === 'safe') {
        echo '<p class="muted" style="color:#1e7d32"><strong>data/ 直访自检：已挡住 ✓</strong>（数据库和脚本不能直接下载），不用为脚本改 Nginx。正常播放走订阅签名地址，系统是服务端执行脚本，不走网址。在线升级不覆盖 data/，脚本不会丢；备份选「数据库 + 附件」时脚本随备份一起走。</p>';
    } else {
        echo '<p class="muted">data/ 直访自检：暂时测不准。保险起见确认宝塔 Nginx 站点配置里有 <code>location ^~ /data/ { deny all; }</code>（data 的安全默认）；Apache 靠 data/.htaccess 已挡。脚本在 data/ 里，不用再为 proxy-scripts 单独改 Nginx。</p>';
    }
    echo '</div>';
    echo '<div class="palette-field"><span class="palette-title">外部脚本时效签名（脚本不在本站时用）</span>';
    echo '<p class="muted">线路打开「脚本签名」后，后台只存脚本基础地址（如 php/itouchtv.php?id=xxx）永不手动改；订阅里是签名 play 地址，播放时系统自动附加 exp+sign（与代理地址共用同一把系统签名密钥、同一有效期）跳脚本。脚本端部署三步：①下载守卫 timed-proxy-guard.php 放到代理脚本同目录；②下载密钥文件模板 timed-proxy-key.php 放同目录，把下面显示的系统签名密钥填进去；③代理脚本最开头加一行 require __DIR__ . \'/timed-proxy-guard.php\';。之后无签名、过期、改 id 等参数一律 403，不生成 CDN 地址。列表模式（?list）同样要签名，守卫里有 timed_proxy_signed_url() 给列表输出的每条地址签名。</p>';
    echo '<p><a class="btn" href="index.php?r=download_guard">下载脚本守卫 timed-proxy-guard.php</a> '
        . '<a class="btn" href="index.php?r=download_key_template">下载密钥文件模板 timed-proxy-key.php</a></p>';
    echo '<label>系统签名密钥（填到脚本同目录 timed-proxy-key.php，不要外发、不要进仓库；默认打码防截图泄露，点「显示」才露）'
        . '<input type="password" id="serverSecret" readonly value="' . h(server_secret()) . '" autocomplete="off"></label>'
        . '<p><button class="btn btn-sm" type="button" id="toggleSecret">显示密钥</button> '
        . '<button class="btn btn-sm copy-btn" type="button" data-copy="serverSecret">复制密钥</button></p>'
        . '<p class="muted">密钥一旦截图/转发泄露，立刻用下面「轮换签名密钥」换一把，并同步更新脚本端 timed-proxy-key.php。</p>';
    echo '<p class="muted">密钥文件直接访问只执行 return、不输出内容；保险起见再禁掉它：Nginx 加 location = /php/timed-proxy-key.php { deny all; }（路径换成你的脚本目录），Apache 在该目录 .htaccess 加 &lt;Files "timed-proxy-key.php"&gt;Require all denied&lt;/Files&gt;。轮换下面这把签名密钥后，脚本端 timed-proxy-key.php 要同步更新，否则脚本地址全部 403。</p></div>';
    echo '<form method="post" class="inline-form" data-confirm="轮换签名密钥后，所有已发出的代理播放地址和分片地址立即失效，会员重新拉订阅即可恢复。确定轮换？">' . csrf_field()
        . '<input type="hidden" name="a" value="rotate_server_secret">'
        . '<button class="btn btn-danger" type="submit">轮换签名密钥（旧代理地址立即全失效）</button></form>';
    echo '<p class="muted">怀疑代理地址被大量转发时轮换一次：旧地址马上全废，会员播放器重新拉订阅拿新地址，不用换订阅 token。</p>'; tab_panel_close();
    echo '</section>';
}

if ($page === 'password') {
    echo '<section class="card rise narrow"><h2>修改管理员密码</h2><form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="admin_password">';
    echo '<label>原密码<input type="password" name="old" required autocomplete="current-password"></label>';
    echo '<label>新密码<input type="password" name="new" required autocomplete="new-password"></label>';
    echo '<button class="btn btn-primary morph" type="submit">修改</button></form></section>';
}

if ($page === 'backup') {
    $bk = bk_settings();
    if (($bk['bk_token'] ?? '') === '') { $bk['bk_token'] = bin2hex(random_bytes(16)); set_setting('bk_token', $bk['bk_token']); }
    $btab = $_GET['tab'] ?? 'settings';
    if (!in_array($btab, ['settings', 'now', 'restore'], true)) $btab = 'settings';
    $bkNext = bk_next_time($bk);
    $statusText = ((int)$bk['bk_last_attempt'] ? date('Y-m-d H:i:s', (int)$bk['bk_last_attempt']) : '从未备份')
        . ($bk['bk_last_status'] === 'ok' ? '（成功）' : ($bk['bk_last_status'] === 'fail' ? '（失败）' : ''));
    echo '<div class="tabs sub-tabs" data-glider><span class="glider"></span>';
    foreach (['settings' => '备份设置', 'now' => '立即备份与记录', 'restore' => '恢复'] as $k => $label) {
        echo '<a class="tab' . ($btab === $k ? ' active' : '') . '" href="index.php?r=admin&page=backup&tab=' . $k . '">' . $label . '</a>';
    }
    echo '</div>';

    if ($btab === 'settings') {
        $secret = function (string $key, string $label) use ($bk) {
            $set = trim((string)($bk[$key] ?? '')) !== '';
            return '<label>' . h($label) . '<input type="password" name="' . $key . '" value="" autocomplete="new-password" readonly onfocus="this.removeAttribute(\'readonly\')" placeholder="'
                . ($set ? '已设置，留空不改' : '未设置') . '"></label>';
        };
        $plain = function (string $key, string $label, string $ph = '') use ($bk) {
            return '<label>' . h($label) . '<input name="' . $key . '" value="' . h($bk[$key] ?? '') . '" placeholder="' . h($ph) . '" autocomplete="off"></label>';
        };
        echo '<section class="card rise"><h2>频道列表同步到对象存储</h2>';
        echo '<p class="muted">复用下方备份的对象存储配置（R2/OSS/COS），把频道列表 txt+m3u 同步上去，频道/分类/导入变更后自动同步，固定文件名覆盖。播放器可直接订阅对象存储直链。</p>';
        if (($bk['sync_msg'] ?? '') !== '') echo '<p class="muted">' . h($bk['sync_msg']) . '</p>';
        echo '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="sync_save"><input type="hidden" name="sync_form" value="1">';
        echo '<label class="switch-label">启用自动同步<label class="jelly"><input type="checkbox" name="sync_enabled" value="1" ' . (($bk['sync_enabled'] ?? '0') === '1' ? 'checked' : '') . '><span></span></label></label>';
        echo '<label>同步路径（不带扩展名）<input name="sync_path" value="' . h($bk['sync_path'] ?? 'iptv/playlist') . '" placeholder="iptv/playlist"></label>';
        echo '<div class="row"><button class="btn btn-primary morph" type="submit">保存同步设置</button></div></form>';
        echo '<form method="post" class="inline-form">' . csrf_field() . '<input type="hidden" name="a" value="sync_now"><button class="btn" type="submit">立即同步一次</button></form></section>';
        echo '<section class="card rise"><h2>定时在线备份</h2>';
        echo '<p class="muted">状态：<strong>' . ($bk['bk_enabled'] === '1' ? '已启用' : '未启用') . '</strong>（' . h(bk_target_label($bk['bk_target'])) . '） · 上次备份：' . h($statusText)
            . ($bk['bk_enabled'] === '1' && $bkNext ? ' · 下次：' . date('Y-m-d H:i', $bkNext) : '') . '</p>';
        if ($bk['bk_last_msg'] !== '') echo '<p class="muted">' . h($bk['bk_last_msg']) . '</p>';
        echo '<form method="post" class="form" id="bkForm">' . csrf_field();
        echo '<label class="switch-label">启用定时备份（有人访问时到期自动触发，也可用下方计划任务地址）<label class="jelly"><input type="checkbox" name="bk_enabled" value="1" ' . ($bk['bk_enabled'] === '1' ? 'checked' : '') . '><span></span></label></label>';
        echo '<div class="form-grid">';
        echo '<label>备份间隔<select name="bk_interval_days">';
        foreach ([1 => '每天', 3 => '每 3 天', 7 => '每周', 30 => '每月'] as $d => $label) {
            echo '<option value="' . $d . '"' . ((int)$bk['bk_interval_days'] === $d ? ' selected' : '') . '>' . $label . '</option>';
        }
        echo '</select></label>';
        echo '<label>保留份数（本地和远程都按此清理，邮箱除外）<input type="number" name="bk_keep" min="1" max="100" value="' . h($bk['bk_keep']) . '"></label>';
        echo '<label>备份内容<select name="bk_content">'
            . '<option value="db"' . ($bk['bk_content'] === 'db' ? ' selected' : '') . '>仅数据库</option>'
            . '<option value="db_attach"' . ($bk['bk_content'] !== 'db' ? ' selected' : '') . '>数据库 + 附件（含文件夹脚本）</option></select></label>';
        echo '<label>备份目标<select name="bk_target" id="bkTarget">';
        foreach (['r2' => 'Cloudflare R2（默认）', 'oss' => '阿里云 OSS', 'cos' => '腾讯云 COS', 'mail' => '邮箱（SMTP 附件）', 'webdav' => 'WebDAV', 'local' => '仅本地'] as $k => $label) {
            echo '<option value="' . $k . '"' . ($bk['bk_target'] === $k ? ' selected' : '') . '>' . $label . '</option>';
        }
        echo '</select></label></div>';
        echo '<p class="muted">「数据库 + 附件」会把 data/proxy-scripts/ 里后台上传的 PHP 代理脚本一起打包，恢复时自动放回；只选「仅数据库」则不带脚本。备份包会清除备份密钥、触发令牌和会员订阅 token，恢复后会员订阅地址重新生成、备份配置要重填。</p>';

        echo '<div class="bk-section" data-target="r2"><h3>Cloudflare R2</h3><div class="form-grid">'
            . $plain('bk_r2_account_id', 'Account ID') . $plain('bk_r2_bucket', 'Bucket')
            . $secret('bk_r2_access_key_id', 'AccessKey ID') . $secret('bk_r2_secret', 'Secret Access Key')
            . $plain('bk_r2_prefix', '存放目录（前缀）', 'iptv-backup') . '</div></div>';
        echo '<div class="bk-section" data-target="oss"><h3>阿里云 OSS</h3><div class="form-grid">'
            . $plain('bk_oss_endpoint', 'Endpoint', 'oss-cn-hangzhou.aliyuncs.com') . $plain('bk_oss_bucket', 'Bucket')
            . $secret('bk_oss_access_key_id', 'AccessKey ID') . $secret('bk_oss_secret', 'AccessKey Secret')
            . $plain('bk_oss_prefix', '存放目录（前缀）', 'iptv-backup') . '</div></div>';
        echo '<div class="bk-section" data-target="cos"><h3>腾讯云 COS</h3><div class="form-grid">'
            . $plain('bk_cos_region', 'Region', 'ap-guangzhou') . $plain('bk_cos_bucket', 'Bucket（带 APPID）')
            . $secret('bk_cos_secret_id', 'SecretId') . $secret('bk_cos_secret_key', 'SecretKey')
            . $plain('bk_cos_prefix', '存放目录（前缀）', 'iptv-backup') . '</div></div>';
        echo '<div class="bk-section" data-target="mail"><h3>邮箱（SMTP）</h3><div class="form-grid">'
            . $plain('bk_mail_host', 'SMTP 服务器', 'smtp.qq.com')
            . '<label>端口<input type="number" name="bk_mail_port" value="' . h($bk['bk_mail_port']) . '"></label>'
            . '<label>加密方式<select name="bk_mail_encrypt">'
            . '<option value="ssl"' . ($bk['bk_mail_encrypt'] === 'ssl' ? ' selected' : '') . '>SSL（465）</option>'
            . '<option value="tls"' . ($bk['bk_mail_encrypt'] === 'tls' ? ' selected' : '') . '>STARTTLS（587）</option>'
            . '<option value="none"' . ($bk['bk_mail_encrypt'] === 'none' ? ' selected' : '') . '>不加密</option></select></label>'
            . $plain('bk_mail_user', '邮箱账号') . $secret('bk_mail_pass', '授权码/密码')
            . $plain('bk_mail_from', '发件人（留空用账号）') . $plain('bk_mail_to', '收件人（多个用逗号隔开）')
            . '</div><p class="muted">邮箱备份没法自动清理旧邮件，记得定期删。数据库大了附件可能超邮箱上限。</p></div>';
        echo '<div class="bk-section" data-target="webdav"><h3>WebDAV</h3><div class="form-grid">'
            . $plain('bk_dav_url', 'WebDAV 地址', 'https://dav.example.com/dav/')
            . $plain('bk_dav_user', '账号') . $secret('bk_dav_pass', '密码/应用密码')
            . $plain('bk_dav_dir', '存放目录', 'iptv-backup') . '</div></div>';
        echo '<div class="bk-section" data-target="local"><p class="muted">只在服务器本地 data/backups/ 留一份，按保留份数清理。服务器硬盘坏了备份也没了，建议至少再配一个远程目标。</p></div>';

        echo '<div class="preset-row"><button class="btn btn-primary morph" type="submit" name="a" value="bk_save">保存设置</button>'
            . '<button class="btn" type="submit" name="a" value="bk_test">测试连接</button>'
            . '<button class="btn" type="submit" name="a" value="bk_now">立即备份</button></div>';
        echo '<p class="muted">密钥不会回显，留空就是不改。「测试连接」用当前填写的内容测，不保存；「立即备份」先保存设置再备份。</p>';
        echo '</form></section>';

        $trigger = bk_trigger_url($bk);
        echo '<section class="card rise"><h2>计划任务触发地址</h2>'
            . '<p class="muted">没人访问时伪定时不会跑。想准时备份，在宝塔「计划任务」里加一个每天执行的 Shell 脚本，内容填下面这行（到期才真正备份，没到期直接返回）：</p>'
            . '<label class="sub-label">触发地址</label><div class="copy-row"><input readonly value="' . h($trigger) . '" id="bkTrigger"><button class="btn copy-btn" data-copy="bkTrigger" type="button">复制</button></div>'
            . '<label class="sub-label">宝塔计划任务命令</label><div class="copy-row"><input readonly value="curl -s &quot;' . h($trigger) . '&quot;" id="bkCronCmd"><button class="btn copy-btn" data-copy="bkCronCmd" type="button">复制</button></div>'
            . '<form method="post" class="inline-form" data-confirm="重置后旧触发地址立即失效，宝塔计划任务里要换新地址。确定重置？">' . csrf_field()
            . '<input type="hidden" name="a" value="bk_reset_token"><button class="btn btn-danger" type="submit">重置触发令牌</button></form></section>';
    }

    if ($btab === 'now') {
        echo '<section class="card rise"><h2>立即备份</h2>'
            . '<p class="muted">目标：' . h(bk_target_label($bk['bk_target'])) . ' · 内容：' . ($bk['bk_content'] === 'db' ? '仅数据库' : '数据库 + 附件（含文件夹脚本）')
            . ' · 保留 ' . (int)$bk['bk_keep'] . ' 份 · 上次：' . h($statusText) . '</p>';
        if ($bk['bk_last_msg'] !== '') echo '<p class="muted">' . h($bk['bk_last_msg']) . '</p>';
        echo '<form method="post">' . csrf_field() . '<input type="hidden" name="a" value="bk_now"><button class="btn btn-primary morph" type="submit">立即备份一次</button></form>'
            . '<p class="muted">本地副本始终留一份在 data/backups/，远程上传失败也会保留本地副本。</p></section>';
        $locals = bk_local_backups();
        echo '<section class="card rise"><h2>本地备份（' . count($locals) . '）</h2>';
        if (!$locals) echo '<p class="muted">还没有本地备份。</p>';
        else {
            echo '<div class="table-wrap"><table><thead><tr><th>文件名</th><th>大小</th><th>时间</th><th>操作</th></tr></thead><tbody>';
            foreach ($locals as $f) {
                echo '<tr><td class="mono">' . h($f['name']) . '</td><td>' . number_format($f['size'] / 1024, 1) . ' KB</td><td>' . date('Y-m-d H:i:s', $f['mtime']) . '</td>'
                    . '<td class="ops"><a class="btn btn-sm" href="index.php?r=backup_download&name=' . urlencode($f['name']) . '">下载</a>'
                    . '<a class="btn btn-sm" href="index.php?r=admin&page=backup&tab=restore">去恢复</a></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';
        $logFile = dirname(db_path()) . '/backup.log';
        $logTail = is_file($logFile) ? array_slice(array_filter(array_map('trim', file($logFile) ?: [])), -20) : [];
        echo '<section class="card rise"><h2>备份记录</h2>';
        if (!$logTail) echo '<p class="muted">暂无记录。</p>';
        else echo '<pre class="log-box">' . h(implode("\n", array_reverse($logTail))) . '</pre>';
        echo '</section>';
    }

    if ($btab === 'restore') {
        echo '<section class="card rise"><h2>恢复备份</h2>'
            . '<p class="muted">恢复会用备份包里的数据库覆盖当前数据（频道、会员、卡密、设置全部回到备份时）。恢复前会自动把当前数据库备份到 data/backups/，恢复错了还能找回来。备份包里没有会员订阅 token 和备份密钥，恢复后会员要重新复制订阅地址，备份设置要重填。</p>'
            . '<form method="post" enctype="multipart/form-data" class="form" data-confirm="确定用这个备份包恢复？当前数据会被覆盖（恢复前会自动备份当前库）。">' . csrf_field()
            . '<input type="hidden" name="a" value="bk_restore_upload">'
            . '<label>上传备份 zip<input type="file" name="restore_file" accept=".zip,application/zip" required></label>'
            . '<button class="btn btn-danger" type="submit">上传并恢复</button></form></section>';
        $locals = bk_local_backups();
        echo '<section class="card rise"><h2>从本地备份恢复</h2>';
        if (!$locals) echo '<p class="muted">本地还没有备份，先去「立即备份与记录」备一份。</p>';
        else {
            echo '<div class="table-wrap"><table><thead><tr><th>文件名</th><th>大小</th><th>时间</th><th>操作</th></tr></thead><tbody>';
            foreach ($locals as $f) {
                echo '<tr><td class="mono">' . h($f['name']) . '</td><td>' . number_format($f['size'] / 1024, 1) . ' KB</td><td>' . date('Y-m-d H:i:s', $f['mtime']) . '</td>'
                    . '<td class="ops"><form method="post" class="inline" data-confirm="确定恢复到 ' . h($f['name']) . '？当前数据会被覆盖（恢复前会自动备份当前库）。">' . csrf_field()
                    . '<input type="hidden" name="a" value="bk_restore_local"><input type="hidden" name="local_name" value="' . h($f['name']) . '">'
                    . '<button class="btn btn-sm btn-danger" type="submit">恢复这份</button></form></td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';
    }
}

if ($page === 'upgrade') {
    $upEntries = up_log_entries();
    $upLatest = $upEntries[0] ?? null;
    echo '<section class="card rise"><h2>在线升级</h2><ol class="timeline">'
        . '<li><span class="tl-dot"></span><div><strong>当前版本 v' . APP_VERSION . '</strong><p>'
        . ($updateInfo ? '发现新版本 v' . h($updateInfo['version']) . ($updateInfo['notes'] ? '：' . h($updateInfo['notes']) : '') : '已是最新版本（首次打开/刷新后台时检测一次，切页不检测）')
        . '</p></div></li>'
        . '<li><span class="tl-dot"></span><div><strong>最近升级记录</strong><p>'
        . ($upLatest
            ? '<span class="up-badge up-' . $upLatest['kind'] . '">' . $upLatest['label'] . '</span> '
              . h($upLatest['time']) . ' ' . h(mb_strlen($upLatest['text']) > 60 ? mb_substr($upLatest['text'], 0, 60) . '…' : $upLatest['text'])
              . '（共 ' . count($upEntries) . ' 条，详情见下方「升级记录」TAB）'
            : '暂无升级记录，升级后日志写入 data/upgrade.log')
        . '</p></div></li></ol>';
    if (!class_exists('ZipArchive')) {
        echo '<p class="status-bad">服务器 PHP 未开启 zip 扩展，无法在线升级。请在宝塔 PHP 设置里安装 zip 扩展，或手动上传覆盖（别覆盖 data/）。</p>';
    } else {
        echo '<p class="muted">升级只覆盖程序文件，不动 data/ 里的数据库和备份。升级前自动把旧程序备份到 data/backups/，出问题可手动还原。手动确认才升级，不会自动升。</p>';
        page_tabs('upgrade', ['remote' => '远程升级', 'upload' => '上传升级包', 'local' => '本地文件', 'log' => '升级记录'], 'remote');
        tab_panel_open('upgrade', 'remote', 'remote');
        echo '<h3>远程升级</h3>';
        if ($updateInfo) {
            echo '<form method="post" data-confirm="确定升级到 v' . h($updateInfo['version']) . '？旧程序会自动备份。">' . csrf_field()
                . '<input type="hidden" name="a" value="upgrade_remote">'
                . '<button class="btn btn-primary morph" type="submit">升级到 v' . h($updateInfo['version']) . '</button></form>';
        } else {
            echo '<form method="post">' . csrf_field()
                . '<input type="hidden" name="a" value="upgrade_check">'
                . '<button class="btn" type="submit">立即检测新版</button></form>';
        }
        tab_panel_close(); tab_panel_open('upgrade', 'upload', 'remote');
        echo '<h3>上传升级包</h3><form method="post" enctype="multipart/form-data" class="form" data-confirm="确定用这个压缩包升级？旧程序会自动备份。">' . csrf_field()
            . '<label>新版 zip（根目录含 index.php，或只含一个源码文件夹）<input type="file" name="upgrade_file" accept=".zip,application/zip" required></label>'
            . '<input type="hidden" name="a" value="upgrade_upload"><button class="btn" type="submit">上传并升级</button></form>';
        tab_panel_close(); tab_panel_open('upgrade', 'local', 'remote');
        echo '<h3>从服务器本地文件升级</h3><p class="muted">浏览器上传被防火墙拦截时用：先用宝塔文件管理把新版 zip 传到站点根目录或 data/，再填文件名。</p>'
            . '<form method="post" class="form form-inline" data-confirm="确定用服务器上的这个压缩包升级？旧程序会自动备份。">' . csrf_field()
            . '<label>zip 文件名<input name="local_file" required placeholder="如 iptv-manager-v1.1.2.zip"></label>'
            . '<input type="hidden" name="a" value="upgrade_local"><button class="btn" type="submit">从本地文件升级</button></form>';
        tab_panel_close(); tab_panel_open('upgrade', 'log', 'remote');
        echo '<h3>升级记录</h3>';
        if (!$upEntries) {
            echo '<p class="muted">暂无升级记录，升级后日志写入 data/upgrade.log。</p>';
        } else {
            // 每条一行：时间 + 结果徽标 + 说明；长 URL 截断显示、悬停看全
            $renderEntry = static function (array $e): string {
                $text = preg_replace_callback('#https?://[^\s）)]+#', static function (array $m): string {
                    return '<span class="up-url" title="' . h($m[0]) . '">' . h($m[0]) . '</span>';
                }, h($e['text']));
                return '<li class="up-log-row"><span class="up-log-time">' . h($e['time']) . '</span>'
                    . '<span class="up-badge up-' . $e['kind'] . '">' . $e['label'] . '</span>'
                    . '<span class="up-log-text">' . $text . '</span></li>';
            };
            echo '<ul class="up-log">' . implode('', array_map($renderEntry, array_slice($upEntries, 0, 20))) . '</ul>';
            if (count($upEntries) > 20) {
                echo '<details class="up-log-more"><summary>展开全部（还有 ' . (count($upEntries) - 20) . ' 条）</summary>'
                    . '<ul class="up-log">' . implode('', array_map($renderEntry, array_slice($upEntries, 20))) . '</ul></details>';
            }
            echo '<form method="post" data-confirm="确定清空全部升级记录？日志文件会被删除，不影响程序和数据。">' . csrf_field()
                . '<input type="hidden" name="a" value="upgrade_log_clear">'
                . '<button class="btn btn-sm btn-danger" type="submit">清空记录</button></form>';
        }
        tab_panel_close();
    }
    echo '</section>';
}

if ($page === 'fingerprint') {
    $fpEarly = $_SESSION['fp_result'] ?? null;
    if ($fpEarly !== null) page_tabs('fingerprint', ['query' => '粘贴比对', 'result' => '比对结果'], 'result', true);
    if ($fpEarly !== null) tab_panel_open('fingerprint', 'query', 'result');
    echo '<section class="card rise"><h2>泄露溯源</h2>';
    echo '<p class="muted">发现订阅被转发到外面时，把泄露的订阅内容（txt 或 m3u 全文）粘贴进来。系统先看 m3u 里的会员标识行，再按每个会员专属的频道顺序比对，匹配率最高的那个就是泄露源。查到后去会员管理禁用他，或重置他的订阅地址。</p>';
    echo '<form method="post" class="form">' . csrf_field() . '<input type="hidden" name="a" value="fingerprint_query">';
    echo '<label>泄露的订阅内容<textarea name="text" rows="12" required placeholder="把泄露的 txt / m3u 订阅全文粘贴到这里"></textarea></label>';
    echo '<button class="btn btn-primary morph" type="submit">开始比对</button></form></section>';
    if ($fpEarly !== null) { tab_panel_close(); tab_panel_open('fingerprint', 'result', 'result'); }
    $fp = $_SESSION['fp_result'] ?? null;
    if ($fp !== null) {
        unset($_SESSION['fp_result']);
        echo '<section class="card rise"><h2>比对结果</h2>';
        if (!empty($fp['code_member'])) {
            echo '<p class="status-bad">标识行直接指向会员：' . h($fp['code_member']['username']) . '（ID ' . (int)$fp['code_member']['id'] . '）</p>';
        }
        if (($fp['names'] ?? 0) < 2) {
            echo '<p class="muted">没解析出频道顺序（只解析到 ' . (int)($fp['names'] ?? 0) . ' 个频道名），粘贴完整订阅再试。</p>';
        } elseif (!empty($fp['ranking'])) {
            echo '<div class="table-wrap"><table><thead><tr><th>会员</th><th>顺序匹配率</th><th>匹配频道</th><th>操作</th></tr></thead><tbody>';
            foreach ($fp['ranking'] as $row) {
                echo '<tr><td>' . h($row['username']) . '（ID ' . (int)$row['id'] . '）</td>';
                echo '<td>' . ((int)$row['pct'] >= 90 ? '<span class="status-bad">' . (int)$row['pct'] . '%</span>' : (int)$row['pct'] . '%') . '</td>';
                echo '<td>' . (int)$row['match'] . ' / ' . (int)$row['total'] . '</td>';
                echo '<td class="ops"><a class="btn btn-sm" href="index.php?r=admin&page=members&q=' . urlencode($row['username']) . '">去处理</a></td></tr>';
            }
            echo '</tbody></table></div><p class="muted">匹配率 100% 基本就是他；频道增删过的话匹配率会降一些，但最高那个仍然最可疑。</p>';
        }
        echo '</section>';
    }
    if ($fpEarly !== null) tab_panel_close();
}
