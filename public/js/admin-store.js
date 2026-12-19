(function() {
  "use strict";

  var root = document.querySelector('.admin-store-page');
  if (!root) return;
  var CSRF = root.dataset.csrf;
  var content = document.getElementById('storeContent');
  var msg = document.getElementById("storeMsg");

  // ========== Toast 通知 ==========
  function showToast(text, type) {
    if (typeof window.pafishToast === "function") {
      window.pafishToast(text, type || "success");
      return;
    }
    if (msg) {
      msg.textContent = text;
      msg.className = "admin-backup-msg " + (type === "error" ? "admin-backup-msg-error" : "admin-backup-msg-ok");
      msg.hidden = false;
      setTimeout(function() { msg.hidden = true; }, 5000);
    }
  }

  // ========== 持久化消息 ==========
  function persistMsg(text, isError) {
    try {
      sessionStorage.setItem("storeMsg", JSON.stringify({ t: text, e: isError ? 1 : 0 }));
    } catch (e) {}
  }

  try {
    var saved = sessionStorage.getItem("storeMsg");
    if (saved) {
      sessionStorage.removeItem("storeMsg");
      var m = JSON.parse(saved);
      showToast(m.t, m.e ? "error" : "success");
    }
  } catch (e) {}

  // ========== HTTP 工具 ==========
  function post(url, fd) {
    return fetch(url, {
      method: "POST",
      body: fd,
      headers: { "X-Requested-With": "XMLHttpRequest" }
    })
      .then(function(r) { return r.json(); })
      .then(function(j) {
        if (j && j.ok) return j;
        throw new Error((j && j.error) || window.pafishT("common.operation_failed"));
      });
  }

  // ========== 按钮加载状态 ==========
  function setButtonLoading(btn, loading, text) {
    if (loading) {
      btn.disabled = true;
      btn.dataset.originalText = btn.textContent;
      btn.classList.add("is-loading");
      if (text) btn.textContent = text;
    } else {
      btn.disabled = false;
      btn.classList.remove("is-loading");
      btn.textContent = btn.dataset.originalText || btn.textContent;
    }
  }

  var kind = new URLSearchParams(location.search).get('kind') === 'plugin' ? 'plugin' : 'theme';
  var storeState = 'all';
  var query = '';
  var categories = { theme: '', plugin: '' };
  var loading = false;
  var searchTimer;

  function saveSelection() {
    var params = new URLSearchParams(location.search);
    params.set('kind', kind);
    history.replaceState(null, '', location.pathname + '?' + params.toString() + location.hash);
  }

  function updateCategories() {
    var select = content.querySelector('#storeCategory');
    var pane = content.querySelector('[data-pane="' + kind + '"]');
    if (!select || !pane) return;
    var values = Array.from(new Set(Array.from(pane.querySelectorAll('[data-category]')).map(function (card) {
      return card.dataset.category;
    }).filter(Boolean))).sort(function (a, b) { return a.localeCompare(b); });
    if (values.indexOf(categories[kind]) === -1) categories[kind] = '';
    // The shared select creates its option buttons once. Replace its wrapper
    // when this type has a different category set, then enhance the new select.
    var wrapper = select.closest('.admin-select-control');
    if (wrapper) {
      wrapper.dispatchEvent(new CustomEvent('pafish:controls-destroy', { bubbles: true }));
      var replacement = select.cloneNode(false);
      replacement.classList.remove('admin-native-control');
      replacement.removeAttribute('data-admin-control');
      replacement.removeAttribute('aria-hidden');
      replacement.removeAttribute('tabindex');
      wrapper.replaceWith(replacement);
      select = replacement;
    }
    select.replaceChildren(new Option(window.pafishT('js.store_all_categories'), ''));
    values.forEach(function (value) { select.add(new Option(value, value)); });
    select.value = categories[kind];
    select.dispatchEvent(new Event('change', { bubbles: true }));
    content.dispatchEvent(new CustomEvent('pafish:controls-init', { bubbles: true }));
  }

  function applyStoreFilters() {
    var search = content.querySelector('#storeSearch');
    if (search) search.value = query;
    content.querySelectorAll('[data-kind]').forEach(function (tab) {
      if (!tab.matches('.admin-tab')) return;
      var active = tab.dataset.kind === kind;
      tab.classList.toggle('is-active', active);
      tab.setAttribute('aria-selected', String(active));
    });
    content.querySelectorAll('[data-store-state]').forEach(function (tab) {
      var active = tab.dataset.storeState === storeState;
      tab.classList.toggle('is-active', active);
      tab.setAttribute('aria-selected', String(active));
    });
    content.querySelectorAll('.admin-store-pane').forEach(function (pane) { pane.hidden = pane.dataset.pane !== kind; });
    var pane = content.querySelector('[data-pane="' + kind + '"]');
    if (!pane) return;
    var cards = pane.querySelectorAll('.admin-theme-card');
    var count = 0;
    var q = query.trim().toLowerCase();
    cards.forEach(function (card) {
      var visible = (!q || (card.dataset.search || '').indexOf(q) !== -1) &&
        (!categories[kind] || card.dataset.category === categories[kind]) &&
        (storeState === 'all' || (storeState === 'installed' && card.dataset.installed === '1') ||
        (storeState === 'upgradeable' && card.dataset.upgradeable === '1'));
      card.hidden = !visible;
      if (visible) count++;
    });
    var hint = pane.querySelector('.admin-store-empty');
    if (!hint && cards.length) {
      hint = document.createElement('div');
      hint.className = 'admin-empty admin-store-empty';
      hint.setAttribute('role', 'status');
      hint.textContent = window.pafishT('js.no_matching_apps');
      pane.appendChild(hint);
    }
    if (hint) hint.hidden = count > 0;
  }

  function initializeContent() {
    updateCategories();
    applyStoreFilters();
    content.querySelectorAll('.admin-store-install').forEach(bindInstallHandler);
    content.querySelectorAll('.admin-store-update').forEach(bindUpdateHandler);
    content.dispatchEvent(new CustomEvent('pafish:controls-init', { bubbles: true }));
  }

  // 仅在用户仍停留于商店时重试。后台标签页恢复可见后再检查。
  var retryTimer;
  var retryDue = 0;
  function scheduleRetry(seconds) {
    clearTimeout(retryTimer);
    retryDue = seconds > 0 ? Date.now() + seconds * 1000 : 0;
    if (retryDue) retryTimer = setTimeout(retryIfVisible, seconds * 1000);
  }
  function retryIfVisible() {
    if (retryDue && !document.hidden && Date.now() >= retryDue) refreshCatalogue(false);
  }
  document.addEventListener('visibilitychange', retryIfVisible);

  function refreshCatalogue(force) {
    if (loading) return;
    loading = true;
    scheduleRetry(0);
    var status = document.getElementById('storeLoading');
    if (status) status.hidden = false;
    var refresh = content.querySelector('#storeRefresh');
    if (refresh) setButtonLoading(refresh, true, window.pafishT('js.refreshing'));
    var request;
    if (force) {
      var fd = new FormData(); fd.append('_csrf', CSRF);
      request = post(root.dataset.refreshUrl, fd);
    } else {
      request = fetch(root.dataset.catalogUrl, {
        credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
      }).then(function (response) {
        if (!response.ok) throw new Error(window.pafishT('js.store_refresh_failed'));
        return response.json();
      });
    }
    request.then(function (result) {
      if (!result.ok || typeof result.html !== 'string') throw new Error(window.pafishT('js.store_refresh_failed'));
      var focused = content.contains(document.activeElement) ? document.activeElement.id : '';
      var selection = focused === 'storeSearch' ? document.activeElement.selectionStart : null;
      content.dispatchEvent(new CustomEvent('pafish:controls-destroy', { bubbles: true }));
      // This fragment is rendered by our authenticated controller; all remote
      // catalogue values pass through PHP output escaping in the partial.
      content.innerHTML = result.html;
      initializeContent();
      if (focused) {
        var next = document.getElementById(focused);
        if (next && !next.classList.contains('admin-native-control')) {
          next.focus({ preventScroll: true });
          if (selection !== null && next.type === 'search') next.setSelectionRange(selection, selection);
        }
      }
      scheduleRetry(Number(result.retryAfter));
      if (force && !result.notice) showToast(window.pafishT('js.official_app_catalogue_refreshed'));
    }).catch(function (error) {
      showToast(error.message || window.pafishT('js.store_refresh_failed'), 'error');
    }).finally(function () {
      loading = false;
      if (status) status.hidden = true;
      var current = content.querySelector('#storeRefresh');
      if (current && current.disabled) setButtonLoading(current, false);
    });
  }

  root.addEventListener('click', function (event) {
    var tab = event.target.closest('.admin-store-kind-tabs [data-kind]');
    if (tab) { kind = tab.dataset.kind; updateCategories(); applyStoreFilters(); saveSelection(); }
    var state = event.target.closest('[data-store-state]');
    if (state) { storeState = state.dataset.storeState; applyStoreFilters(); }
    if (event.target.closest('#storeRefresh')) refreshCatalogue(true);
  });
  root.addEventListener('input', function (event) {
    if (event.target.id !== 'storeSearch') return;
    query = event.target.value;
    clearTimeout(searchTimer);
    searchTimer = setTimeout(applyStoreFilters, 120);
  });
  root.addEventListener('change', function (event) {
    if (event.target.id !== 'storeCategory') return;
    categories[kind] = event.target.value;
    applyStoreFilters();
  });

  // ========== 安装处理 ==========
  function bindInstallHandler(btn) {
    btn.addEventListener("click", function() {
      var needsPurchase = btn.dataset.paid === "1" && btn.dataset.purchased !== "1";
      var ask = needsPurchase ?
        window.pafishT("js.no_purchase_was_found_for_the_current_account") :
        window.pafishT("js.the_app_will_be_downloaded_to_the_site");
      var detail = needsPurchase ?
        window.pafishT("js.if_you_have_purchased_this_app_confirm_that") :
        window.pafishT("js.activate_it_in_theme_or_plugin_management_after");

      var confirmPromise = window.pafishConfirm ?
        window.pafishConfirm(ask, {
          title: window.pafishT("js.install_named_app", {name: btn.dataset.title}),
          accept: window.pafishT("js.confirm_installation"),
          danger: false,
          detail: detail
        }) :
        Promise.resolve(window.confirm(ask));

      confirmPromise.then(function(ok) {
        if (!ok) return;

        setButtonLoading(btn, true, window.pafishT("js.installing_12b5f3"));
        var fd = new FormData();
        fd.append("kind", btn.dataset.kind);
        fd.append("name", btn.dataset.name);
        fd.append("_csrf", CSRF);

        return post(root.dataset.installUrl, fd)
          .then(function(j) {
            var guide = btn.dataset.kind === "plugin" ?
              window.pafishT("js.activate_it_in_plugins") :
              window.pafishT("js.activate_it_in_themes_and_appearance");
            persistMsg(window.pafishT("js.installed_67e676") + j.title + " v" + j.version + guide, false);
            location.reload();
          })
          .catch(function(err) {
            showToast(err.message, "error");
            setButtonLoading(btn, false);
          });
      });
    });
  }


  // ========== 更新处理 ==========
  function bindUpdateHandler(btn) {
    btn.addEventListener("click", function() {
      var text = window.pafishT("js.confirm_update_app", {name: btn.dataset.title, from: btn.dataset.localVersion || window.pafishT("js.current_version"), to: btn.dataset.version});
      var log = btn.dataset.changelog || "";
      var detail = window.pafishT("js.the_previous_version_is_restored_automatically_if_an") + (log ? window.pafishT("js.release_notes") + log : "");

      var confirmPromise = window.pafishConfirm ?
        window.pafishConfirm(text, {
          title: window.pafishT("js.update_app"),
          accept: window.pafishT("js.confirm_update"),
          danger: false,
          detail: detail
        }) :
        Promise.resolve(window.confirm(text + "\n" + detail));

      confirmPromise.then(function(ok) {
        if (!ok) return;

        setButtonLoading(btn, true, window.pafishT("js.updating_87c1bc"));
        var fd = new FormData();
        fd.append("kind", btn.dataset.kind);
        fd.append("name", btn.dataset.name);
        fd.append("_csrf", CSRF);

        return post(root.dataset.updateUrl, fd)
          .then(function(j) {
            persistMsg(window.pafishT("js.updated") + j.title + window.pafishT("js.to_v") + j.version, false);
            location.reload();
          })
          .catch(function(err) {
            showToast(err.message, "error");
            setButtonLoading(btn, false);
          });
      });
    });
  }


  initializeContent();
  if (root.dataset.needsRefresh === '1') {
    requestAnimationFrame(function () { requestAnimationFrame(function () { refreshCatalogue(false); }); });
  } else {
    scheduleRetry(Number(root.dataset.retryAfter));
  }
})();
