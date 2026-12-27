// IPTV 管理系统 v1.1.2 前端：流体高亮、形变提交、长按删除、复制、toast
(function () {
  // toast 自动消失
  var toast = document.getElementById('toast');
  // 错误提示不自动消失（升级失败原因要看得清），点一下关闭；成功提示 3.6 秒后消失
  if (toast && toast.classList.contains('toast-err')) {
    toast.title = '点击关闭';
    toast.addEventListener('click', function () { toast.remove(); });
  } else if (toast) setTimeout(function () { toast.style.opacity = '0'; setTimeout(function () { toast.remove(); }, 350); }, 3600);

  // 流体高亮（rect 定位，hover 跟随，离开回 active）
  function glider(container, itemSel) {
    if (!container) return;
    var g = container.querySelector('.glider');
    if (!g) return;
    var items = Array.prototype.slice.call(container.querySelectorAll(itemSel));
    function move(el) {
      if (!el) { g.style.opacity = '0'; return; }
      var cr = container.getBoundingClientRect(), r = el.getBoundingClientRect();
      g.style.width = r.width + 'px';
      g.style.height = r.height + 'px';
      g.style.transform = 'translate(' + (r.left - cr.left) + 'px,' + (r.top - cr.top) + 'px)';
      g.style.opacity = '1';
    }
    function active() { return container.querySelector(itemSel + '.active'); }
    container.classList.add('has-glider');
    requestAnimationFrame(function () { move(active()); });
    items.forEach(function (el) {
      el.addEventListener('mouseenter', function () { move(el); container.classList.toggle('glider-away', el !== active()); });
      el.addEventListener('focus', function () { move(el); });
    });
    container.addEventListener('mouseleave', function () { move(active()); container.classList.remove('glider-away'); });
    window.addEventListener('resize', function () { move(active()); });
  }
  glider(document.getElementById('sideNav'), '.nav-item');
  glider(document.getElementById('loginTabs'), '.tab');

  // 侧栏收起（桌面收起 / 手机抽屉）
  var btn = document.getElementById('collapseBtn');
  if (btn) btn.addEventListener('click', function () {
    if (window.innerWidth <= 820) document.body.classList.toggle('sb-open');
    else document.body.classList.toggle('sb-collapsed');
    setTimeout(function () { window.dispatchEvent(new Event('resize')); }, 320);
  });
  var backdrop = document.getElementById('sbBackdrop');
  if (backdrop) backdrop.addEventListener('click', function () { document.body.classList.remove('sb-open'); });

  // 形变提交：点击后按钮变「处理中…」防重复提交
  document.querySelectorAll('form').forEach(function (f) {
    f.addEventListener('submit', function (e) {
      var confirmText = f.getAttribute('data-confirm');
      if (confirmText && !window.confirm(confirmText)) { e.preventDefault(); return; }
      var b = (e.submitter && e.submitter.classList.contains('morph')) ? e.submitter : null;
      if (b && !b.disabled) {
        // 关键：带 name/value 的提交按钮一旦 disabled，浏览器就不会把它的值放进 POST
        // （升级按钮的 a=upgrade_remote 就是这样丢的，点了闪回无提示）。
        // 禁用前先塞一个同名 hidden 字段把动作值保住。
        if (b.name && !f.querySelector('input[type="hidden"][name="' + b.name + '"]')) {
          var hid = document.createElement('input');
          hid.type = 'hidden'; hid.name = b.name; hid.value = b.value;
          f.appendChild(hid);
        }
        b.dataset.label = b.textContent; b.textContent = '处理中…'; b.disabled = true;
      }
    });
  });

  // 复制
  function copyText(text, el) {
    function done() { if (el) { var old = el.textContent; el.textContent = '已复制 ✓'; setTimeout(function () { el.textContent = old; }, 1600); } }
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () { fallback(); });
    else fallback();
    function fallback() {
      var ta = document.createElement('textarea'); ta.value = text; document.body.appendChild(ta);
      ta.select(); try { document.execCommand('copy'); } catch (e) {} ta.remove(); done();
    }
  }
  document.querySelectorAll('.copy-btn').forEach(function (b) {
    b.addEventListener('click', function () {
      var input = document.getElementById(b.dataset.copy);
      if (input) copyText(input.value, b);
    });
  });
  document.querySelectorAll('.copy-text').forEach(function (b) {
    b.addEventListener('click', function () { copyText(b.dataset.text, b); });
  });

  // 系统签名密钥默认打码，点显示才露（防截图泄露）
  var toggleSecret = document.getElementById('toggleSecret');
  if (toggleSecret) toggleSecret.addEventListener('click', function () {
    var input = document.getElementById('serverSecret');
    if (!input) return;
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    toggleSecret.textContent = show ? '隐藏密钥' : '显示密钥';
    if (show) input.select();
  });

  // UA 预设一键填
  document.querySelectorAll('.preset-ua').forEach(function (b) {
    b.addEventListener('click', function () {
      var input = document.getElementById('globalUa');
      if (input) { input.value = b.dataset.ua; input.focus(); }
    });
  });

  // 频道全选
  var checkAll = document.getElementById('checkAll');
  if (checkAll) checkAll.addEventListener('change', function () {
    document.querySelectorAll('.row-check').forEach(function (c) { c.checked = checkAll.checked; });
  });

  // 频道启用开关（果冻开关即时提交）
  document.querySelectorAll('[data-toggle-channel]').forEach(function (sw) {
    sw.addEventListener('change', function () {
      var f = document.getElementById('chActionForm');
      document.getElementById('chActionA').value = 'ch_toggle';
      document.getElementById('chActionId').value = sw.dataset.toggleChannel;
      f.submit();
    });
  });

  // 长按确认删除（按满 0.9 秒执行，松手取消）
  document.querySelectorAll('.hold-btn').forEach(function (b) {
    var fill = document.createElement('span'); fill.className = 'hold-fill'; b.appendChild(fill);
    var timer = null, start = 0, raf = null;
    function cancel() {
      if (timer) clearTimeout(timer); if (raf) cancelAnimationFrame(raf);
      timer = null; fill.style.transform = 'scaleX(0)';
    }
    function tick() {
      var p = Math.min(1, (Date.now() - start) / 900);
      fill.style.transform = 'scaleX(' + p + ')';
      if (p < 1) raf = requestAnimationFrame(tick);
    }
    function begin(e) {
      e.preventDefault(); start = Date.now(); tick();
      timer = setTimeout(function () {
        cancel();
        var f = document.getElementById('chActionForm');
        document.getElementById('chActionA').value = b.dataset.holdAction;
        document.getElementById('chActionId').value = b.dataset.holdId;
        f.submit();
      }, 900);
    }
    b.addEventListener('pointerdown', begin);
    ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (ev) { b.addEventListener(ev, cancel); });
  });
})();
// v1.1.0：备份页 TAB 流体高亮 + 备份目标分区切换
(function () {
  document.querySelectorAll('[data-glider]').forEach(function (c) {
    var g = c.querySelector('.glider'); if (!g) return;
    var items = Array.prototype.slice.call(c.querySelectorAll('.tab'));
    function move(el) {
      if (!el) { g.style.opacity = '0'; return; }
      var cr = c.getBoundingClientRect(), r = el.getBoundingClientRect();
      g.style.width = r.width + 'px'; g.style.height = r.height + 'px';
      g.style.transform = 'translate(' + (r.left - cr.left) + 'px,' + (r.top - cr.top) + 'px)';
      g.style.opacity = '1';
    }
    function active() { return c.querySelector('.tab.active'); }
    c.classList.add('has-glider');
    requestAnimationFrame(function () { move(active()); });
    items.forEach(function (el) {
      el.addEventListener('mouseenter', function () { move(el); });
      el.addEventListener('focus', function () { move(el); });
    });
    c.addEventListener('mouseleave', function () { move(active()); });
    window.addEventListener('resize', function () { move(active()); });
  });
  var target = document.getElementById('bkTarget');
  if (target) {
    var show = function () {
      document.querySelectorAll('.bk-section').forEach(function (s) {
        s.style.display = s.dataset.target === target.value ? '' : 'none';
      });
    };
    target.addEventListener('change', show); show();
  }
})();

