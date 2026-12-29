<?php
/**
 * 媒体库：
 * 变量：$items $total $page $pages $q $type $date
 * 工具栏：搜索（500ms 防抖）/ 5 类筛选 / 上传媒体（多选顺序上传）/ 添加外部资源
 * 网格卡片：缩略图（图片 object-contain，非图片类型图标+扩展名徽标）、外链徽标、
 *          文件名、宽×高 · 大小 · 时间、复制 URL / 新窗口 / 删除
 * 分页：上一页/下一页 + 当前页 ±2 窗口
 */
$kindOf = function (array $u): string {
    $url = (string) ($u['url'] ?? '');
    $ext = strtolower(pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
    if (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)) return 'image';
    if (in_array($ext, ['mp4', 'webm', 'mov', 'mkv'], true)) return 'video';
    if (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a', 'flac'], true)) return 'audio';
    if (in_array($ext, ['zip', 'rar', '7z', 'tar', 'gz'], true)) return 'archive';
    $mime = (string) ($u['mime'] ?? '');
    if (str_starts_with($mime, 'image/')) return 'image';
    if (str_starts_with($mime, 'video/')) return 'video';
    if (str_starts_with($mime, 'audio/')) return 'audio';
    if (str_contains($mime, 'zip') || str_contains($mime, 'compressed')) return 'archive';
    return 'doc';
};
$kindIcon = ['image' => 'image', 'video' => 'file-video', 'audio' => 'file-audio', 'archive' => 'file-archive', 'doc' => 'file-text'];
$formatSize = function (int $size): string {
    if ($size <= 0) return t('admin.external');
    if ($size < 1024) return $size . ' B';
    if ($size < 1048576) return round($size / 1024, 1) . ' KB';
    return round($size / 1048576, 2) . ' MB';
};
$filters = [
    '' => t('common.all'), 'image' => t('common.image'), 'doc' => t('admin.document'), 'archive' => t('admin.archive'), 'audio' => t('admin.audio'), 'video' => t('admin.video'),
];
$view = (($_GET['view'] ?? 'grid') === 'list') ? 'list' : 'grid';
$date = $date ?? '';
$per = (int) ($per ?? 48);
$mediaBase = url_to('/admin/uploads');
$hasFilters = $q !== '' || $type !== '' || $date !== '';
$pageUrl = static function (array $changes) use ($mediaBase, $q, $type, $date, $view, $per): string {
    $params = $changes + compact('q', 'type', 'date', 'view', 'per');
    if ($params['view'] === 'grid') unset($params['view']);
    if ($params['per'] === 48) unset($params['per']);
    if (($params['page'] ?? 1) <= 1) unset($params['page']);
    $query = http_build_query(array_filter($params, static fn ($v) => $v !== ''));
    return $mediaBase . ($query === '' ? '' : (str_contains($mediaBase, '?') ? '&' : '?') . $query);
};
$pageCsrf = csrf_token();
$accept = 'image/*,.svg,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.md,.csv,.zip,.rar,.7z,.tar,.gz,.mp3,.wav,.ogg,.m4a,.flac,.mp4,.webm,.mov,.mkv';
?>
<div class="admin-stack admin-detail-page admin-media-page">
  <div class="admin-page-head">
    <div>
      <h1 class="admin-h1"><?= e(t('admin.media_library')) ?></h1>
      <p class="admin-page-sub"><?= (int) $total ?> <?= e(t('admin.media_files')) ?></p>
    </div>
    <div class="admin-head-actions">
<button type="button" class="btn btn-outline" id="btnAddExternal" title="<?= e(t('admin.add_external_resource')) ?>" aria-label="<?= e(t('admin.add_external_resource')) ?>"><?= admin_icon('link', 15) ?><span><?= e(t('admin.add_external_resource')) ?></span></button>
<button type="button" class="btn btn-primary" id="btnUploadMedia"><?= admin_icon('upload', 15) ?><span id="btnUploadLabel"><?= e(t('admin.upload_media')) ?></span></button>
<?php if ($canRebuildReferences ?? false): ?>
      <?php /* 重建引用是低频维护动作，和「上传/外部地址」并排会稀释主操作；
               收进「更多」，只有引用尚未建立时才在页面上单独提示（见下方 status）。 */ ?>
      <details class="admin-media-maintenance">
        <summary class="btn btn-ghost list-more" aria-label="<?= e(t('admin.more_actions')) ?>">
          <span class="media-more-label"><?= e(t('admin.more_actions')) ?><?= admin_icon('chevron-down', 14) ?></span>
          <span class="media-more-icon"><?= admin_icon('ellipsis', 20) ?></span>
        </summary>
        <div class="admin-media-maintenance-menu">
          <button type="button" class="btn btn-ghost btn-sm" id="btnRebuildReferences"><?= e(t('admin.rebuild_media_references')) ?></button>
        </div>
      </details>
<?php endif; ?>
</div>
  </div>

  <?php if (!($referencesReady ?? true)): ?>
    <p role="status"><?= e(t('admin.media_references_must_be_rebuilt_before_files_can')) ?></p>
  <?php endif; ?>
  <div class="admin-media-toolbar">
    <div class="admin-media-query">
      <div class="admin-filter-search admin-media-search">
        <?= admin_icon('search', 16) ?>
        <input type="search" class="input" id="mediaQ" aria-label="<?= e(t('admin.search_filenames')) ?>" placeholder="<?= e(t('admin.search_filenames')) ?>" value="<?= e($q) ?>" autocomplete="off">
      </div>
      <input type="date" class="input admin-media-date" id="mediaDate" value="<?= e($date) ?>" title="<?= e(t('admin.filter_by_date')) ?>" aria-label="<?= e(t('admin.filter_by_date')) ?>">
    </div>
    <button class="admin-icon-btn media-filter-toggle" type="button" aria-label="<?= e(t('admin.filter')) ?>" aria-expanded="<?= $date !== '' || $type !== '' ? 'true' : 'false' ?>" hidden>
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M3 6h18M6 12h12M9 18h6"/></svg>
    </button>
    <div class="admin-media-filters">
      <?php foreach ($filters as $val => $label): ?>
        <a class="admin-media-filter <?= $type === $val ? 'active' : '' ?>" href="<?= e($pageUrl(['type' => $val])) ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
    </div>
    <div class="admin-media-view-toggle" role="group" aria-label="<?= e(t('admin.media_view')) ?>">
      <a class="admin-icon-btn<?= $view === 'grid' ? ' active' : '' ?>"<?= $view === 'grid' ? ' aria-current="page"' : '' ?> href="<?= e($pageUrl(['view' => 'grid', 'page' => $page])) ?>" title="<?= e(t('admin.grid_view')) ?>" aria-label="<?= e(t('admin.grid_view')) ?>"><?= admin_icon('dashboard', 15) ?></a>
      <a class="admin-icon-btn<?= $view === 'list' ? ' active' : '' ?>"<?= $view === 'list' ? ' aria-current="page"' : '' ?> href="<?= e($pageUrl(['view' => 'list', 'page' => $page])) ?>" title="<?= e(t('admin.list_view')) ?>" aria-label="<?= e(t('admin.list_view')) ?>"><?= admin_icon('list', 15) ?></a>
    </div>
    <input type="file" id="mediaFiles" multiple hidden accept="<?= e($accept) ?>">
  </div>
  <div class="admin-upload-progress" id="mediaUploadProgress" hidden aria-live="polite">
    <div class="admin-upload-progress-head"><span id="mediaUploadProgressLabel"><?= e(t('admin.preparing_upload')) ?></span><strong id="mediaUploadProgressValue">0%</strong></div>
    <div class="admin-upload-progress-track"><span id="mediaUploadProgressBar"></span></div>
  </div>

  <?php if ($items === []): ?>
    <div class="admin-empty-list">
      <?= admin_icon('image', 32) ?>
      <p><?= $hasFilters ? t('admin.no_media_matches_the_current_filters') : t('admin.no_media_yet') ?></p>
      <?php if ($hasFilters): ?>
        <a class="btn btn-outline btn-sm" href="<?= e($pageUrl(['type' => '', 'q' => '', 'date' => ''])) ?>"><?= e(t('admin.clear_filters')) ?></a>
      <?php endif; ?>
    </div>
  <?php else: ?>
    <?php if ($view === 'grid'): ?>
    <div class="admin-media-grid">
      <?php foreach ($items as $u): ?>
        <?php $kind = $kindOf($u); $isExternal = !str_contains((string) $u['url'], '/uploads/');
              $ext = strtolower(pathinfo((string) parse_url((string) $u['url'], PHP_URL_PATH), PATHINFO_EXTENSION)); ?>
        <div class="admin-media-card" data-media-id="<?= (int) $u['id'] ?>">
          <div class="admin-media-thumb">
            <?php if ($kind === 'image'): ?>
              <img src="<?= e($u['url']) ?>" alt="" loading="lazy">
            <?php else: ?>
              <span class="admin-media-kind"><?= admin_icon($kindIcon[$kind], 30) ?></span>
              <span class="admin-media-ext"><?= e(strtoupper($ext !== '' ? $ext : 'LINK')) ?></span>
            <?php endif; ?>
            <?php if ($isExternal): ?>
              <span class="admin-media-external"><?= admin_icon('globe', 11) ?><?= e(t('admin.external_link')) ?></span>
            <?php endif; ?>
          </div>
          <div class="admin-media-info">
            <p class="admin-media-name" title="<?= e($u['original_name']) ?>"><?= e($u['original_name']) ?></p>
            <p class="admin-media-meta">
              <?php if ($u['width'] !== null && $u['height'] !== null): ?><?= (int) $u['width'] ?>×<?= (int) $u['height'] ?> · <?php endif; ?>
              <?= $formatSize((int) $u['size']) ?><span class="media-extra"><?= e(format_date($u['created_at'], 'yyyy-MM-dd HH:mm')) ?> <?= e(t('admin.references')) ?> <?= (int) ($u['usage_count'] ?? 0) ?> <?= e(t('admin.times')) ?></span>
            </p>
            <div class="admin-media-ops">
              <button type="button" class="admin-icon-btn" data-copy-url="<?= e(absolute_url($u['url'])) ?>" title="<?= e(t('admin.copy_full_url_including_domain')) ?>"><?= admin_icon('copy', 14) ?></button>
              <a class="admin-icon-btn" href="<?= e($u['url']) ?>" target="_blank" rel="noopener" title="<?= e(t('admin.open_in_a_new_tab')) ?>"><?= admin_icon('external-link', 14) ?></a>
              <button type="button" class="admin-icon-btn admin-icon-danger" data-delete-media="<?= (int) $u['id'] ?>"
                      data-name="<?= e($u['original_name']) ?>" title="<?= e(t('common.delete')) ?>"><?= admin_icon('trash', 14) ?></button>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="admin-table-wrap admin-media-table-wrap">
      <table class="admin-table admin-media-table">
        <thead><tr><th><?= e(t('admin.file')) ?></th><th class="admin-table-secondary"><?= e(t('admin.type')) ?></th><th class="admin-table-secondary"><?= e(t('admin.size')) ?></th><th class="admin-table-secondary"><?= e(t('admin.uploaded')) ?></th><th class="admin-table-secondary"><?= e(t('admin.references_23c0e1')) ?></th><th class="admin-col-ops"><?= e(t('common.actions')) ?></th></tr></thead>
        <tbody>
          <?php foreach ($items as $u): ?>
            <?php $kind = $kindOf($u); $isExternal = !str_contains((string) $u['url'], '/uploads/'); $ext = strtolower(pathinfo((string) parse_url((string) $u['url'], PHP_URL_PATH), PATHINFO_EXTENSION)); ?>
            <tr class="admin-media-row" data-media-id="<?= (int) $u['id'] ?>">
              <td data-label="<?= e(t('admin.file')) ?>">
                <div class="admin-media-list-name"><span class="admin-media-list-icon"><?= admin_icon($kindIcon[$kind], 18) ?></span><span title="<?= e($u['original_name']) ?>"><?= e($u['original_name']) ?></span><?php if ($isExternal): ?><span class="badge"><?= e(t('admin.external_link')) ?></span><?php endif; ?></div>
                <div class="admin-table-mobile-meta">
                  <span><?= e(strtoupper($ext !== '' ? $ext : $kind)) ?></span><span><?= e($formatSize((int) $u['size'])) ?></span><span><?= e(t('admin.references_23c0e1')) ?> <?= (int) ($u['usage_count'] ?? 0) ?></span>
                  <time title="<?= e(t('admin.uploaded')) ?>" datetime="<?= e((string) $u['created_at']) ?>"><?= e(format_date($u['created_at'], 'yyyy-MM-dd HH:mm')) ?></time>
                </div>
              </td>
              <td data-label="<?= e(t('admin.type')) ?>" class="admin-table-secondary"><?= e(strtoupper($ext !== '' ? $ext : $kind)) ?></td>
              <td data-label="<?= e(t('admin.size')) ?>" class="admin-table-secondary"><?= e($formatSize((int) $u['size'])) ?></td>
              <td data-label="<?= e(t('admin.uploaded')) ?>" class="admin-media-list-date admin-table-secondary"><?= e(format_date($u['created_at'], 'yyyy-MM-dd HH:mm')) ?></td>
              <td data-label="<?= e(t('admin.references_23c0e1')) ?>" class="admin-table-secondary"><?= (int) ($u['usage_count'] ?? 0) ?></td>
              <td data-label="<?= e(t('common.actions')) ?>" class="admin-col-ops"><div class="admin-media-ops"><button type="button" class="admin-icon-btn" data-copy-url="<?= e(absolute_url($u['url'])) ?>" title="<?= e(t('admin.copy_full_url')) ?>"><?= admin_icon('copy', 14) ?></button><a class="admin-icon-btn" href="<?= e($u['url']) ?>" target="_blank" rel="noopener" title="<?= e(t('admin.open_in_a_new_tab')) ?>"><?= admin_icon('external-link', 14) ?></a><button type="button" class="admin-icon-btn admin-icon-danger" data-delete-media="<?= (int) $u['id'] ?>" data-name="<?= e($u['original_name']) ?>" title="<?= e(t('common.delete')) ?>"><?= admin_icon('trash', 14) ?></button></div></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>

    <?= admin_pagination($page, $pages, $total, static function (int $p, int $size = 48) use ($pageUrl): string {
      return $pageUrl(['page' => $p, 'per' => $size]);
    }, (int) ($per ?? 48), [24, 48, 96]) ?>
  <?php endif; ?>
</div>

<div class="admin-modal-backdrop" id="extModal" hidden>
  <form id="extForm" class="admin-modal" novalidate role="dialog" aria-modal="true" aria-label="<?= e(t('admin.add_external_resource')) ?>">
    <div class="admin-modal-head">
      <h3 class="admin-modal-title"><?= e(t('admin.add_external_resource')) ?></h3>
      <button type="button" class="admin-icon-btn" data-modal-close aria-label="<?= e(t('common.close')) ?>"><?= admin_icon('x', 16) ?></button>
    </div>
    <div class="admin-modal-body">
      <p class="admin-field-hint"><?= e(t('admin.save_the_link_without_downloading_images_can_be')) ?></p>
      <label class="admin-field">
        <span class="label"><?= e(t('admin.resource_url')) ?></span>
        <input type="url" class="input" id="extUrl" required data-modal-focus aria-describedby="extError" placeholder="https://example.com/image.png" autocomplete="off">
      </label>
      <label class="admin-field">
        <span class="label"><?= e(t('admin.display_name_optional')) ?></span>
        <input type="text" class="input" id="extName" placeholder="<?= e(t('admin.defaults_to_the_filename_in_the_url')) ?>" autocomplete="off">
      </label>
      <p class="admin-modal-error" id="extError" role="alert" hidden></p>
    </div>
    <div class="admin-modal-actions">
      <button type="button" class="btn btn-outline" data-modal-close><?= e(t('common.cancel')) ?></button>
      <button type="submit" class="btn btn-primary" id="extSave"><?= e(t('common.add')) ?></button>
    </div>
  </form>
</div>

<script>
(function () {
  var rebuildBtn = document.getElementById("btnRebuildReferences");
  if (rebuildBtn) rebuildBtn.addEventListener("click", function () {
    rebuildBtn.disabled = true;
    rebuildBtn.textContent = window.pafishT("js.rebuilding");
    post(<?= json_encode(url_to('/admin/uploads/rebuild-references')) ?>)
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (!j || !j.ok) throw new Error((j && j.error) || window.pafishT("js.unable_to_rebuild_references"));
        pafishToastReload(window.pafishT("js.media_references_rebuilt"), "success");
      })
      .catch(function (error) { pafishNotify(error.message || window.pafishT("js.unable_to_rebuild_references"), true); })
      .finally(function () { rebuildBtn.disabled = false; rebuildBtn.textContent = window.pafishT("js.rebuild_media_references"); });
  });
  var token = <?= json_encode($pageCsrf) ?>;
  function post(url, body) {
    var fd = new FormData();
    Object.keys(body || {}).forEach(function (k) { fd.append(k, body[k]); });
    fd.append("_csrf", token);
    return fetch(url, { method: "POST", body: fd, headers: { "X-Requested-With": "XMLHttpRequest" } });
  }

  // 搜索与日期筛选，保留其它筛选条件
  var qInput = document.getElementById("mediaQ");
  var dateInput = document.getElementById('mediaDate');
  var composing = false;
  var qTimer;
  function filterMedia() {
    clearTimeout(qTimer);
    var url = new URL(<?= json_encode($pageUrl(['q' => '', 'date' => ''])) ?>, location.href);
    if (qInput.value.trim()) url.searchParams.set('q', qInput.value.trim());
    if (dateInput.value) url.searchParams.set('date', dateInput.value);
    location.assign(url.href);
  }
  function queueFilter(event) {
    clearTimeout(qTimer);
    if (!composing && !event.isComposing) qTimer = setTimeout(filterMedia, 500);
  }
  qInput.addEventListener('compositionstart', function () { composing = true; clearTimeout(qTimer); });
  qInput.addEventListener('compositionend', function (event) { composing = false; queueFilter(event); });
  qInput.addEventListener('input', queueFilter);
  qInput.addEventListener('keydown', function (event) {
    if (event.key === 'Enter' && !composing && !event.isComposing) { event.preventDefault(); filterMedia(); }
  });
  dateInput.addEventListener('change', filterMedia);

  // 上传媒体：多选，逐个顺序上传，完成后刷新
  var uploadBtn = document.getElementById("btnUploadMedia");
  var uploadLabel = document.getElementById("btnUploadLabel");
  var fileInput = document.getElementById("mediaFiles");
  var progress = document.getElementById("mediaUploadProgress");
  var progressLabel = document.getElementById("mediaUploadProgressLabel");
  var progressValue = document.getElementById("mediaUploadProgressValue");
  var progressBar = document.getElementById("mediaUploadProgressBar");
  var chunkUrl = <?= json_encode(url_to('/api/upload/chunk')) ?>;
  uploadBtn.addEventListener("click", function () { fileInput.click(); });
  fileInput.addEventListener("change", function () {
    var files = Array.prototype.slice.call(fileInput.files || []);
    if (!files.length) return;
    var failed = 0;
    var i = 0;
    uploadBtn.disabled = true;
    uploadLabel.textContent = window.pafishT('js.uploading');
    if (progress) progress.hidden = false;
    function next() {
      if (i >= files.length) {
        if (progressBar) progressBar.style.width = "100%";
        if (progressValue) progressValue.textContent = "100%";
        if (failed) pafishToastReload(window.pafishT("js.upload_complete_failed") + failed + window.pafishT("js.files"), "error");
        else pafishToastReload(window.pafishT("js.file_uploaded"), "success");
        return;
      }
      var f = files[i++];
      progressLabel.textContent = i + ' / ' + files.length + ' · ' + f.name;
      progressLabel.title = f.name;
      var chunkSize = 1024 * 1024;
      var uploadId = Array.from(crypto.getRandomValues(new Uint8Array(16))).map(function (n) { return n.toString(16).padStart(2, "0"); }).join("");
      var totalChunks = Math.max(1, Math.ceil(f.size / chunkSize));
      var sent = 0;
      var fileIndex = i - 1;
      function sendChunk(index) {
        var start = index * chunkSize;
        var xhr = new XMLHttpRequest();
        xhr.open("POST", chunkUrl, true);
        xhr.setRequestHeader("X-Requested-With", "XMLHttpRequest");
        xhr.upload.onprogress = function (event) {
          if (!event.lengthComputable) return;
          var current = Math.min(f.size, sent + event.loaded);
          var overall = ((fileIndex + current / Math.max(1, f.size)) / files.length) * 100;
          var percent = Math.round(overall);
          if (progressValue) progressValue.textContent = percent + "%";
          if (progressBar) progressBar.style.width = percent + "%";
        };
        xhr.onload = function () {
          var j = null;
          try { j = JSON.parse(xhr.responseText); } catch (e) {}
          if (window.pafishSessionError && window.pafishSessionError(xhr.status, j)) {
            // Stop the queue; preserve the selected files and the current page.
            uploadBtn.disabled = false;
            uploadLabel.textContent = window.pafishT("js.upload_failed");
            if (progress) progress.hidden = true;
            return;
          }
          if (xhr.status < 200 || xhr.status >= 300 || !j || !j.ok) { failed++; next(); return; }
          sent += Math.min(chunkSize, f.size - start);
          if (index + 1 < totalChunks) sendChunk(index + 1);
          else next();
        };
        xhr.onerror = function () { failed++; next(); };
        var fd = new FormData();
        fd.append("file", f.slice(start, Math.min(start + chunkSize, f.size)), f.name);
        fd.append("upload_id", uploadId);
        fd.append("chunk_index", String(index));
        fd.append("chunk_total", String(totalChunks));
        fd.append("filename", f.name);
        fd.append("_csrf", token);
        xhr.send(fd);
      }
      sendChunk(0);
    }
    next();
  });

  async function copyUrl(url) {
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        await navigator.clipboard.writeText(url);
        return true;
      }
    } catch (_) { /* Try the legacy clipboard API. */ }
    var previous = document.activeElement;
    var text = document.createElement('textarea');
    text.value = url;
    text.readOnly = true;
    text.style.cssText = 'position:fixed;top:0;opacity:0';
    document.body.appendChild(text);
    try {
      text.select();
      return document.execCommand('copy');
    } catch (_) { return false; }
    finally { text.remove(); previous.focus({preventScroll:true}); }
  }
  document.querySelectorAll('[data-copy-url]').forEach(function (btn) {
    var icon = btn.innerHTML;
    var title = btn.title;
    var timer;
    function reset() { btn.innerHTML = icon; btn.title = title; }
    btn.addEventListener('click', async function () {
      var copied = await copyUrl(btn.dataset.copyUrl);
      clearTimeout(timer);
      if (!copied) {
        reset();
        window.pafishToast(window.pafishT('js.copy_failed'), 'error');
        return;
      }
      btn.innerHTML = <?= json_encode(admin_icon('check', 14)) ?>;
      btn.title = window.pafishT('js.copied');
      if (btn.closest('.list-actions-popup')) window.pafishToast(btn.title, 'success');
      timer = setTimeout(reset, 1500);
    });
  });

  // 删除：被引用媒体需要二次确认后强制删除
  document.querySelectorAll("[data-delete-media]").forEach(function (btn) {
    btn.addEventListener("click", function () {
      var id = btn.getAttribute("data-delete-media");
      var name = btn.getAttribute("data-name") || "";
      (window.pafishConfirm ? window.pafishConfirm(window.pafishT("js.confirm_delete_media", {name: name}), { title: window.pafishT("js.delete_media") }) : Promise.resolve(window.confirm(window.pafishT("js.confirm_delete_media", {name: name})))).then(function (ok) {
        if (!ok) return;
        return post(<?= json_encode(url_to('/admin/uploads')) ?> + "/" + id + "/delete")
        .then(function (r) { return r.json(); })
        .then(function (j) {
          if (j && j.ok) pafishToastReload(window.pafishT("js.media_deleted"), "success");
          else if (j && j.usageCount) {
            (window.pafishConfirm ? window.pafishConfirm(window.pafishT("js.confirm_force_delete_media", {n: j.usageCount}), { title: window.pafishT("js.force_delete_media") }) : Promise.resolve(window.confirm(window.pafishT("js.confirm_force_delete")))).then(function (force) {
              if (force) post(<?= json_encode(url_to('/admin/uploads')) ?> + "/" + id + "/delete", { force: "1" })
                .then(function (r) { return r.json(); })
                .then(function (forced) { if (forced && forced.ok) pafishToastReload(window.pafishT("js.media_permanently_deleted"), "success"); else pafishNotify((forced && forced.error) || window.pafishT("js.force_delete_failed"), true); })
                .catch(function () { pafishNotify(window.pafishT("js.network_error"), true); });
            });
          } else pafishNotify((j && j.error) || window.pafishT("js.delete_failed"), true);
        })
        .catch(function () { pafishNotify(window.pafishT("js.network_error"), true); });
      });
    });
  });

  // 外部资源弹窗
  var extModal = document.getElementById("extModal");
  var extUrl = document.getElementById("extUrl");
  var extName = document.getElementById("extName");
  var extError = document.getElementById("extError");
  var extForm = document.getElementById('extForm');
  var extSave = document.getElementById('extSave');
  function clearExtError() {
    extError.hidden = true;
    extUrl.removeAttribute('aria-invalid');
  }
  function setExtBusy(busy) {
    extModal.dataset.modalStatic = String(busy);
    extForm.setAttribute('aria-busy', String(busy));
    extForm.querySelectorAll('button').forEach(function (button) { button.disabled = busy; });
    extUrl.readOnly = extName.readOnly = busy;
    extSave.textContent = window.pafishT(busy ? 'common.saving' : 'common.add');
  }
  document.getElementById('btnAddExternal').addEventListener('click', function () {
    clearTimeout(qTimer);
    extForm.reset();
    clearExtError();
    extModal.hidden = false;
  });
  extForm.addEventListener('input', clearExtError);
  extForm.addEventListener('submit', async function (event) {
    event.preventDefault();
    if (extSave.disabled) return;
    clearExtError();
    var url = extUrl.value.trim();
    if (!/^https?:\/\//i.test(url) || !extUrl.validity.valid) {
      extError.textContent = window.pafishT('js.enter_a_complete_url_beginning_with_http_or');
      extError.hidden = false;
      extUrl.setAttribute('aria-invalid', 'true');
      extUrl.focus();
      return;
    }
    setExtBusy(true);
    try {
      var response = await post(<?= json_encode(url_to('/admin/uploads/external')) ?>, {url: url, name: extName.value.trim()});
      var result = await response.json();
      if (response.ok && result && result.ok) {
        pafishToastReload(window.pafishT('js.external_media_added'), 'success');
        return;
      }
      extError.textContent = (result && result.error) || window.pafishT('js.unable_to_add');
    } catch (_) {
      extError.textContent = window.pafishT('js.network_error');
    }
    setExtBusy(false);
    extError.hidden = false;
    extUrl.focus();
  });
})();
</script>
