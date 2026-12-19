(function () {
  "use strict";

  const root = document.querySelector('.admin-posts-list');
  const statusTabs = root.querySelector('.admin-status-tabs');
  const query = root.querySelector('.post-query');
  const sheet = root.querySelector('#postFilters');
  const expand = query.querySelector('.post-expand');
  const batchToggle = root.querySelector('.post-batch-toggle');
  const phone = matchMedia('(max-width: 767px)');

  function destination(key, value) {
    const url = new URL(query.action);
    const fields = new URLSearchParams(new FormData(query));
    if (key) fields.set(key, value);
    fields.forEach((item, name) => {
      if (item && !(name === 'sort' && item === 'latest')) url.searchParams.set(name, item);
    });
    return url;
  }
  query.addEventListener('submit', event => {
    event.preventDefault();
    location.assign(destination());
  });
  query.querySelectorAll('select').forEach(select => {
    select.addEventListener('change', () => location.assign(destination()));
  });
  if (typeof sheet.showModal === 'function') {
    root.classList.add('has-sheet');
    root.querySelector('.post-choices').hidden = false;
    root.querySelectorAll('[data-pick]').forEach(button => {
      button.addEventListener('click', () => {
        const key = button.dataset.pick;
        const body = sheet.querySelector('.filter-body');
        body.replaceChildren();
        sheet.querySelector('h2').textContent = button.dataset.title;
        const choices = key === 'status' ? statusTabs.querySelectorAll('a') : query.elements[key].options;
        for (const option of choices) {
          const link = document.createElement('a');
          const value = key === 'status' ? new URL(option.href).searchParams.get('status') || '' : option.value;
          link.href = destination(key, value);
          if (key === 'status' && value) link.append(...option.cloneNode(true).childNodes);
          else if (key === 'status') link.textContent = button.dataset.all;
          else link.textContent = option.textContent;
          if (query.elements[key].value === value) link.setAttribute('aria-current', 'true');
          body.append(link);
        }
        sheet.showModal();
        body.scrollTop = 0;
        const selected = body.querySelector('[aria-current]');
        selected?.focus({preventScroll:true});
        selected?.scrollIntoView({block:'nearest'});
      });
    });
    sheet.querySelector('[data-close-filters]').onclick = () => sheet.close();
    sheet.addEventListener('click', e => {
      if (e.target === sheet && e.clientY < sheet.getBoundingClientRect().top) sheet.close();
    });
    phone.addEventListener('change', () => { if (sheet.open) sheet.close(); });
  }

  function collapse(closed) {
    root.classList.toggle('filters-closed', closed);
    expand.setAttribute('aria-expanded', String(!closed));
    expand.querySelector('span').textContent = closed ? expand.dataset.expand : expand.dataset.collapse;
    try { sessionStorage.setItem('pafish.posts.fold', String(closed)); } catch {}
  }
  try { collapse(sessionStorage.getItem('pafish.posts.fold') !== 'false'); } catch {}
  expand.hidden = false;
  expand.addEventListener('click', () => collapse(!root.classList.contains('filters-closed')));

  batchToggle.hidden = !root.querySelector('.admin-row-check');
  batchToggle.addEventListener('click', () => {
    if (root.classList.contains('selecting')) clearSelection();
    else {
      root.classList.add('selecting');
      batchToggle.setAttribute('aria-pressed', 'true');
    }
  });

  var batchBar = document.querySelector(".admin-batch-bar");
  const pageChecks = root.querySelectorAll('#adminCheckAll, #postSelectPage');
  var rowChecks = Array.prototype.slice.call(document.querySelectorAll(".admin-row-check"));
  var countEl = batchBar ? batchBar.querySelector(".admin-batch-count-number") : null;
  var opSelect = batchBar ? batchBar.querySelector(".admin-batch-op") : null;
  var moveSelect = batchBar ? batchBar.querySelector(".admin-batch-move") : null;
  var applyBtn = batchBar ? batchBar.querySelector(".admin-batch-apply") : null;

  function syncBatchControls() {
    if (!opSelect || !moveSelect) return;
    var moveHidden = opSelect.value !== "move";
    moveSelect.hidden = moveHidden;
    var moveControl = moveSelect.closest ? moveSelect.closest(".admin-control") : null;
    if (moveControl) moveControl.hidden = moveHidden;
  }
  if (opSelect) { opSelect.addEventListener("change", syncBatchControls); syncBatchControls(); }

  function selectedIds() {
    return rowChecks.filter(function (c) { return c.checked; }).map(function (c) { return c.value; });
  }
  function updateBatchBar() {
    if (!batchBar) return;
    var n = selectedIds().length;
    batchBar.hidden = n === 0;
    if (countEl) countEl.textContent = n;
    syncBatchControls();
    [opSelect, moveSelect, applyBtn, batchBar.querySelector("[data-batch-clear]")].forEach(function (control) {
      if (!control) return;
      control.disabled = n === 0 || (control === applyBtn && opSelect && !opSelect.value);
      var wrapper = control.closest ? control.closest(".admin-control") : null;
      var trigger = wrapper && wrapper.querySelector(".admin-control-trigger");
      if (trigger) trigger.disabled = control.disabled;
    });
    pageChecks.forEach(allCheck => {
      allCheck.checked = n > 0 && n === rowChecks.length;
      allCheck.indeterminate = n > 0 && n < rowChecks.length;
    });
  }
  if (opSelect) opSelect.addEventListener("change", updateBatchBar);
  rowChecks.forEach(function (c) { c.addEventListener("change", updateBatchBar); });
  pageChecks.forEach(allCheck => {
    allCheck.addEventListener("change", function () {
      rowChecks.forEach(function (c) { c.checked = allCheck.checked; });
      updateBatchBar();
    });
  });
  function clearSelection() {
    root.classList.remove('selecting');
    batchToggle.setAttribute('aria-pressed', 'false');
    rowChecks.forEach(function (c) { c.checked = false; });
    updateBatchBar();
  }
  root.querySelector('[data-exit-selection]').addEventListener('click', clearSelection);
  batchBar.querySelector('[data-batch-clear]').addEventListener('click', clearSelection);
  updateBatchBar();

  if (batchBar) {
    batchBar.addEventListener("submit", function (e) {
      e.preventDefault();
      var ids = selectedIds();
      if (ids.length === 0) return;
      var submitter = e.submitter || applyBtn;
      if (!submitter) return;
      var op = opSelect ? opSelect.value : submitter.value;
      if (!op) return;
      if (op === "move") {
        var moveSel = moveSelect;
        if (!moveSel.value) { pafishNotify(window.pafishT("js.select_a_destination_category_first"), true); return; }
      }
      var selectedOption = opSelect ? opSelect.options[opSelect.selectedIndex] : submitter;
      var confirmText = (selectedOption && selectedOption.dataset.batchConfirm) || submitter.dataset.batchConfirm || "";
      var ask = confirmText.replace(/\{n\}/g, String(ids.length));
      var confirmed = !confirmText
        ? Promise.resolve(true)
        : (window.pafishConfirm
          ? window.pafishConfirm(ask, { title: window.pafishT("js.confirm_batch_action") })
          : Promise.resolve(window.confirm(ask)));
      confirmed.then(function (ok) {
        if (!ok) return;
        submitter.disabled = true;
        var fd = new FormData(batchBar);
        fd.delete("ids");
        ids.forEach(function (id) { fd.append("ids[]", id); });
        fd.set("op", op);
        fetch(batchBar.action, { method: "POST", body: fd, headers: { "X-Requested-With": "XMLHttpRequest" } })
          .then(function (r) { return r.json().catch(function () { return {}; }); })
          .then(function (d) {
            if (d && d.ok) { pafishToastReload(window.pafishT("js.batch_operation_complete"), "success"); return; }
            submitter.disabled = false;
            pafishNotify((d && d.error) || window.pafishT("common.operation_failed"), true);
          })
          .catch(function () {
            submitter.disabled = false;
            pafishNotify(window.pafishT("common.network_error_retry"), true);
          });
      });
    });
  }

  document.querySelectorAll(".admin-inline-form").forEach(function (f) {
    var btn = f.querySelector("button[type=submit]");
    f.addEventListener("submit", function (e) {
      e.preventDefault();
      var confirmText = f.dataset.confirm || "";
      var confirmed = !confirmText
        ? Promise.resolve(true)
        : (window.pafishConfirm
          ? window.pafishConfirm(confirmText, { title: window.pafishT("js.confirm_action"), danger: true })
          : Promise.resolve(window.confirm(confirmText)));
      confirmed.then(function (ok) {
        if (!ok) return;
        if (btn) {
          btn.disabled = true;
          btn.dataset.originalHtml = btn.dataset.originalHtml || btn.innerHTML;
          btn.textContent = window.pafishT("js.submitting");
        }
        fetch(f.action, { method: "POST", body: new FormData(f), headers: { "X-Requested-With": "XMLHttpRequest" } })
          .then(function (r) { return r.json().catch(function () { return {}; }); })
          .then(function (d) {
            if (d && d.ok) { pafishToastReload(window.pafishT("js.operation_complete"), "success"); return; }
            restoreButton();
            pafishNotify((d && d.error) || window.pafishT("common.operation_failed"), true);
          })
          .catch(function () {
            restoreButton();
            pafishNotify(window.pafishT("common.network_error_retry"), true);
          });
      });
    });
    function restoreButton() {
      if (!btn) return;
      btn.disabled = false;
      if (btn.dataset.originalHtml) btn.innerHTML = btn.dataset.originalHtml;
    }
  });
})();