// v1.1.1：主题配色点选即时预览（保存后才落库全站生效）
(function () {
  document.querySelectorAll('.palette-choice input[name="theme_palette"]').forEach(function (radio) {
    radio.addEventListener('change', function () {
      var vars = JSON.parse(radio.closest('.palette-choice').dataset.vars);
      Object.keys(vars).forEach(function (k) { document.documentElement.style.setProperty(k, vars[k]); });
    });
  });
})();

// v1.1.2：登录页标签切换（登录/注册/管理员，无 JS 时走链接跳转）
(function () {
  var tabs = document.querySelectorAll('[data-auth-tab]');
  if (!tabs.length) return;
  function show(name) {
    document.querySelectorAll('[data-auth-panel]').forEach(function (p) {
      var on = p.dataset.authPanel === name;
      p.hidden = !on;
      p.classList.toggle('on', on);
    });
    document.querySelectorAll('#loginTabs .tab').forEach(function (t) {
      t.classList.toggle('active', t.dataset.authTab === name);
    });
    document.querySelectorAll('.auth-admin-link a').forEach(function (a) {
      a.hidden = name === 'admin' ? a.dataset.authTab === 'admin' : a.dataset.authTab !== 'admin';
    });
    window.dispatchEvent(new Event('resize')); // 让流体高亮滑到新标签
  }
  tabs.forEach(function (t) {
    t.addEventListener('click', function (e) {
      e.preventDefault();
      show(t.dataset.authTab);
      history.replaceState(null, '', t.getAttribute('href'));
    });
  });
})();

