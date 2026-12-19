// Keep the original action nodes, form owners, row context and event handlers.
(() => {
  'use strict';
  const template = document.getElementById('adminMoreTemplate');
  const phone = matchMedia('(max-width: 767px)');
  const searchToggle = document.querySelector('.list-search-toggle');
  if (searchToggle) {
    const area = searchToggle.parentElement;
    const input = area.querySelector('input[type=search]');
    const close = () => searchToggle.setAttribute('aria-expanded', 'false');
    area.classList.add('compact-search');
    searchToggle.addEventListener('click', () => {
      searchToggle.setAttribute('aria-expanded', 'true');
      input.focus();
    });
    area.addEventListener('focusout', e => {
      if (!area.contains(e.relatedTarget)) close();
    });
    area.addEventListener('keydown', e => {
      if (e.key === 'Escape' && phone.matches) {
        close();
        searchToggle.focus();
      }
    });
    phone.addEventListener('change', close);
  }
  const logout = document.querySelector('.admin-topbar-logout');
  const sidebar = document.querySelector('.admin-sidebar');
  if (logout && sidebar) {
    const actions = logout.parentElement;
    const placeLogout = () => (phone.matches ? sidebar : actions).append(logout);
    phone.addEventListener('change', placeLogout);
    placeLogout();
  }

  // Retain the same checkbox and change listener across the two table layouts.
  const commentCheck = document.getElementById('commentCheckAll');
  if (commentCheck) {
    const label = commentCheck.parentElement;
    const cell = document.querySelector('.admin-comment-table th.admin-col-check');
    const placeCheck = () => (phone.matches ? label : cell).prepend(commentCheck);
    phone.addEventListener('change', placeCheck);
    placeCheck();
  }

  const selectRows = document.querySelector('.list-select');
  if (selectRows) {
    const list = selectRows.closest('.admin-stack');
    const all = list.querySelector('#commentCheckAll, #adminUsersCheckAll');
    const caption = selectRows.textContent;
    const setMode = active => {
      list.classList.toggle('selecting', active);
      selectRows.textContent = active ? selectRows.dataset.cancel : caption;
      selectRows.setAttribute('aria-pressed', String(active));
    };
    const syncSelection = () => {
      selectRows.hidden = !phone.matches;
      setMode(!!list.querySelector('.comment-row-check:checked, .admin-user-check:checked'));
    };
    selectRows.addEventListener('click', () => {
      const cancel = list.classList.contains('selecting');
      if (cancel) {
        all.checked = false;
        all.dispatchEvent(new Event('change', {bubbles:true}));
      }
      setMode(!cancel);
    });
    list.querySelector('[data-comment-batch-clear]')?.addEventListener('click', () => setMode(false));
    list.classList.add('has-selection-mode');
    phone.addEventListener('change', syncSelection);
    syncSelection();
  }

  const mediaFilter = document.querySelector('.media-filter-toggle');
  if (mediaFilter) {
    const external = document.getElementById('btnAddExternal');
    const maintenance = document.querySelector('.admin-media-maintenance-menu');
    if (external && maintenance) {
      const header = external.parentElement;
      const placeExternal = () => (phone.matches ? maintenance : header).prepend(external);
      external.addEventListener('click', () => { maintenance.parentElement.open = false; });
      phone.addEventListener('change', placeExternal);
      placeExternal();
    }
    mediaFilter.hidden = false;
    mediaFilter.onclick = () => mediaFilter.setAttribute('aria-expanded', String(mediaFilter.getAttribute('aria-expanded') !== 'true'));
  }

  const pagination = document.querySelector('.admin-pagination-pages .active:only-child')?.closest('.admin-pagination');
  if (pagination) {
    const sizes = [...pagination.querySelectorAll('option')].map(option => Number(option.textContent));
    const rows = document.querySelectorAll('.admin-content tbody tr, .admin-media-card');
    if (sizes.length && rows.length <= Math.min(...sizes)) pagination.hidden = true;
  }

  const status = document.querySelector('.admin-pages-list select[name=status]');
  if (status) {
    const tabs = document.createElement('div');
    tabs.className = 'admin-status-tabs page-filters';
    for (const option of status.options) {
      const button = document.createElement('button');
      button.className = 'admin-tab' + (option.selected ? ' is-active' : '');
      button.type = 'button';
      button.textContent = option.textContent;
      button.setAttribute('aria-pressed', String(option.selected));
      button.onclick = () => {
        status.value = option.value;
        status.form.requestSubmit();
      };
      tabs.append(button);
    }
    status.form.append(tabs);
  }
  const settings = document.querySelector('.admin-system-settings-form .admin-status-tabs');
  if (settings) {
    const select = document.createElement('select');
    select.className = 'settings-section-picker';
    select.setAttribute('aria-label', settings.getAttribute('aria-label'));
    const tabs = [...settings.querySelectorAll('[data-settings-group]')];
    for (const tab of tabs) select.add(new Option(tab.textContent, tab.dataset.settingsGroup));
    const sync = () => {
      const tab = tabs.find(item => item.hasAttribute('aria-current'));
      if (tab) select.value = tab.dataset.settingsGroup;
    };
    select.onchange = () => tabs[select.selectedIndex].click();
    settings.before(select);
    new MutationObserver(sync).observe(settings, {subtree:true, attributes:true, attributeFilter:['aria-current']});
    sync();
  }
  if (!template || !('showPopover' in HTMLElement.prototype)) return;
  let menuId = 0;
  let current = null;
  const resize = new ResizeObserver(() => {
    if (current?.matches(':popover-open')) position(current, current.previousElementSibling);
  });
  function position(menu, trigger) {
    const rect = trigger.getBoundingClientRect();
    const x = Math.max(8, Math.min(innerWidth - menu.offsetWidth - 8, rect.right - menu.offsetWidth));
    const below = rect.bottom + 5;
    const y = below + menu.offsetHeight <= innerHeight - 8 ? below : Math.max(8, rect.top - menu.offsetHeight - 5);
    menu.style.left = x + 'px';
    menu.style.top = y + 'px';
  }
  function group(container, keep, extraSelector) {
    const originals = [...container.children];
    const items = originals.filter(item => !item.matches(keep) && !item.hidden);
    const row = container.closest('tr, .admin-media-card');
    const extras = extraSelector ? [...row.querySelectorAll(extraSelector)] : [];
    if (!items.length && !extras.length) return;
    const trigger = template.content.firstElementChild.cloneNode(true);
    const menu = document.createElement('div');
    menu.className = 'list-actions-popup';
    menu.popover = 'auto';
    menu.id = 'list-actions-' + ++menuId;
    trigger.popoverTargetElement = menu;
    trigger.setAttribute('aria-controls', menu.id);
    menu.addEventListener('toggle', () => {
      if (menu.matches(':popover-open')) {
        current = menu;
        resize.observe(menu);
        position(menu, trigger);
      } else {
        resize.unobserve(menu);
        if (current === menu) current = null;
      }
    });
    menu.addEventListener('click', event => {
      if (event.target.closest('a,button') && !event.target.closest('details')) menu.hidePopover();
    });
    // Related details follow the actions back to their original cells on wider screens.
    const placeholders = extras.map(node => {
      const marker = document.createComment('detail');
      node.replaceWith(marker);
      return marker;
    });
    menu.append(...extras, ...items);
    container.append(trigger, menu);
    container.classList.add('grouped-actions');
    return () => {
      if (menu.matches(':popover-open')) menu.hidePopover();
      extras.forEach((node, i) => placeholders[i].replaceWith(node));
      trigger.remove();
      menu.remove();
      container.append(...originals);
      container.classList.remove('grouped-actions');
    };
  }
  const groups = [
    ['.admin-posts-table .admin-row-ops', ':not(*)'],
    ['.admin-posts-list .admin-head-actions, .admin-plugin-page .admin-head-actions', '.btn-primary'],
    ['.admin-comment-ops', '[data-next="APPROVED"],[data-reply]', '.admin-comment-details'],
    ['.admin-plugins-table .admin-row-ops', 'a.btn-primary,.admin-plugin-activate', '.admin-plugin-meta:not(.plugin-error), .plugin-mobile-author, .admin-plugin-builtin'],
    ['.admin-pages-table .admin-row-ops', ':not(*)', '.admin-table-mobile-meta'],
    ['.admin-media-ops', ':not(*)', '.media-extra'],
    ['.admin-user-ops, .admin-order-table .admin-list-ops, .admin-categories-table .admin-row-ops, .admin-tags-table .admin-row-ops', ':not(*)'],
    ['.admin-nav-menu-tools .admin-list-ops', '#navMenuCreate']
  ];
  const restore = [];
  function syncMenus() {
    if (!phone.matches) {
      restore.splice(0).forEach(undo => undo());
      return;
    }
    groups.forEach(([selector, keep, extras]) => {
      document.querySelectorAll(selector).forEach(el => {
        const undo = group(el, keep, extras);
        if (undo) restore.push(undo);
      });
    });
  }
  syncMenus();
  phone.addEventListener('change', syncMenus);
  function dismiss(e) {
    if (current && !current.contains(e.target) && current.matches(':popover-open')) current.hidePopover();
  }
  document.addEventListener('scroll', dismiss, true);
  window.addEventListener('resize', () => { if (current?.matches(':popover-open')) current.hidePopover(); });
})();
