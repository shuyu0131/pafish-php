/* Editors share one content field, explicit format, media library and save flow. */
(function () {
  'use strict';
  var factories = {};
  var resources = {};

  function queryAssetUrl(url) {
    var parsed = new URL(url, window.location.href);
    var marker = parsed.pathname.indexOf('/editor-assets/');
    if (parsed.origin !== window.location.origin || marker < 0) return null;
    var route = parsed.pathname.slice(marker + 1);
    parsed.pathname = parsed.pathname.slice(0, marker) + '/index.php';
    parsed.searchParams.set('p', route);
    return parsed.href;
  }

  function asset(url, style) {
    // Old descriptors may contain pretty URLs. Go straight to PHP instead of
    // waiting for a static-file location to fail before trying the same file again.
    url = queryAssetUrl(url) || url;
    if (resources[url]) return resources[url];
    resources[url] = new Promise(function (resolve, reject) {
      var node = document.createElement(style ? 'link' : 'script');
      if (style) { node.rel = 'stylesheet'; node.href = url; }
      else { node.src = url; node.async = false; }
      var settled = false;
      var timeout = setTimeout(fail, 15000);
      function fail() {
        if (settled) return;
        settled = true;
        clearTimeout(timeout);
        node.onload = node.onerror = null;
        node.remove();
        delete resources[url];
        var error = new Error(window.pafishT("js.unable_to_load_editor_assets_the_default_editor"));
        error.assetUrl = url;
        reject(error);
      }
      node.onload = function () {
        if (settled) return;
        settled = true;
        clearTimeout(timeout);
        resolve();
      };
      node.onerror = fail;
      document.head.appendChild(node);
    });
    return resources[url];
  }

  // 编辑占用：进入已有内容的编辑页时申请租约，每 30 秒心跳续期，离开页面时释放。
  // 他人持有租约时只做提示，不阻止继续编辑；保存时仍由内容版本号（409）兜底。
  var LOCK_INTERVAL = 30000;

  function initLock(options) {
    var url = options.lockUrl;
    var csrf = options.csrf;
    if (!url || !csrf || typeof fetch !== 'function' || typeof FormData !== 'function') return null;
    var anchor = options.mount.closest('.admin-md-editor') || options.mount;
    var notice = document.createElement('p');
    notice.className = 'admin-editor-lock-notice';
    notice.setAttribute('role', 'status');
    notice.setAttribute('title', window.pafishT('js.editing_lock_help'));
    notice.hidden = true;
    if (anchor.parentNode) anchor.parentNode.insertBefore(notice, anchor);
    var token = null;
    var timer = null;
    var done = false;
    function say(text, tone) {
      notice.textContent = text || '';
      notice.hidden = !text;
      if (text) notice.dataset.tone = tone || 'info';
    }
    function send(action, extra, keepalive) {
      var body = new FormData();
      body.append('_csrf', csrf);
      body.append('action', action);
      if (extra) Object.keys(extra).forEach(function (key) { body.append(key, extra[key]); });
      return fetch(url, {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        keepalive: !!keepalive,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      }).then(function (response) {
        return response.ok ? response.json().catch(function () { return null; }) : null;
      }).catch(function () { return null; });
    }
    function stop() { if (timer) { clearInterval(timer); timer = null; } }
    function acquire() {
      send('acquire').then(function (data) {
        if (done) return;
        if (data && data.acquired && data.token) {
          token = data.token;
          say(window.pafishT('js.editing_lock_mine'), 'mine');
          return;
        }
        if (data && data.holder) {
          var name = data.holder.user_name || window.pafishT('js.editing_lock_other');
          say(window.pafishT('js.editing_locked_by_holder', { name: name }), 'warn');
        } else {
          say(window.pafishT('js.editing_lock_retry'), 'warn');
        }
      });
    }
    function tick() {
      if (done) return;
      if (!token) { acquire(); return; }
      send('heartbeat', { token: token }).then(function (data) {
        // 网络抖动或临时错误不立即判定失效，下一次心跳继续尝试（租约 90 秒，每 30 秒续期一次）。
        if (done) return;
        if (!data) { say(window.pafishT('js.editing_lock_retry'), 'warn'); return; }
        if (data.ok) { say(window.pafishT('js.editing_lock_mine'), 'mine'); return; }
        stop();
        token = null;
        done = true;
        say(window.pafishT('js.editing_lock_lost'), 'warn');
      });
    }
    function start() {
      done = false;
      say(window.pafishT('js.editing_lock_checking'));
      acquire();
      stop();
      timer = setInterval(tick, LOCK_INTERVAL);
    }
    function release(beacon) {
      done = true;
      stop();
      if (!token) return;
      var current = token;
      token = null;
      if (beacon && navigator.sendBeacon) {
        var body = new FormData();
        body.append('_csrf', csrf);
        body.append('action', 'release');
        body.append('token', current);
        try { if (navigator.sendBeacon(url, body)) return; } catch (e) {}
      }
      send('release', { token: current }, true);
    }
    start();
    window.addEventListener('pagehide', function () { release(true); });
    var suspended = false;
    window.addEventListener('pageshow', function (event) { if (!suspended && event && event.persisted) start(); });
    return { release: function () { suspended = true; release(false); notice.hidden = true; } };
  }

  function init(options) {
    var workspace = options.mount.closest('.admin-editor-workspace');
    if (workspace && !workspace.classList.contains('post-composer') && !workspace.dataset.mobileLayout) {
      var actions = workspace.querySelector('.admin-editor-header-actions');
      var side = workspace.querySelector('.admin-editor-side');
      if (actions && side) {
        var actionAnchor = document.createComment('Editor desktop actions');
        actions.before(actionAnchor);
        var mobileActions = document.createElement('div');
        mobileActions.className = 'admin-editor-mobile-actions';
        mobileActions.hidden = true;
        side.before(mobileActions);
        var phoneLayout = window.matchMedia('(max-width: 767px)');
        function placeActions() {
          var focused = document.activeElement;
          var restoreFocus = actions.contains(focused);
          if (phoneLayout.matches) mobileActions.appendChild(actions);
          else actionAnchor.after(actions);
          mobileActions.hidden = !phoneLayout.matches;
          if (restoreFocus) focused.focus({preventScroll: true});
        }
        placeActions();
        phoneLayout.addEventListener('change', placeActions);
        workspace.dataset.mobileLayout = 'true';
      }
    }
    var instance = null;
    var changing = false;
    var uploads = 0;
    var status = document.querySelector('[data-editor-status]');
    var editLock = initLock(options);
    options.releaseEditLock = function () { if (editLock) editLock.release(); };
    var providers = [];
    var descriptor = document.getElementById('editorProviders');
    var configured = 'default';
    function notifyReady() {
      if (!window || typeof window.dispatchEvent !== 'function') return;
      var event = typeof CustomEvent === 'function'
        ? new CustomEvent('pafish:editor-ready', { detail: { mount: options.mount, selected: selected } })
        : null;
      if (event) window.dispatchEvent(event);
    }
    if (descriptor) {
      try {
        var parsed = JSON.parse(descriptor.textContent);
        if (Array.isArray(parsed)) providers = parsed;
        else { providers = Array.isArray(parsed.providers) ? parsed.providers : []; configured = String(parsed.selected || 'default'); }
      } catch (e) {}
    }
    var available = Object.create(null);
    available.default = { id: 'default', scripts: [], styles: [] };
    providers.forEach(function (provider) { available[provider.id] = provider; });
    var selected = available[configured] ? configured : 'default';
    var formatField = document.getElementById('fContentFormat');
    options.getFormat = function () { return formatField ? formatField.value : 'markdown'; };
    options.setFormat = function (format) {
      if (formatField && (format === 'html' || format === 'markdown' || format === 'blocks')) formatField.value = format;
    };
    var isNewContent = options.newContent === true || (formatField && formatField.dataset.editorNew === '1');
    var initialFormat = options.getFormat();
    var selectedFormat = available[selected] && available[selected].format || 'markdown';
    // A new empty document takes the configured editor's native format. Existing
    // documents keep their stored format, even when a different editor is active.
    var adoptedFormat = isNewContent && !options.field.value.trim() && selected !== 'default';
    if (adoptedFormat) {
      options.setFormat(selectedFormat);
    }
    // HTML 编辑器可以把已有 Markdown 先转换成可视内容；块编辑器可以把已有
    // Markdown / HTML 先转换成块文档。只有作者实际修改后才由编辑器通过 sync()
    // 切换格式。反向把 HTML 交给 Markdown 编辑器仍然不安全，因此保留核心源码编辑器兜底。
    var incompatible = selected !== 'default' && selectedFormat !== options.getFormat()
      && !(selectedFormat === 'html' && options.getFormat() === 'markdown')
      && !(selectedFormat === 'blocks' && (options.getFormat() === 'markdown' || options.getFormat() === 'html'))
      && (options.field.value.trim() || !isNewContent);
    if (incompatible) selected = 'default';

    function message(text) {
      if (status) { status.textContent = text; status.hidden = !text; }
    }
    function sync(value, format) {
      if (formatField && (format === 'html' || format === 'markdown' || format === 'blocks')) formatField.value = format;
      options.field.value = value;
      options.field.dispatchEvent(new Event('input', { bubbles: true }));
      if (typeof options.onChange === 'function') options.onChange(value);
    }
    options.setBusy = function (busy) {
      uploads = Math.max(0, uploads + (busy ? 1 : -1));
      syncMediaBusy();
    };
    options.isBusy = function () { return changing || uploads > 0; };
    function syncMediaBusy() {
      if (media) media.disabled = options.isBusy() || !!media.closest('.admin-markdown-editor.is-preview');
    }
    function restoreMedia() {
      if (!media || !mediaParent) return;
      mediaParent.insertBefore(media, mediaNext && mediaNext.parentNode === mediaParent ? mediaNext : null);
      media.className = mediaClass;
      mediaParent.hidden = mediaParentHidden;
    }
    function fallback() {
      options.mount.replaceChildren();
      options.field.hidden = false;
      options.field.classList.add('admin-editor-fallback');
      return {
        getValue: function () { return options.field.value; },
        insert: function (text) { options.field.setRangeText(text, options.field.selectionStart, options.field.selectionEnd, 'end'); sync(options.field.value); },
        insertSelection: function (text) { options.field.setRangeText(text, options.field.selectionStart, options.field.selectionEnd, 'end'); sync(options.field.value); },
        insertHtml: function (html) { options.field.setRangeText(html, options.field.selectionStart, options.field.selectionEnd, 'end'); sync(options.field.value); },
        insertAfterSelection: function (text) { options.field.setRangeText(text, options.field.selectionEnd, options.field.selectionEnd, 'end'); sync(options.field.value); },
        replaceAll: function (text) { options.field.value = String(text == null ? '' : text); sync(options.field.value); },
        getSelection: function () {
          var start = options.field.selectionStart || 0;
          var end = options.field.selectionEnd || start;
          return { text: options.field.value.slice(start, end), start: start, end: end, format: options.getFormat() };
        },
        focus: function () { options.field.focus(); },
        destroy: function () { options.field.hidden = true; }
      };
    }
    function createDefault() {
      // HTML bodies need a source editor. Showing them through the Markdown
      // preview would imply a format conversion even though the hidden format
      // field remains HTML. Blocks documents are JSON source until the block
      // editor plugin is active, so they also use the source fallback.
      if (options.getFormat() === 'html' || options.getFormat() === 'blocks') return fallback();
      options.field.hidden = true;
      var editor = window.PAFISH_MARKDOWN_EDITOR ? window.PAFISH_MARKDOWN_EDITOR.init(Object.assign({}, options, { onChange: sync })) : fallback();
      var group = options.mount.querySelector('.admin-markdown-insert-group');
      if (media && group) {
        media.className = 'admin-markdown-tool admin-markdown-media';
        group.appendChild(media);
        group.classList.add('has-external-media');
        group.hidden = false;
        mediaParent.hidden = true;
      }
      return editor;
    }
    function currentValue() {
      if (instance && typeof instance.getValue === 'function') options.field.value = instance.getValue();
      return options.field.value;
    }
    function replace(id) {
      if (changing || uploads > 0) return Promise.resolve(false);
      changing = true;
      var mediaButton = document.querySelector('[data-editor-media]');
      if (mediaButton) mediaButton.disabled = true;
      options.mount.setAttribute('aria-busy', 'true');
      message(id === 'default' ? '' : window.pafishT("js.loading_editor"));
      var provider = available[id] || available.default;
      // Dynamic scripts with async=false download together and execute in insertion
      // order. Dependencies stay ordered without paying a full round trip per file.
      var sequence = Promise.all(provider.styles.map(function (url) { return asset(url, true); })
        .concat(provider.scripts.map(function (url) { return asset(url, false); })));
      return sequence.then(function () {
        // Keep the old editor editable while downloading, and read its latest value now.
        currentValue();
        restoreMedia();
        if (instance && instance.destroy) instance.destroy();
        instance = null;
        options.mount.replaceChildren();
        options.field.hidden = true;
        var factory = id === 'default' ? createDefault : factories[id];
        if (!factory) throw new Error(window.pafishT("js.the_editor_could_not_start_the_default_editor"));
        var controller = new AbortController();
        var timeout;
        var expired = false;
        var boot = Promise.resolve().then(function () {
          return factory(Object.assign({}, options, { onChange: sync, signal: controller.signal, format: options.getFormat() }));
        }).then(function (editor) {
          if (expired) { if (editor && editor.destroy) editor.destroy(); throw new Error(window.pafishT("js.editor_startup_timed_out")); }
          return editor;
        });
        return Promise.race([boot, new Promise(function (_, reject) {
          timeout = setTimeout(function () { expired = true; controller.abort(); reject(new Error(window.pafishT("js.editor_startup_timed_out_the_default_editor_has"))); }, 20000);
        })]).finally(function () { clearTimeout(timeout); });
      }).then(function (editor) {
        if (!editor || typeof editor.getValue !== 'function' || typeof editor.destroy !== 'function') throw new Error(window.pafishT("js.the_editor_interface_is_incomplete"));
        instance = editor;
        selected = id;
        message('');
        notifyReady();
        return true;
      }).catch(function (error) {
        restoreMedia();
        if (instance && instance.destroy) instance.destroy();
        // An empty new document adopted the plugin's format before startup.
        // Undo that choice on failure so the default Markdown toolbar can boot.
        // Existing bodies and any content produced during startup keep their format.
        if (adoptedFormat && !options.field.value.trim()) options.setFormat(initialFormat);
        instance = createDefault();
        selected = 'default';
        message((provider.label ? provider.label + ': ' : '') + (error.message || window.pafishT("js.unable_to_load_the_editor_the_default_editor")));
        if (window.console && typeof window.console.warn === 'function') {
          window.console.warn('[pafish editor] ' + id, error.assetUrl || error.message);
        }
        notifyReady();
        return false;
      }).then(function (ok) {
        changing = false;
        syncMediaBusy();
        options.mount.removeAttribute('aria-busy');
        return ok;
      });
    }
    var media = document.querySelector('[data-editor-media]');
    var mediaParent = media && media.parentNode;
    var mediaNext = media && media.nextSibling;
    var mediaClass = media && media.className;
    var mediaParentHidden = mediaParent && mediaParent.hidden;
    var mediaRequest = null;
    var openMedia = options.onMedia;
    options.onMedia = function (request) {
      cancelMedia();
      mediaRequest = request && (typeof request.onSelect === 'function' || typeof request.onSelectMany === 'function') ? request : null;
      if (typeof openMedia === 'function') openMedia(mediaRequest);
    };
    function cancelMedia() {
      var request = mediaRequest; mediaRequest = null;
      if (request && request.onCancel) request.onCancel();
    }
    if (media && typeof openMedia === 'function') media.addEventListener('click', function () { options.onMedia(); });
    if (media) media.addEventListener('mousedown', function (event) {
      if (media.closest('.admin-markdown-toolbar')) event.preventDefault();
    });
    var mediaModal = document.getElementById('mediaModal');
    if (mediaModal) new MutationObserver(function () { if (mediaModal.hidden) cancelMedia(); }).observe(mediaModal, {attributes: true, attributeFilter: ['hidden']});
    options.externalMedia = true;
    options.onMediaUploaded = insertMedia;
    var ready = replace(selected).then(function (ok) {
      if (ok && incompatible) message(window.pafishT("js.this_content_format_does_not_match_the_active"));
      return ok;
    });
    function insertMedia(url, mime, name, metadata) {
      var markdown = window.PafishEditors.mediaMarkdown(url, mime, name, metadata);
      if (changing || !instance) return;
      if (mediaRequest) {
        var request = mediaRequest;
        if (request.onSelectMany) return false;
        if (request.imagesOnly && String(mime).indexOf('image/') !== 0) return false;
        if (request.onSelect(url, mime, name, metadata) === false) return false;
        mediaRequest = null;
        return true;
      }
      if (options.getFormat() === 'blocks' || available[selected].format === 'blocks') {
        if (typeof instance.insertMedia === 'function') instance.insertMedia(url, mime, name, metadata);
        return;
      }
      if (options.getFormat() === 'html' || available[selected].format === 'html') {
        var node = document.createElement(String(mime).indexOf('image/') === 0 ? 'img' : 'a');
        if (node.tagName === 'IMG') { node.src = url; node.alt = metadata && typeof metadata.alt === 'string' ? metadata.alt : name || ''; }
        else { node.href = url; node.textContent = name || window.pafishT("js.download_attachment"); }
        var html = '<p>' + node.outerHTML + '</p>';
        if (typeof instance.insertHtml === 'function') instance.insertHtml(html);
        else instance.insert(html);
      } else instance.insert(markdown);
    }
    return {
      ready: ready,
      collaboration: function () { return instance && instance.collaboration && instance.collaboration(); },
      saved: function (payload, version) { if (instance && instance.saved) instance.saved(payload, version); },
      isReady: function () { return !changing && uploads === 0 && !!instance; },
      getValue: currentValue,
      insert: function (text) {
        if (changing || !instance) return;
        if (typeof instance.insert === 'function') instance.insert(text);
        else if (typeof instance.insertValue === 'function') instance.insertValue(text);
        else if (typeof instance.insertSelection === 'function') instance.insertSelection(text);
      },
      insertSelection: function (text) {
        if (changing || !instance) return;
        if (typeof instance.insertSelection === 'function') instance.insertSelection(text);
        else if (typeof instance.insertValue === 'function') instance.insertValue(text);
        else if (typeof instance.insert === 'function') instance.insert(text);
      },
      insertMedia: insertMedia,
      insertGallery: function (images) {
        if (changing || !instance || !mediaRequest || !mediaRequest.onSelectMany || !images.length) return false;
        if (images.some(function (item) { return !imageUrl(item.url); })) return false;
        if (mediaRequest.onSelectMany(images) === false) return false;
        mediaRequest = null;
        return true;
      },
      cancelMedia: cancelMedia,
      focus: function () { if (instance && instance.focus) instance.focus(); },
      getSelection: function () {
        if (instance && typeof instance.getSelection === 'function') return instance.getSelection();
        return { text: '', start: 0, end: 0, format: options.getFormat() };
      },
      insertHtml: function (html) { if (!changing && instance) { if (typeof instance.insertHtml === 'function') instance.insertHtml(html); else instance.insert(html); } },
      insertAfterSelection: function (text) { if (!changing && instance) { if (typeof instance.insertAfterSelection === 'function') instance.insertAfterSelection(text); else if (typeof instance.insert === 'function') instance.insert(text); } },
      replaceAll: function (text) {
        if (changing || !instance) return false;
        var value = String(text == null ? '' : text);
        if (typeof instance.replaceAll === 'function') instance.replaceAll(value);
        else if (typeof instance.setValue === 'function') instance.setValue(value);
        else return false;
        return true;
      },
      selected: function () { return selected; }
    };
  }

  function imageUrl(value) {
    var url = String(value || '').trim();
    if (!url || url.length > 2048 || /[\\\u0000-\u001f\u007f]/.test(url) || /^\/\//.test(url)) return null;
    if (!/^https?:\/\//i.test(url) && url.charAt(0) !== '/') return null;
    try {
      var parsed = new URL(url, 'https://pafish.invalid');
      if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null;
      if (url.charAt(0) === '/' && /^\/\//.test(parsed.pathname)) return null;
      return url.charAt(0) === '/' ? parsed.pathname + parsed.search + parsed.hash : parsed.href;
    } catch (error) { return null; }
  }

  function bindImageUrl(modal, onSelect) {
    var form = modal && modal.querySelector('[data-media-url-form]');
    if (!form) return null;
    var input = form.querySelector('[name="url"]');
    var alt = form.querySelector('[name="alt"]');
    var error = form.querySelector('[data-media-url-error]');
    function clearError() {
      error.hidden = true;
      error.textContent = '';
      input.removeAttribute('aria-invalid');
    }
    input.addEventListener('input', clearError);
    form.addEventListener('submit', function (event) {
      event.preventDefault();
      event.stopPropagation();
      clearError();
      var url = imageUrl(input.value);
      if (!url) {
        error.textContent = window.pafishT('js.enter_an_http_https_image_url_or_a');
        error.hidden = false;
        input.setAttribute('aria-invalid', 'true');
        input.focus();
        return;
      }
      onSelect(url, 'image/*', alt.value.trim(), { alt: alt.value.trim() });
    });
    return { reset: function () { form.reset(); clearError(); } };
  }

  // One ordered selection across library pages, uploads and URL entries. Only confirm edits the document.
  function galleryPicker(modal, close) {
    var footer = modal.querySelector('[data-gallery-selection]');
    var strip = footer.querySelector('[data-gallery-strip]');
    var count = footer.querySelector('[data-gallery-count]');
    var confirm = footer.querySelector('[data-gallery-confirm]');
    var urlForm = modal.querySelector('[data-media-url-form]');
    var urlButton = urlForm.querySelector('button[type=submit]');
    var selected = new Map(), max = 0, min = 1, busy = false;
    function mark() {
      if (!max) return;
      var keys = Array.from(selected.keys());
      modal.querySelectorAll('[data-lib-pick]').forEach(function (button) {
        var index = keys.indexOf(button.dataset.libPick);
        button.setAttribute('aria-pressed', String(index >= 0));
        button.disabled = index < 0 && selected.size >= max;
        button.dataset.order = String(index + 1);
      });
    }
    function render() {
      mark();
      confirm.disabled = busy || selected.size < min;
      count.textContent = window.pafishT(selected.size < min && min > 1 ? 'js.gallery_min' : 'js.gallery_count',
        {count:selected.size, max:max});
      strip.replaceChildren();
      selected.forEach(function (item, url) {
        var remove = document.createElement('button'), img = document.createElement('img');
        remove.type = 'button';
        remove.title = window.pafishT('js.gallery_remove', {index:strip.childElementCount + 1});
        remove.setAttribute('aria-label', remove.title);
        img.src = url; img.alt = item.alt; img.referrerPolicy = 'no-referrer';
        remove.append(img); strip.append(remove);
        remove.onclick = function () { selected.delete(url); render(); };
      });
      strip.scrollLeft = strip.scrollWidth;
    }
    function add(url, metadata, toggle) {
      if (!max) return false;
      if (!imageUrl(url)) { count.textContent = window.pafishT('js.invalid_media_url'); return true; }
      if (toggle && selected.has(url)) selected.delete(url);
      else if (!selected.has(url) && selected.size >= max) {
        count.textContent = window.pafishT('js.gallery_limit', {max:max}); return true;
      } else selected.set(url, {url:url, alt:metadata && metadata.alt || '', caption:''});
      render();
      if (metadata && !urlForm.hidden) urlForm.reset();
      return true;
    }
    confirm.onclick = function () {
      if (!busy && max && selected.size >= min && window.__pafishEditor.insertGallery(Array.from(selected.values()))) close();
    };
    return {
      open: function (request) {
        selected.clear();
        max = request && request.onSelectMany ? Math.min(30, request.max || 30) : 0;
        min = request && request.min === 2 ? 2 : 1;
        modal.querySelector('#mediaFile').multiple = !!max;
        footer.hidden = !max;
        urlButton.textContent = window.pafishT(max ? 'js.gallery_add' : 'js.insert');
        confirm.textContent = window.pafishT(min === 2 ? 'js.gallery_create' : 'js.gallery_add');
        if (max) render();
        else strip.replaceChildren();
      },
      mark:mark, add:add,
      upload: async function (files, uploadFile, pick, hint) {
        var batch = Array.from(files).slice(0, max || 1);
        if (max && files.length > max - selected.size) throw Error(window.pafishT('js.gallery_limit', {max:max}));
        if (max && batch.some(function (file) { return !file.type.startsWith('image/'); })) throw Error(window.pafishT('js.choose_an_image_file'));
        busy = true; confirm.disabled = true;
        try {
          for (var i = 0; i < batch.length; i++) {
            if (max) hint.textContent = window.pafishT('js.uploading') + ' ' + (i + 1) + ' / ' + batch.length;
            var file = batch[i], data = await uploadFile(file);
            if (modal.hidden) break;
            pick(data.url, data.mime, data.originalName || file.name, max ? data : undefined);
          }
        } finally { busy = false; confirm.disabled = selected.size < min; }
      }
    };
  }

  window.PafishEditors = {
    galleryPicker: galleryPicker,
    register: function (id, factory) { if (/^[a-z0-9_-]{1,50}$/.test(id) && id !== 'default' && typeof factory === 'function') factories[id] = factory; },
    init: init,
    bindImageUrl: bindImageUrl,
    query: function (url, params) { return url + (url.indexOf('?') >= 0 ? '&' : '?') + params.toString(); },
    mediaMarkdown: function (url, mime, name, metadata) {
      var safeUrl = String(url || '');
      if (!/^(?:https?:\/\/|\/(?!\/))/.test(safeUrl) || /[\\\u0000-\u001f\u007f]/.test(safeUrl)) throw new Error(window.pafishT("js.invalid_media_url"));
      safeUrl = safeUrl.replace(/[\s()<>]/g, function (c) { return c === '(' ? '%28' : c === ')' ? '%29' : encodeURIComponent(c); });
      var label = metadata && typeof metadata.alt === 'string' ? metadata.alt : (String(name || window.pafishT("js.media")).replace(/\.[^.]+$/, '') || window.pafishT("js.media"));
      label = label.replace(/[\r\n]/g, ' ').replace(/[\\[\]]/g, '\\$&');
      return (String(mime).indexOf('image/') === 0 ? '![' : '[') + label + '](' + safeUrl + ')';
    }
  };
})();