// v1.3.2：频道测试按钮（服务器测直连源 + 代理链路，结果显示在列表上方）
(function () {
  var box = document.getElementById('chTestResult');
  if (!box) return;
  function line(label, r) {
    if (!r) return '';
    if (r.ok) {
      return label + '：✓ 连通 HTTP ' + r.status + '，' + r.ms + 'ms'
        + (r.redirects ? '，重定向 ' + r.redirects + ' 次' : '')
        + (r.is_playlist ? '，播放列表（' + r.segments + ' 条分片/子列表' + (r.rewritten ? '，重写签名地址 ' + r.rewritten + ' 条' : '') + '）' : '，直播流（' + (r.content_type || '未知类型') + '）')
        + (r.tls_fallback ? '，证书降级后连通' : '') + (r.retried ? '，重试后连通' : '');
    }
    return label + '：✗ ' + r.error_msg + '（' + r.ms + 'ms）';
  }
  document.querySelectorAll('[data-ch-test]').forEach(function (b) {
    b.addEventListener('click', function () {
      var old = b.textContent;
      b.disabled = true; b.textContent = '测试中…';
      box.classList.remove('hidden');
      box.textContent = '正在从服务器测试「' + b.dataset.chName + '」，慢源可能要等几十秒…';
      var csrf = document.querySelector('#chActionForm input[name="_csrf"]');
      var fd = new FormData();
      fd.append('a', 'ch_test'); fd.append('id', b.dataset.chTest);
      if (b.dataset.lineTest) fd.append('line_id', b.dataset.lineTest);
      if (csrf) fd.append('_csrf', csrf.value);
      fetch('index.php?r=admin&page=channels', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok) { box.textContent = '测试失败：' + (d.msg || '未知错误'); return; }
          var modeText = { follow: '跟随分类/全局', proxy: '强制代理', redirect: '强制跳转', direct: '强制直连' }[d.mode] || d.mode;
          box.textContent = '频道「' + d.name + '」保护模式：' + modeText + '（当前订阅' + (d.use_proxy ? '走代理' : '直连') + '）\n'
            + line('直连源（服务器视角）', d.direct) + '\n'
            + line('代理链路（抓取+重写）', d.proxy)
            + (d.advice ? '\n建议：' + d.advice : '');
        })
        .catch(function () { box.textContent = '测试请求失败，请刷新页面重试'; })
        .finally(function () { b.disabled = false; b.textContent = old; });
    });
  });
})();

