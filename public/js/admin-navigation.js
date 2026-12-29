(function () {
  'use strict';

  var body = document.body;
  var sidebar = document.getElementById('adminSidebar');
  var toggle = document.querySelector('.admin-layout-toggle');
  var backdrop = document.querySelector('.admin-drawer-backdrop');
  var main = document.querySelector('.admin-main');
  var media = window.matchMedia('(max-width: 767px)');
  var collapseKey = 'pafish.admin-nav.collapsed.v1';
  var collapsed = false;
  var drawerOpen = false;

  if (!sidebar || !toggle) return;

  function readStorage(key) {
    try { return window.localStorage.getItem(key); } catch (error) { return null; }
  }

  function writeStorage(key, value) {
    try { window.localStorage.setItem(key, value); } catch (error) { /* Storage can be disabled. */ }
  }

  function isMobile() { return media.matches; }

  var search = document.querySelector('.admin-topbar-center');
  var searchToggle = document.querySelector('.admin-search-toggle');
  var closeDrawer = sidebar.querySelector('[data-drawer-close]');
  var actions = document.querySelector('.admin-topbar-actions');
  var logout = document.querySelector('.admin-topbar-logout');
  var front = document.querySelector('.admin-topbar-front');
  var currentLink = sidebar.querySelector('[aria-current="page"]');

  function setSearch(open) {
    if (!searchToggle) return;
    searchToggle.setAttribute('aria-expanded', String(open));
    if (open) search.querySelector('input[type="search"]').focus();
  }

  if (searchToggle) {
    search.classList.add('compact-search');
    searchToggle.addEventListener('click', function () { setSearch(true); });
    function cancelSearch() {
      setSearch(false);
      searchToggle.focus();
    }
    search.querySelector('.admin-search-cancel').addEventListener('click', cancelSearch);
    search.addEventListener('keydown', function (event) {
      if (isMobile() && event.key === 'Escape' && !event.isComposing) {
        event.preventDefault();
        cancelSearch();
      }
    });
    function dismissSearch(event) {
      if (isMobile() && !search.contains(event.target)) setSearch(false);
    }
    document.addEventListener('focusin', dismissSearch);
    document.addEventListener('pointerdown', dismissSearch);
  }

  if (logout) logout.addEventListener('submit', async function (event) {
    event.preventDefault();
    var button = logout.querySelector('button[type="submit"]');
    if (button.disabled) return;
    button.disabled = true;
    logout.setAttribute('aria-busy', 'true');
    var message = window.pafishT('common.network_error_retry');
    try {
      var response = await fetch(logout.action, {
        method: 'POST', body: new FormData(logout),
        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
      });
      message = window.pafishT('common.operation_failed_retry');
      var result = await response.json();
      if (response.ok && result && result.ok === true) {
        location.href = logout.dataset.home;
        return;
      }
      if (result && result.error) message = result.error;
    } catch (error) { /* Network failure or unreadable response: keep the current page. */ }
    button.disabled = false;
    logout.removeAttribute('aria-busy');
    if (drawerOpen) setDrawerOpen(false, true);
    window.pafishToast(message, 'error');
  });

  function syncToggle() {
    var open = isMobile() ? drawerOpen : !collapsed;
    var label = isMobile()
      ? (open ? toggle.getAttribute('data-label-close') : toggle.getAttribute('data-label-open'))
      : (open ? toggle.getAttribute('data-label-collapse') : toggle.getAttribute('data-label-expand'));
    toggle.setAttribute('aria-expanded', String(open));
    var icon = isMobile() ? 'menu' : (open ? 'collapse' : 'expand');
    toggle.querySelectorAll('[data-nav-icon]').forEach(function (element) {
      element.hidden = element.getAttribute('data-nav-icon') !== icon;
    });
    if (label) {
      toggle.setAttribute('aria-label', label);
      toggle.setAttribute('title', label);
    }
  }

  function setDrawerOpen(open, restoreFocus) {
    drawerOpen = Boolean(open);
    if (drawerOpen) body.classList.add('admin-drawer-ready');
    body.classList.toggle('admin-drawer-open', drawerOpen);
    document.documentElement.classList.toggle('admin-drawer-open', drawerOpen);
    if (backdrop) {
      backdrop.hidden = !drawerOpen;
      backdrop.setAttribute('aria-hidden', String(!drawerOpen));
    }
    if (!drawerOpen && restoreFocus) toggle.focus();
    sidebar.inert = isMobile() && !drawerOpen;
    if (main) main.inert = drawerOpen;
    syncToggle();

    if (drawerOpen) {
      var target = currentLink || closeDrawer || sidebar.querySelector('a[href]');
      if (target) target.focus();
    }
  }

  function setCollapsed(value, persist) {
    collapsed = Boolean(value) && !isMobile();
    body.classList.toggle('admin-sidebar-collapsed', collapsed);
    syncToggle();
    if (persist) writeStorage(collapseKey, collapsed ? '1' : '0');
  }

  toggle.addEventListener('click', function () {
    if (isMobile()) {
      setDrawerOpen(!drawerOpen, false);
      return;
    }
    setCollapsed(!collapsed, true);
  });

  if (closeDrawer) closeDrawer.addEventListener('click', function () { setDrawerOpen(false, true); });
  if (backdrop) backdrop.addEventListener('click', function () { setDrawerOpen(false, true); });

  sidebar.querySelectorAll('a[href]').forEach(function (link) {
    link.addEventListener('click', function () {
      if (isMobile() && drawerOpen) setDrawerOpen(false, false);
    });
  });

  document.addEventListener('keydown', function (event) {
    if (!isMobile() || !drawerOpen) return;
    if (event.key === 'Escape') {
      event.preventDefault();
      setDrawerOpen(false, true);
      return;
    }
    if (event.key !== 'Tab') return;

    var focusable = sidebar.querySelectorAll('a[href]:not([tabindex="-1"]), button:not([disabled]):not([tabindex="-1"])');
    var visible = Array.prototype.filter.call(focusable, function (element) {
      return !element.closest('[inert]') && element.getClientRects().length > 0;
    });
    if (!visible.length) {
      event.preventDefault();
      toggle.focus();
      return;
    }
    var first = visible[0];
    var last = visible[visible.length - 1];
    if (event.shiftKey && (document.activeElement === first || !sidebar.contains(document.activeElement))) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  });

  function syncViewport() {
    body.classList.remove('admin-drawer-ready');
    setSearch(false);
    if (isMobile()) {
      if (front) sidebar.appendChild(front);
      if (logout) sidebar.appendChild(logout);
      body.classList.remove('admin-sidebar-collapsed');
      collapsed = false;
      setDrawerOpen(false, false);
    } else {
      setDrawerOpen(false, false);
      if (front) actions.prepend(front);
      if (logout) actions.appendChild(logout);
      setCollapsed(readStorage(collapseKey) === '1', false);
      if (currentLink) currentLink.scrollIntoView({ block: 'nearest' });
    }
  }

  if (typeof media.addEventListener === 'function') media.addEventListener('change', syncViewport);
  else if (typeof media.addListener === 'function') media.addListener(syncViewport);
  syncViewport();
})();
