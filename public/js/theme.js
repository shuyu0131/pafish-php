/**
 * pafish 亮暗主题切换
 * - localStorage 记忆用户选择（light / dark），未选择时跟随系统 prefers-color-scheme
 * - .dark 类加到 <html> 上，配合 CSS 变量双色组
 * - head 内联脚本（header.php）负责首帧防闪烁，本文件负责交互
 */
(function () {
  "use strict";
  var STORAGE_KEY = "pafish-theme";
  var mq = window.matchMedia ? window.matchMedia("(prefers-color-scheme: dark)") : { matches: false };

  function stored() {
    try {
      return localStorage.getItem(STORAGE_KEY);
    } catch (e) {
      return null;
    }
  }

  function resolved() {
    var s = stored();
    if (s === "light" || s === "dark") return s;
    return mq.matches ? "dark" : "light";
  }

  function apply() {
    var dark = resolved() === "dark";
    document.documentElement.classList.toggle("dark", dark);
    return dark;
  }

  apply();

  // 桌面端顶栏与移动端顶栏各渲染一个 .theme-toggle，全部绑定并同步状态
  // （querySelector 只取第一个会导致移动端按钮无反应）
  var toggles = document.querySelectorAll(".theme-toggle");
  if (!toggles.length) return;

  var icons = [];
  for (var i = 0; i < toggles.length; i++) {
    toggles[i].hidden = false;
    icons.push(toggles[i].querySelector(".theme-toggle-icon"));
  }
  // lucide Moon/Sun 内联 SVG（与后端 admin_icon() 输出同款，避免依赖图标字体/CDN）
  var SVG_MOON = '<svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>';
  var SVG_SUN = '<svg xmlns="http://www.w3.org/2000/svg" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/></svg>';

  function render() {
    var isDark = resolved() === "dark";
    var label = isDark ? "切换到亮色" : "切换到暗色";
    for (var i = 0; i < toggles.length; i++) {
      toggles[i].setAttribute("aria-label", label);
      toggles[i].setAttribute("title", label);
      if (icons[i]) icons[i].innerHTML = isDark ? SVG_SUN : SVG_MOON;
    }
  }

  render();

  for (var i = 0; i < toggles.length; i++) {
    toggles[i].addEventListener("click", function () {
      var next = resolved() === "dark" ? "light" : "dark";
      try {
        localStorage.setItem(STORAGE_KEY, next);
      } catch (e) { /* 隐私模式等场景忽略 */ }
      apply();
      render();
    });
  }

  // 未手动选择时跟随系统切换
  function followSystemTheme() {
    var s = stored();
    if (s !== "light" && s !== "dark") {
      apply();
      render();
    }
  }
  if (mq.addEventListener) {
    mq.addEventListener("change", followSystemTheme);
  } else if (mq.addListener) {
    mq.addListener(followSystemTheme);
  }
})();

/**
 * 文章图片放大预览：
 * 普通图片单独放大，图集只在自身的图片之间切换。
 */
