(() => {
  const root = document.querySelector('.admin-inbox');
  if (!root) return;
  const toggle = root.querySelector('button'), badge = toggle.querySelector('b');
  const panel = root.querySelector('section'), list = panel.querySelector('[data-items]');
  const read = panel.querySelector('[data-read]'), more = panel.querySelector('[data-more]');
  const filters = panel.querySelectorAll('[data-filter]');
  const tr = key => window.pafishT('js.inbox_' + key);
  let filter = 'list', generation = 0;
  function element(tag, value) {
    const node = document.createElement(tag);
    node.textContent = value;
    return node;
  }
  function row(item) {
    const a = document.createElement('a');
    a.href = item.url;
    a.onclick = () => show(false);
    a.dataset.unread = String(item.unread);
    a.append(element('small', item.role ? tr(item.role) : item.name + ' ' + tr('mention')), element('strong', item.title));
    if (item.text) a.append(element('p', item.text));
    a.append(element('time', item.time));
    return a;
  }
  async function load(action, offset = 0) {
    const run = ++generation;
    if (action !== 'count') {
      panel.setAttribute('aria-busy', 'true');
      more.disabled = read.disabled = true;
      if (!offset) list.replaceChildren();
    }
    try {
      const response = await fetch(root.dataset.url, {method:'POST', headers:{'X-Requested-With':'XMLHttpRequest'},
        body:new URLSearchParams({action, offset, _csrf:root.dataset.csrf})});
      const data = await response.json();
      if (run !== generation) return;
      if (!response.ok || !data.ok) throw Error();
      badge.hidden = !data.unread;
      badge.textContent = data.unread > 99 ? '99+' : String(data.unread);
      toggle.setAttribute('aria-label', toggle.title + (data.unread ? ` (${data.unread})` : ''));
      if (action === 'count') return;
      if (action === 'read') {
        window.dispatchEvent(new Event('pf-inbox-read-all'));
        if (filter === 'unread') { data.items = data.items.filter(item => item.unread); data.more = false; }
      }
      list.querySelector('button')?.remove();
      list.append(...data.items.map(row));
      if (!list.childElementCount) list.append(element('p', tr('empty')));
      more.hidden = !data.more;
      read.disabled = !data.unread;
    } catch {
      if (run !== generation || action === 'count') return;
      const retry = element('button', tr('failed'));
      retry.type = 'button'; retry.onclick = () => load(filter);
      list.replaceChildren(retry); more.hidden = true;
    } finally {
      if (run === generation) { panel.removeAttribute('aria-busy'); more.disabled = false; }
    }
  }
  function show(open) {
    panel.hidden = !open;
    toggle.setAttribute('aria-expanded', String(open));
    if (open) load(filter);
  }
  toggle.onclick = () => show(panel.hidden);
  more.onclick = () => load(filter, list.querySelectorAll('a').length);
  read.onclick = () => load('read');
  for (const button of filters) button.onclick = () => {
    filter = button.dataset.filter;
    for (const tab of filters) tab.setAttribute('aria-pressed', String(tab === button));
    load(filter);
  };
  document.addEventListener('pointerdown', e => { if (!root.contains(e.target)) show(false); });
  root.addEventListener('keydown', e => { if (e.key === 'Escape') { show(false); toggle.focus(); } });
  root.addEventListener('focusout', e => { if (e.relatedTarget && !root.contains(e.relatedTarget)) show(false); });
  function count() { if (!document.hidden && panel.hidden && root.getClientRects().length) load('count'); }
  count(); setInterval(count, 60000);
  document.addEventListener('visibilitychange', count);
  window.addEventListener('pf-inbox-read', count);
})();