// v1.3.7：版本检测只在首次打开后台或刷新时异步跑一次，切页不检测（用 session 缓存角标）
(function () {
  var root = document.getElementById('adminRoot');
  if (!root) return;
  var nav = (performance.getEntriesByType && performance.getEntriesByType('navigation')[0]) || null;
  var isReload = nav ? nav.type === 'reload' : (performance.navigation && performance.navigation.type === 1);
  var firstOpen = root.dataset.updateChecked !== '1';
  if (!isReload && !firstOpen) return;
  fetch('index.php?r=update_check', { credentials: 'same-origin' })
    .then(function (r) { return r.json(); })
    .then(function (d) {
      if (!d || !d.update) return;
      var badge = document.getElementById('updateBadge');
      if (badge) { badge.textContent = 'v' + d.update.version; badge.hidden = false; }
      var banner = document.getElementById('updateBanner');
      if (banner && banner.hidden) {
        banner.innerHTML = '发现新版本 v' + d.update.version + '（当前 v' + d.current + '）'
          + (d.update.notes ? '：' + d.update.notes.replace(/</g, '&lt;') : '')
          + ' <a href="index.php?r=admin&page=upgrade">去升级 →</a>';
        banner.hidden = false;
      }
    })
    .catch(function () { /* 检测失败不打扰后台使用 */ });
})();

// v1.3.7：频道线路编辑器（添加/删除线路行，提交前重排启用开关下标）
(function () {
  var list = document.getElementById('linesList');
  if (!list) return;
  function renumber() {
    list.querySelectorAll('.line-row').forEach(function (row, i) {
      var legend = row.querySelector('legend');
      if (legend) legend.textContent = '线路 ' + (i + 1);
      var sw = row.querySelector('input[type="checkbox"][name^="line_enabled"]');
      if (sw) sw.name = 'line_enabled[' + i + ']';
      var ss = row.querySelector('input[type="checkbox"][name^="line_script_sign"]');
      if (ss) ss.name = 'line_script_sign[' + i + ']';
    });
  }
  var addBtn = document.getElementById('addLineBtn');
  if (addBtn) addBtn.addEventListener('click', function () {
    var rows = list.querySelectorAll('.line-row');
    var clone = rows[rows.length - 1].cloneNode(true);
    clone.querySelectorAll('input').forEach(function (inp) {
      if (inp.type === 'checkbox') inp.checked = inp.name.indexOf('line_enabled') === 0; // 新线路默认启用、脚本签名默认关
      else if (inp.name === 'line_id[]') inp.value = '0';
      else if (inp.name === 'line_sort[]') inp.value = String(rows.length * 10);
      else inp.value = '';
    });
    clone.querySelectorAll('select').forEach(function (sel) { sel.selectedIndex = 0; });
    var testBtn = clone.querySelector('[data-line-test]');
    if (testBtn) testBtn.remove();
    list.appendChild(clone);
    renumber();
    var urlInput = clone.querySelector('input[name="line_url[]"]');
    if (urlInput) urlInput.focus();
  });
  list.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-remove-line]');
    if (!btn) return;
    var rows = list.querySelectorAll('.line-row');
    if (rows.length <= 1) { alert('至少保留一条线路'); return; }
    btn.closest('.line-row').remove();
    renumber();
  });
  var form = list.closest('form');
  if (form) form.addEventListener('submit', renumber);
})();