(function () {
  "use strict";
  var overlay = null;

  function close() {
    if (!overlay) return;
    overlay.remove();
    overlay = null;
  }

  function open(src, alt) {
    close();
    overlay = document.createElement("div");
    overlay.className = "img-zoom";
    overlay.setAttribute("role", "dialog");
    overlay.setAttribute("aria-label", "图片预览");
    overlay.addEventListener("click", close);
    var img = document.createElement("img");
    img.src = src;
    img.alt = alt || "";
    img.addEventListener("click", function (e) { e.stopPropagation(); });
    overlay.appendChild(img);
    document.body.appendChild(overlay);
  }

  function galleryButton(label, icon, action) {
    var btn = document.createElement('button');
    btn.type = 'button'; btn.title = label; btn.setAttribute('aria-label', label);
    var glyph = document.createElement('i'); glyph.className = 'ri-' + icon + '-line'; glyph.setAttribute('aria-hidden', 'true');
    btn.append(glyph); btn.onclick = action;
    return btn;
  }

  function galleryGestures(container, step) {
    container.addEventListener('keydown', function (e) {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      e.preventDefault(); step(e.key === 'ArrowLeft' ? -1 : 1);
    });
    var start;
    container.addEventListener('touchstart', function (e) { start = e.touches.length === 1 ? e.touches[0] : null; }, {passive:true});
    container.addEventListener('touchcancel', function () { start = null; });
    container.addEventListener('touchend', function (e) {
      if (!start || e.touches.length) return;
      var dx = e.changedTouches[0].clientX - start.clientX;
      var dy = e.changedTouches[0].clientY - start.clientY;
      start = null;
      if (Math.abs(dx) > Math.max(45, Math.abs(dy) * 1.5)) step(dx < 0 ? 1 : -1);
    }, {passive:true});
  }

  // Without scripting, all photos stay in the ordinary grid.
  var carousels = new WeakMap();
  document.querySelectorAll('.md-content .pf-block--gallery.pf-gallery--carousel').forEach(function (gallery) {
    var cells = Array.from(gallery.querySelectorAll('.pf-gallery__item'));
    if (cells.length < 2) return;
    var current = 0;
    var nav = document.createElement('div');
    nav.className = 'pf-gallery-nav';
    var count = document.createElement('span');
    count.setAttribute('aria-live', 'polite');
    function select(index) {
      var focused = cells[current].contains(document.activeElement);
      current = (index + cells.length) % cells.length;
      cells.forEach(function (cell, i) { cell.hidden = i !== current; });
      count.textContent = (current + 1) + ' / ' + cells.length;
      if (focused) cells[current].querySelector('img').focus({preventScroll:true});
    }
    function move(delta) { select(current + delta); }
    nav.append(galleryButton('上一张', 'arrow-left-s', function () { move(-1); }), count,
      galleryButton('下一张', 'arrow-right-s', function () { move(1); }));
    gallery.append(nav);
    gallery.setAttribute('aria-label', '图片轮播');
    gallery.classList.add('is-ready');
    galleryGestures(gallery, move);
    carousels.set(gallery, select);
    select(0);
  });

  function openGallery(source) {
    var gallery = source.closest('.pf-block--gallery');
    var items = Array.from(gallery.querySelectorAll('.pf-gallery__item img'));
    var index = items.indexOf(source);
    var dialog = document.createElement('dialog');
    if (index < 0 || !dialog.showModal) return open(source.src, source.alt);
    dialog.className = 'pf-gallery-viewer';
    dialog.setAttribute('aria-label', '图集预览');
    var image = document.createElement('img');
    var caption = document.createElement('div');
    var counter = document.createElement('span');
    caption.setAttribute('aria-live', 'polite');
    function show(step) {
      index = (index + step + items.length) % items.length;
      var item = items[index];
      image.src = item.currentSrc || item.src;
      image.alt = item.alt;
      caption.textContent = item.closest('.pf-gallery__item').querySelector('.pf-gallery__caption')?.textContent || '';
      counter.textContent = (index + 1) + ' / ' + items.length;
      caption.prepend(counter);
    }
    var exit = galleryButton('关闭图集', 'close', function () { dialog.close(); });
    exit.className = 'pf-gallery-close';
    dialog.append(exit, image, caption);
    if (items.length > 1) {
      var prev = galleryButton('上一张', 'arrow-left-s', function () { show(-1); });
      var next = galleryButton('下一张', 'arrow-right-s', function () { show(1); });
      prev.className = 'pf-gallery-prev'; next.className = 'pf-gallery-next';
      dialog.append(prev, next);
      galleryGestures(dialog, show);
    }
    dialog.onclick = function (e) { if (e.target === dialog) dialog.close(); };
    dialog.onclose = function () {
      dialog.remove();
      var select = carousels.get(gallery);
      if (select) select(index);
      (select ? items[index] : source).focus({preventScroll:true});
    };
    show(0); document.body.append(dialog); dialog.showModal();
  }

  document.querySelectorAll('.md-content .pf-block--gallery .pf-gallery__item img').forEach(function (image) {
    image.tabIndex = 0; image.setAttribute('role', 'button');
    image.setAttribute('aria-label', image.alt ? '查看大图：' + image.alt : '查看大图');
    image.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); openGallery(image); }
    });
  });

  document.addEventListener("click", function (e) {
    var img = e.target.closest ? e.target.closest(".md-content img") : null;
    if (!img || !img.src || img.closest('a')) return;
    if (img.closest('.pf-block--gallery')) openGallery(img);
    else open(img.src, img.alt);
  });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape") close();
  });
})();
