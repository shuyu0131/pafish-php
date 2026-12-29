(function () {
  'use strict';
  var form = document.getElementById('settingsForm');
  if (!form) return;
  var tabs = Array.from(form.querySelectorAll('[data-settings-group]'));
  var panels = Array.from(form.querySelectorAll('[data-settings-panel]'));
  var saveButtons = Array.from(form.elements).filter(function (field) { return field.type === 'submit'; });
  var errBox = document.getElementById('settingsError');
  var status = document.getElementById('settingsSaveStatus');
  // 页头那份保存入口的状态文字（与末尾的 settingsSaveStatus 同步）。
  var headStatus = document.querySelector('[data-settings-status]');
  var base = form.action.replace(/\/save$/, '');
  var csrf = form.elements._csrf.value;
  var baseline = snapshot();
  var saving = false;

  function snapshot() {
    return Array.from(new FormData(form)).filter(function (pair) { return pair[0] !== '_csrf'; });
  }
  function dirty() { return JSON.stringify(snapshot()) !== JSON.stringify(baseline); }
  function setStatus(text, state) {
    [status, headStatus].forEach(function (label) {
      if (!label) return;
      label.textContent = text;
      label.dataset.state = state || '';
    });
  }
  function updateStatus() {
    if (!saving) setStatus(dirty() ? window.pafishT('js.unsaved') : '', 'dirty');
  }
  function setSaving(active) {
    saving = active;
    form.setAttribute('aria-busy', String(active));
    saveButtons.forEach(function (button) {
      button.disabled = active;
      button.textContent = window.pafishT(active ? 'common.saving' : 'js.save_settings');
    });
  }
  function activate(key, updateUrl) {
    if (!tabs.some(function (tab) { return tab.dataset.settingsGroup === key; })) key = 'basic';
    tabs.forEach(function (tab) {
      if (tab.dataset.settingsGroup === key) tab.setAttribute('aria-current', 'page');
      else tab.removeAttribute('aria-current');
    });
    panels.forEach(function (panel) { panel.hidden = panel.dataset.settingsPanel !== key; });
    if (updateUrl) history.replaceState(null, '', '#settings-' + key);
  }
  tabs.forEach(function (tab) {
    tab.addEventListener('click', function (event) {
      event.preventDefault();
      activate(tab.dataset.settingsGroup, true);
      // 切换吸顶分组时，避免停留在上一个长表单的滚动位置。
      if (form.getBoundingClientRect().top < tab.parentElement.getBoundingClientRect().top) {
        form.scrollIntoView({ block: 'start' });
      }
    });
  });
  function restoreGroup() { activate(location.hash.replace(/^#settings-/, ''), false); }
  restoreGroup();
  window.addEventListener('hashchange', restoreGroup);
  form.addEventListener('input', function (event) {
    if (event.target.validity?.valid) event.target.removeAttribute('aria-invalid');
    clearError();
    updateStatus();
  });
  form.addEventListener('keydown', function (event) {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's' && !event.isComposing) {
      event.preventDefault();
      if (!saving && !event.repeat) form.requestSubmit();
    }
  });
  form.addEventListener('change', updateStatus);
  window.addEventListener('beforeunload', function (event) {
    if (dirty()) { event.preventDefault(); event.returnValue = ''; }
  });

  function inView(element) {
    if (!element || !element.getClientRects().length) return false;
    var bounds = element.getBoundingClientRect();
    return bounds.top >= 56 && bounds.bottom <= window.innerHeight;
  }
  function showError(error) {
    if (inView(headStatus)) form.prepend(errBox);
    else status.parentElement.append(errBox);
    errBox.textContent = error instanceof TypeError ? window.pafishT('js.network_error') : error.message || window.pafishT('common.operation_failed_retry');
    errBox.hidden = false;
    if (!inView(errBox)) window.pafishToast(errBox.textContent, 'error');
  }
  function clearError() { errBox.hidden = true; errBox.textContent = ''; }
  async function post(url, data) {
    var response = await fetch(url, {method: 'POST', body: data, headers: {'X-Requested-With': 'XMLHttpRequest'}});
    var result;
    try { result = await response.json(); } catch (_) { throw new Error(window.pafishT("js.unexpected_server_response_please_try_again")); }
    if (!response.ok || !result.ok) throw new Error(result.error || window.pafishT("common.operation_failed_retry"));
    return result;
  }

  form.addEventListener('submit', async function (event) {
    event.preventDefault();
    if (saving) return;
    clearError();
    var invalid = Array.from(form.elements).find(function (field) { return field.willValidate && !field.validity.valid; });
    if (invalid) {
      var panel = invalid.closest('[data-settings-panel]');
      if (panel) activate(panel.dataset.settingsPanel, true);
      invalid.setAttribute('aria-invalid', 'true');
      invalid.scrollIntoView({block: 'center'});
      invalid.reportValidity();
      return;
    }
    var submitted = snapshot();
    var data = new FormData(form);
    form.querySelectorAll('input[type=checkbox]').forEach(function (box) { data.set(box.name, box.checked ? 'true' : 'false'); });
    var ips = String(data.get('blocked_ips') || '').split(/[,，\s]+/).map(function (ip) { return ip.trim(); }).filter(Boolean);
    data.set('blocked_ips', JSON.stringify(Array.from(new Set(ips))));
    var emails = String(data.get('blocked_emails') || '').split(/[,，\s]+/).map(function (email) { return email.trim().toLowerCase(); }).filter(Boolean);
    data.set('blocked_emails', JSON.stringify(Array.from(new Set(emails))));
    var keywords = String(data.get('comment_spam_keywords') || '').split(/[,，\r\n]+/).map(function (word) { return word.trim(); }).filter(Boolean);
    data.set('comment_spam_keywords', JSON.stringify(Array.from(new Set(keywords))));
    setSaving(true);
    setStatus('');
    try {
      var result = await post(form.action, data);
      // Only clear secrets that have not been edited during the request.
      ['smtp_pass', 'store_account_token'].forEach(function (name) {
        var saved = submitted.find(function (pair) { return pair[0] === name; });
        if (saved && form.elements[name].value === saved[1]) {
          form.elements[name].value = '';
          if (saved[1] !== '') form.elements[name].placeholder = window.pafishT("js.configured_leave_blank_to_keep_the_current_value");
        }
        if (saved) saved[1] = '';
      });
      baseline = submitted;
      if (dirty()) setStatus(window.pafishT('js.unsaved'), 'dirty');
      else {
        setStatus(window.pafishT('js.saved_cdfab9'), 'saved');
        if (!inView(headStatus) && !inView(status)) window.pafishToast(window.pafishT('js.settings_saved'), 'success');
      }
      if (result.locale && result.locale !== window.pafishI18n.locale) {
        if (!dirty()) location.reload();
        else setStatus(window.pafishT('js.language_saved_reload'));
      }
    } catch (error) {
      setStatus(window.pafishT('js.save_failed'), 'error');
      showError(error);
    } finally { setSaving(false); }
  });

  var testBtn = document.getElementById('testSmtpBtn');
  var testMsg = document.getElementById('testSmtpMsg');
  testBtn.addEventListener('click', async function () {
    testMsg.hidden = true;
    testMsg.classList.remove('is-error');
    testBtn.disabled = true;
    testBtn.textContent = window.pafishT("js.sending");
    var data = new FormData();
    ['host', 'port', 'user', 'pass', 'from'].forEach(function (key) { data.append(key, form.elements['smtp_' + key].value); });
    data.append('_csrf', csrf);
    try {
      var result = await post(base + '/test-smtp', data);
      testMsg.textContent = window.pafishT("js.test_email_sent_to") + result.to + window.pafishT("js.check_your_inbox_and_spam_folder");
    } catch (error) { testMsg.textContent = error.message || window.pafishT("common.network_error_retry"); testMsg.classList.add('is-error'); }
    finally { testMsg.hidden = false; testBtn.disabled = false; testBtn.textContent = window.pafishT("js.send_test_email"); }
  });

  var regenBtn = document.getElementById('regenerateKeyBtn');
  regenBtn.addEventListener('click', async function () {
    var confirm = window.pafishConfirm
      ? window.pafishConfirm(window.pafishT("js.the_old_api_key_will_become_invalid_immediately"), {title: window.pafishT("js.regenerate_api_key")})
      : Promise.resolve(window.confirm(window.pafishT("js.the_old_api_key_will_become_invalid_immediately")));
    if (!await confirm) return;
    clearError();
    regenBtn.disabled = true;
    var data = new FormData();
    data.append('_csrf', csrf);
    try {
      var result = await post(base + '/regenerate-key', data);
      form.elements.api_key.value = result.key;
      baseline.forEach(function (pair) { if (pair[0] === 'api_key') pair[1] = result.key; });
      updateStatus();
      if (window.pafishToast) window.pafishToast(window.pafishT("js.api_key_regenerated"), 'success');
    } catch (error) { showError(error); }
    finally { regenBtn.disabled = false; }
  });
})();
