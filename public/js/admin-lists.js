// Keep the original action nodes, form owners, row context and event handlers.
(() => {
  'use strict';
  const template = document.getElementById('adminMoreTemplate');
  const phone = matchMedia('(max-width: 767px)');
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
      const menu = maintenance.parentElement;
      const summary = menu.querySelector('summary');
      external.addEventListener('click', () => { menu.open = false; });
      document.addEventListener('click', event => {
        if (!menu.contains(event.target)) menu.open = false;
      });
      menu.addEventListener('keydown', event => {
        if (event.key === 'Escape' && menu.open) {
          menu.open = false;
          summary.focus();
        }
      });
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
  const viewport = window.visualViewport;
  function reposition() {
    if (current?.matches(':popover-open')) position(current, current.previousElementSibling);
  }
  const resize = new ResizeObserver(reposition);
  function position(menu, trigger) {
    const left = (viewport?.offsetLeft ?? 0) + 8;
    const top = (viewport?.offsetTop ?? 0) + 8;
    const width = Math.max(0, (viewport?.width ?? innerWidth) - 16);
    const height = Math.max(0, (viewport?.height ?? innerHeight) - 16);
    menu.style.setProperty('--popup-width', width + 'px');
    menu.style.setProperty('--popup-height', height + 'px');
    const rect = trigger.getBoundingClientRect();
    const x = Math.max(left, Math.min(left + width, rect.right) - menu.offsetWidth);
    const below = rect.bottom + 5;
    const lastTop = top + height - menu.offsetHeight;
    const y = Math.max(top, below <= lastTop ? below : Math.min(lastTop, rect.top - menu.offsetHeight - 5));
    menu.style.left = x + 'px';
    menu.style.top = y + 'px';
    // Keep the review field in view without scrolling the underlying list.
    const field = document.activeElement;
    if (menu.contains(field) && field.matches('textarea, input')) {
      const box = field.getBoundingClientRect();
      if (box.top < y) menu.scrollTop += box.top - y;
      else if (box.bottom > y + menu.clientHeight) menu.scrollTop += box.bottom - y - menu.clientHeight;
    }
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
    if (!current || current.contains(e.target) || !current.matches(':popover-open')) return;
    if (current.contains(document.activeElement) && document.activeElement.matches('textarea, input')) reposition();
    else current.hidePopover();
  }
  document.addEventListener('scroll', dismiss, true);
  window.addEventListener('resize', reposition);
  viewport?.addEventListener('resize', reposition);
  viewport?.addEventListener('scroll', reposition);
})();
