<?php
$options = [
    'type' => $type, 'collabUrl' => url_to("/admin/content/{$type}/{$id}/collab"),
    'collabActive' => true, 'guest' => true, 'access' => $access,
    'draftKey' => url_to('/admin') . ':' . $user['id'] . ':' . $type . ':' . $id,
    'csrf' => csrf_token(),
];
?>
<div class="admin-editor admin-editor-workspace pf-shared-page">
  <header class="admin-editor-header">
    <a class="btn btn-ghost" href="<?= e(url_to('/admin')) ?>"><?= admin_icon('arrow-left', 16) ?><?= e(t('common.back')) ?></a>
  </header>
  <div class="admin-editor-grid"><div class="admin-editor-main"><div class="admin-editor-writing">
    <h1 class="admin-editor-title"><?= e($row['title']) ?></h1>
    <div class="admin-md-editor">
      <p data-editor-status role="status"></p>
      <div id="markdownMount"></div>
      <input id="fContentVersion" type="hidden" value="<?= (int) $row['content_version'] ?>">
      <input id="fContentFormat" type="hidden" value="blocks">
      <textarea id="fContent" hidden readonly></textarea>
    </div>
  </div></div></div>
</div>
<script type="application/json" id="editorProviders"><?= json_encode(['selected' => 'blocks','providers' => [$provider]], JSON_HEX_TAG) ?></script>
<script src="<?= e(asset_url('/js/admin-editor-host.js')) ?>"></script>
<script>
window.__pafishEditor = window.PafishEditors.init({
  ...<?= json_encode($options, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
  mount: document.getElementById('markdownMount'), field: document.getElementById('fContent')
});
</script>
