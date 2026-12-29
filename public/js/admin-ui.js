(function () {
  "use strict";

  var confirmId = 0;
  var activeModal = null;
  var lastFocus = null;
  var modalBodyPaddingRight = null;

  function lockPageScroll() {
    if (modalBodyPaddingRight !== null) return;
    modalBodyPaddingRight = document.body.style.paddingRight;
    var scrollbarWidth = Math.max(0, window.innerWidth - document.documentElement.clientWidth);
    if (scrollbarWidth > 0) {
      var currentPadding = parseFloat(window.getComputedStyle(document.body).paddingRight) || 0;
      document.body.style.paddingRight = (currentPadding + scrollbarWidth) + 'px';
    }
    document.body.classList.add('admin-modal-open');
    document.documentElement.classList.add('admin-modal-open');
  }

  function unlockPageScroll() {
    if (modalBodyPaddingRight !== null) {
      document.body.style.paddingRight = modalBodyPaddingRight;
      modalBodyPaddingRight = null;
    }
    document.body.classList.remove('admin-modal-open');
    document.documentElement.classList.remove('admin-modal-open');
  }

  function focusables(root) {
    return Array.prototype.slice.call(root.querySelectorAll(
      'a[href],button:not([disabled]),input:not([disabled]),select:not([disabled]),textarea:not([disabled]),[tabindex]:not([tabindex="-1"])'
    )).filter(function (el) {
      return el.tabIndex >= 0 && el.getClientRects().length > 0 && getComputedStyle(el).visibility !== 'hidden' && !el.classList.contains('admin-native-control');
    });
  }

  function visible(modal) {
    return modal && !modal.hidden;
  }

  function sync() {
    var modals = document.querySelectorAll('.admin-modal-backdrop');
    var next = null;
    Array.prototype.forEach.call(modals, function (modal) {
      if (visible(modal)) next = modal;
    });
    if (next === activeModal) return;
    if (activeModal && !next) {
      activeModal.setAttribute('aria-hidden', 'true');
      unlockPageScroll();
      if (lastFocus && document.contains(lastFocus)) {
        // A mobile action may have been inside a menu that closed on selection.
        var targetMenu = lastFocus.closest('details:not([open]), .list-actions-popup');
        var opener = lastFocus;
        if (targetMenu && !lastFocus.getClientRects().length) {
          opener = targetMenu.matches('details') ? targetMenu.querySelector('summary') : targetMenu.previousElementSibling;
        }
        if (opener) opener.focus({ preventScroll: true });
      }
      lastFocus = null;
    }
    activeModal = next;
    if (!activeModal) return;
    if (!lastFocus) lastFocus = document.activeElement;
    lockPageScroll();
    activeModal.setAttribute('aria-hidden', 'false');
    activeModal.setAttribute('role', 'presentation');
    var dialog = activeModal.querySelector('[role="dialog"],.admin-modal');
    if (dialog) {
      dialog.setAttribute('tabindex', '-1');
      dialog.setAttribute('aria-modal', 'true');
      // Respect the form's own focus choice. Destructive confirmations start on Cancel.
      var target = dialog.querySelector('[data-modal-focus]') || dialog;
      window.setTimeout(function () {
        if (activeModal === next && !dialog.contains(document.activeElement)) target.focus({ preventScroll: true });
      }, 0);
    }
  }

  function closeModal(modal) {
    if (!modal || modal.getAttribute('data-modal-static') === 'true') return;
    document.dispatchEvent(new Event('pafish:controls-close'));
    var resolver = modal._confirmResolve;
    modal._confirmResolve = null;
    modal.hidden = true;
    if (resolver) resolver(false);
    sync();
    if (modal.hasAttribute('data-admin-confirm')) {
      window.setTimeout(function () { if (modal.parentNode) modal.parentNode.removeChild(modal); }, 0);
    }
  }

  function confirmDialog(message, options) {
    options = options || {};
    return new Promise(function (resolve) {
      var backdrop = document.createElement('div');
      backdrop.className = 'admin-modal-backdrop';
      backdrop.setAttribute('data-admin-confirm', '');
      var dialog = document.createElement('div');
      dialog.className = 'admin-modal admin-confirm';
      dialog.setAttribute('role', 'alertdialog');
      dialog.setAttribute('aria-modal', 'true');
      var head = document.createElement('div');
      head.className = 'admin-modal-head';
      var title = document.createElement('h2');
      var id = 'admin-confirm-' + ++confirmId;
      title.id = id + '-title';
      dialog.setAttribute('aria-labelledby', title.id);
      title.className = 'admin-modal-title';
      title.textContent = options.title || window.pafishT("js.confirm_this_action");
      var close = document.createElement('button');
      close.type = 'button';
      close.className = 'admin-icon-btn';
      close.setAttribute('data-modal-close', '');
      close.setAttribute('aria-label', window.pafishT("common.close"));
      close.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>';
      head.appendChild(title);
      head.appendChild(close);
      var bodyWrap = document.createElement('div');
      bodyWrap.id = id + '-description';
      dialog.setAttribute('aria-describedby', bodyWrap.id);
      bodyWrap.className = 'admin-modal-body admin-confirm-body';
      var body = document.createElement('p');
      body.className = 'admin-confirm-message';
      body.textContent = message;
      bodyWrap.appendChild(body);
      if (options.detail) {
        var detail = document.createElement('p');
        detail.className = 'admin-confirm-detail';
        detail.textContent = options.detail;
        bodyWrap.appendChild(detail);
      }
      var check = null;
      if (options.check && options.check.label) {
        var checkRow = document.createElement('label');
        checkRow.className = 'admin-check-row admin-confirm-check';
        check = document.createElement('input');
        check.type = 'checkbox';
        check.checked = !!options.check.checked;
        var checkText = document.createElement('span');
        checkText.textContent = options.check.label;
        checkRow.appendChild(check);
        checkRow.appendChild(checkText);
        bodyWrap.appendChild(checkRow);
      }
      var actions = document.createElement('div');
      actions.className = 'admin-modal-actions';
      var cancel = document.createElement('button');
      cancel.type = 'button'; cancel.className = 'btn btn-ghost'; cancel.textContent = window.pafishT("common.cancel");
      cancel.setAttribute('data-modal-focus', '');
      var accept = document.createElement('button');
      accept.type = 'button'; accept.className = options.danger === false ? 'btn btn-primary' : 'btn btn-danger';
      accept.textContent = options.accept || window.pafishT("common.confirm");
      actions.appendChild(cancel); actions.appendChild(accept);
      dialog.appendChild(head);
      dialog.appendChild(bodyWrap);
      dialog.appendChild(actions);
      backdrop.appendChild(dialog); document.body.appendChild(backdrop);
      backdrop._confirmResolve = resolve;
      function finish(value) {
        if (!backdrop._confirmResolve) return;
        var done = backdrop._confirmResolve; backdrop._confirmResolve = null;
        backdrop.hidden = true; done(value); sync();
        window.setTimeout(function () { if (backdrop.parentNode) backdrop.parentNode.removeChild(backdrop); }, 0);
      }
      cancel.addEventListener('click', function () { finish(false); });
      accept.addEventListener('click', function () {
        finish(check ? { confirmed: true, checked: check.checked } : true);
      });
      sync();
    });
  }

  function init() {
    function addTooltips(root) {
      var elements = [];
      if (root && root.nodeType === 1 && root.matches && root.matches('button[aria-label],a[aria-label],[role="button"][aria-label]')) elements.push(root);
      Array.prototype.push.apply(elements, (root || document).querySelectorAll('button[aria-label],a[aria-label],[role="button"][aria-label]'));
      elements.forEach(function (el) {
        if (!el.getAttribute('title')) el.setAttribute('title', el.getAttribute('aria-label'));
      });
    }
    var observer = new MutationObserver(function (records) {
      sync();
      records.forEach(function (record) {
        Array.prototype.forEach.call(record.addedNodes || [], function (node) {
          if (node.nodeType === 1) addTooltips(node);
        });
      });
    });
    observer.observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['hidden'] });
    // Pressing a dialog button and releasing outside it must not dismiss the dialog.
    var pressInDialog = false;
    document.addEventListener('pointerdown', function (event) {
      pressInDialog = !!activeModal && activeModal.contains(event.target) && event.target !== activeModal;
    }, true);
    document.addEventListener('click', function (event) {
      var opener = event.target.closest('[data-open-install]');
      if (opener) {
        var target = document.querySelector(opener.getAttribute('data-open-install'));
        if (target) {
          target.hidden = false;
          sync();
        }
        return;
      }
      var close = event.target.closest('[data-modal-close]');
      if (close) closeModal(close.closest('.admin-modal-backdrop'));
      if (event.target === activeModal && (!pressInDialog || event.detail === 0)) closeModal(activeModal);
    });
    document.addEventListener('keydown', function (event) {
      if (!activeModal) return;
      if (event.target.closest && event.target.closest('dialog[open]')) return;
      if (event.key === 'Escape') {
        if (activeModal.querySelector('.is-portal-open')) return;
        event.preventDefault();
        closeModal(activeModal);
        return;
      }
      if (event.key !== 'Tab') return;
      var dialog = activeModal.querySelector('[role="dialog"],.admin-modal');
      var list = dialog ? focusables(activeModal) : [];
      if (!list.length) {
        event.preventDefault();
        if (dialog) dialog.focus({ preventScroll: true });
        return;
      }
      var first = list[0];
      var last = list[list.length - 1];
      if (dialog && (document.activeElement === dialog || !activeModal.contains(document.activeElement))) {
        event.preventDefault();
        (event.shiftKey ? last : first).focus();
      }
      else if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
      else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
    });
    sync();
    addTooltips(document);
    window.pafishConfirm = confirmDialog;
    window.pafishModalSync = sync;
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
