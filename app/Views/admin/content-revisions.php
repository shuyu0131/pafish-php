<?php
/**
 * 内容修订历史：每条修订与当前正文做行级对比，可一键恢复（恢复前自动备份当前内容）。
 * 变量：$type $contentId $contentTitle $contentVersion $revisions $restoreBase $csrf $editUrl
 */
$type = (string) ($type ?? 'post');
$contentId = (int) ($contentId ?? 0);
$contentTitle = (string) ($contentTitle ?? '');
$contentVersion = (int) ($contentVersion ?? 1);
$revisions = is_array($revisions ?? null) ? $revisions : [];
$history = $history ?? $revisions;
$compare = (int) ($compare ?? 0);
$onlyTeam = $onlyTeam ?? false;
$restoreBase = (string) ($restoreBase ?? '');
$compareUrl = $restoreBase . 'page';
$csrf = (string) ($csrf ?? '');
$editUrl = (string) ($editUrl ?? '');
$listUrl = url_to($type === 'page' ? '/admin/pages' : '/admin/posts');
$sourceKeys = [
    'save' => 'admin.revision_source_save',
    'import' => 'admin.revision_source_import',
    'restore' => 'admin.revision_source_restore',
    'ai' => 'admin.revision_source_ai',
    'collab' => 'admin.revision_source_collab',
];
$context = 3;
$maxVisible = 600;
?>
<div class="admin-stack admin-content-revisions-page">
  <div class="admin-page-head">
    <div>
      <h1 class="admin-h1"><?= e(t('admin.content_revisions')) ?></h1>
      <p class="admin-page-sub"><?= e($contentTitle) ?> · v<?= $contentVersion ?></p>
    </div>
    <div class="admin-revision-head-actions">
      <a class="btn btn-ghost" href="<?= e($listUrl) ?>"><?= admin_icon('arrow-left', 15) ?><?= e(t('common.back')) ?></a>
      <?php if ($editUrl !== ''): ?><a class="btn btn-outline" href="<?= e($editUrl) ?>"><?= e(t('admin.back_to_editor')) ?></a><?php endif; ?>
    </div>
  </div>
  <?php if ($history): ?>
    <form class="admin-revision-compare" method="get" action="<?= e(explode('?', $compareUrl, 2)[0]) ?>">
      <?php if (str_contains($restoreBase, '?')): ?><input type="hidden" name="p" value="<?= e("admin/content/{$type}/{$contentId}/revisions/page") ?>"><?php endif; ?>
      <label><?= e(t('admin.compare_base')) ?>
        <select name="compare" class="input">
          <option value="0"><?= e(t('admin.current_document')) ?> · v<?= $contentVersion ?></option>
          <?php foreach ($history as $entry): ?>
            <option value="<?= (int) $entry['id'] ?>" <?= $compare === (int) $entry['id'] ? 'selected' : '' ?>>#<?= (int) $entry['id'] ?> · <?= e(substr($entry['created_at'], 0, 16)) ?> · <?= e($entry['saved_by'] ?? '') ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <label><input type="checkbox" name="scope" value="collab" <?= $onlyTeam ? 'checked' : '' ?>> <?= e(t('admin.collab_only')) ?></label>
      <button class="btn btn-outline btn-sm" type="submit"><?= e(t('admin.compare_versions')) ?></button>
    </form>
  <?php endif; ?>

  <?php if ($revisions === []): ?>
    <div class="card admin-revision-empty"><?= e(t('admin.revision_none')) ?></div>
  <?php else: ?>
    <div class="admin-revision-list">
      <?php foreach ($revisions as $rev): ?>
        <?php
        $revId = (int) ($rev['id'] ?? 0);
        $source = (string) ($rev['source'] ?? 'save');
        $sourceLabel = isset($sourceKeys[$source]) ? t($sourceKeys[$source]) : $source;
        $size = (int) ($rev['size'] ?? 0);
        $sizeLabel = $size >= 1024 ? number_format($size / 1024, 1) . ' KB' : $size . ' B';
        $ops = is_array($rev['ops'] ?? null) ? $rev['ops'] : [];
        $changed = (int) ($rev['changed'] ?? 0);
        // 只显示变更行及前后各几行上下文，其余用省略标记代替，避免长文把页面撑爆
        $keep = [];
        $lastIndex = count($ops) - 1;
        foreach ($ops as $i => $op) {
            if (($op['type'] ?? 'same') !== 'same') {
                for ($k = max(0, $i - $context); $k <= min($lastIndex, $i + $context); $k++) {
                    $keep[$k] = true;
                }
            }
        }
        $visible = [];
        $prev = -1;
        $rendered = 0;
        $truncated = false;
        foreach ($ops as $i => $op) {
            if (!isset($keep[$i])) {
                continue;
            }
            if ($prev >= 0 && $i > $prev + 1) {
                $visible[] = ['type' => 'skip', 'text' => ''];
            }
            if ($rendered >= $maxVisible) {
                $truncated = true;
                break;
            }
            $visible[] = $op;
            $prev = $i;
            $rendered++;
        }
        $signs = ['same' => ' ', 'del' => '-', 'add' => '+', 'skip' => '…'];
        ?>
        <article class="card admin-revision-card" data-revision-id="<?= $revId ?>">
          <header class="admin-revision-head">
            <div class="admin-revision-meta">
              <strong class="admin-revision-id">#<?= $revId ?></strong>
              <time class="admin-revision-time" datetime="<?= e((string) ($rev['created_at'] ?? '')) ?>"><?= e(format_date((string) ($rev['created_at'] ?? ''), 'yyyy-MM-dd HH:mm')) ?></time>
              <span class="admin-revision-badge"><?= e($sourceLabel) ?></span>
              <?php if (!empty($rev['saved_by'])): ?><span><?= e(t('admin.revision_saved_by')) ?>: <?= e($rev['saved_by']) ?></span><?php endif; ?>
              <span class="admin-revision-badge admin-revision-format"><?= e(strtoupper((string) ($rev['content_format'] ?? 'markdown'))) ?></span>
              <span class="admin-revision-size"><?= e($sizeLabel) ?></span>
              <span class="admin-revision-changed"><?= e(t('admin.revision_changed_lines')) ?>: <?= $changed ?></span>
              <span class="admin-revision-added">+<?= (int) ($rev['added'] ?? 0) ?></span><span class="admin-revision-removed">−<?= $changed - (int) ($rev['added'] ?? 0) ?></span>
              <?php if (($rev['summary'] ?? '') !== ''): ?><span class="admin-revision-summary"><?= e((string) $rev['summary']) ?></span><?php endif; ?>
            </div>
            <form class="admin-revision-restore-form" method="post" action="<?= e($restoreBase . $revId . '/restore') ?>" data-confirm="<?= e(t('admin.revision_restore_confirm')) ?>">
              <input type="hidden" name="_csrf" value="<?= e($csrf) ?>">
              <input type="hidden" name="content_version" value="<?= $contentVersion ?>">
              <button type="submit" class="btn btn-outline btn-sm"><?= e(t('admin.revision_restore')) ?></button>
            </form>
          </header>
          <details class="admin-revision-diff">
            <summary>
              <span><?= $compare ? '#' . $compare . ' → #' . $revId : e(t('admin.revision_compare')) ?></span>
              <span class="admin-revision-legend"><?= e(t('admin.revision_base_hint')) ?></span>
            </summary>
            <?php if (!$changed): ?>
              <div class="admin-diff-empty"><?= e(t('admin.no_text_changes')) ?></div>
            <?php else: ?>
              <div class="admin-diff" role="table" aria-label="<?= e(t('admin.revision_compare')) ?>">
                <?php foreach ($visible as $op): ?>
                  <?php $opType = (string) ($op['type'] ?? 'same'); ?>
                  <div class="admin-diff-line is-<?= e($opType) ?>" role="row">
                    <span class="admin-diff-sign" aria-hidden="true"><?= e($signs[$opType] ?? ' ') ?></span>
                    <span class="admin-diff-text"><?= $opType === 'skip' ? '…' : e((string) ($op['text'] ?? '')) ?></span>
                  </div>
                <?php endforeach; ?>
                <?php if ($truncated): ?><div class="admin-diff-line is-skip"><span class="admin-diff-sign">…</span><span class="admin-diff-text">…</span></div><?php endif; ?>
              </div>
            <?php endif; ?>
          </details>
        </article>
      <?php endforeach; ?>
    </div>
    <?php if (($pages ?? 1) > 1): ?>
      <?= admin_pagination($page, $pages, $total, static fn (int $number): string => $compareUrl
          . (str_contains($compareUrl, '?') ? '&' : '?') . http_build_query(['compare'=>$compare, 'scope'=>$onlyTeam ? 'collab' : '', 'page'=>$number]), 10) ?>
    <?php endif; ?>
  <?php endif; ?>