// v1.3.9：后台多功能区 TAB 切换（流体高亮 rect 定位 + hash 记住当前 TAB）
(function () {
  document.querySelectorAll('[data-page-tabs]').forEach(function (bar) {
    var group = bar.dataset.pageTabs;
    var tabs = Array.prototype.slice.call(bar.querySelectorAll('.tab'));
    var panels = Array.prototype.slice.call(document.querySelectorAll('[data-tab-group="' + group + '"]'));
    var glider = bar.querySelector('.glider');
    function move(el) {
      if (!glider || !el) return;
      var cr = bar.getBoundingClientRect(), r = el.getBoundingClientRect();
      glider.style.width = r.width + 'px';
      glider.style.height = r.height + 'px';
      glider.style.transform = 'translate(' + (r.left - cr.left + bar.scrollLeft) + 'px,' + (r.top - cr.top) + 'px)';
      glider.style.opacity = '1';
    }
    function activeTab() { return bar.querySelector('.tab.active'); }
    function show(key, pushHash) {
      if (!tabs.some(function (t) { return t.dataset.tab === key; })) key = bar.dataset.defaultTab;
      tabs.forEach(function (t) { t.classList.toggle('active', t.dataset.tab === key); });
      panels.forEach(function (p) { p.classList.toggle('on', p.dataset.tabPanel === key); });
      document.querySelectorAll('[data-tab-field="' + group + '"]').forEach(function (f) { f.value = key; });
      document.querySelectorAll('[data-tab-hide^="' + group + ':"]').forEach(function (el) {
        el.style.display = (el.dataset.tabHide === group + ':' + key) ? 'none' : '';
      });
      if (pushHash) history.replaceState(null, '', '#' + key);
      requestAnimationFrame(function () { move(activeTab()); });
    }
    bar.classList.add('has-glider');
    tabs.forEach(function (t) {
      t.addEventListener('click', function () { show(t.dataset.tab, true); });
      t.addEventListener('mouseenter', function () { move(t); bar.classList.toggle('glider-away', t !== activeTab()); });
      t.addEventListener('focus', function () { move(t); });
    });
    bar.addEventListener('mouseleave', function () { move(activeTab()); bar.classList.remove('glider-away'); });
    bar.addEventListener('scroll', function () { move(activeTab()); });
    window.addEventListener('resize', function () { move(activeTab()); });
    document.querySelectorAll('[data-tab-go]').forEach(function (b) {
      b.addEventListener('click', function (e) {
        var parts = b.dataset.tabGo.split(':');
        if (parts[0] !== group) return;
        e.preventDefault();
        show(parts[1], true);
        window.scrollTo({ top: 0, behavior: 'smooth' });
      });
    });
    var hash = (location.hash || '').replace('#', '');
    // 编辑状态服务端强制 TAB，不被旧 hash 盖掉；其余刷新按 hash 恢复
    show(bar.dataset.forceTab ? bar.dataset.defaultTab : (hash || bar.dataset.defaultTab), false);
  });
  var hl = document.querySelector('tr.row-hl');
  if (hl) setTimeout(function () { hl.scrollIntoView({ block: 'center', behavior: 'smooth' }); }, 150);
})();

// v1.3.10：操作列下拉菜单（Popover，fixed 定位避开表格横滑裁剪）
(function () {
  var openPop = null, openBtn = null, openHome = null;
  function close() {
    if (openPop) { openPop.hidden = true; if (openHome) openHome.appendChild(openPop); }
    openHome = null;
    if (openBtn) openBtn.setAttribute('aria-expanded', 'false');
    openPop = null; openBtn = null;
  }
  function place(btn, pop) {
    var r = btn.getBoundingClientRect();
    pop.hidden = false;
    var pw = pop.offsetWidth, ph = pop.offsetHeight;
    var left = Math.min(r.right - pw, window.innerWidth - pw - 8);
    left = Math.max(8, left);
    var top = r.bottom + 6;
    if (top + ph > window.innerHeight - 8) top = Math.max(8, r.top - ph - 6);
    pop.style.left = left + 'px';
    pop.style.top = top + 'px';
  }
  document.querySelectorAll('.ops-menu').forEach(function (menu) {
    var btn = menu.querySelector('.ops-toggle');
    var pop = menu.querySelector('.ops-pop');
    if (!btn || !pop) return;
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      if (openPop === pop) { close(); return; }
      close();
      openPop = pop; openBtn = btn; openHome = menu;
      document.body.appendChild(pop); // 挂到 body，避免祖先动画 transform 带偏 fixed 定位
      btn.setAttribute('aria-expanded', 'true');
      place(btn, pop);
    });
    pop.addEventListener('click', function (e) { e.stopPropagation(); });
  });
  document.addEventListener('click', close);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
  window.addEventListener('resize', function () { if (openPop && openBtn) place(openBtn, openPop); });
  window.addEventListener('scroll', function () { if (openPop && openBtn) place(openBtn, openPop); }, true);
})();