</div>
<script>
(function () {
  var forms = document.querySelectorAll('.admin-revision-restore-form');
  if (!forms.length) return;
  forms.forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var msg = form.getAttribute('data-confirm') || '';
      var ask = window.pafishConfirm ? window.pafishConfirm(msg, { title: <?= json_encode(t('admin.revision_restore'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> }) : Promise.resolve(window.confirm(msg));
      ask.then(function (yes) {
        if (!yes) return;
        var btn = form.querySelector('button[type="submit"]');
        if (btn) btn.disabled = true;
        fetch(form.action, {
          method: 'POST',
          body: new FormData(form),
          headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (res) {
          return res.json().catch(function () { return {}; }).then(function (data) { return { ok: res.ok, status: res.status, data: data }; });
        }).then(function (r) {
          if (r.ok && r.data && r.data.ok) {
            if (window.pafishToast) window.pafishToast(<?= json_encode(t('admin.revision_restored'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>, 'success');
            window.location.reload();
            return;
          }
          if (btn) btn.disabled = false;
          var err = (r.data && r.data.error) || <?= json_encode(t('js.network_error'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
          if (window.pafishNotify) window.pafishNotify(err, true); else window.alert(err);
        }).catch(function () {
          if (btn) btn.disabled = false;
          var err = <?= json_encode(t('js.network_error'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
          if (window.pafishNotify) window.pafishNotify(err, true); else window.alert(err);
        });
      });
    });
  });
})();
</script>
