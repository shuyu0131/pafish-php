<?php /** Cached storefront shell; official requests run after first paint. */ ?>
<div class="admin-stack admin-store-page" data-csrf="<?= e(csrf_token()) ?>" data-catalog-url="<?= e(url_to('/admin/store/catalog')) ?>" data-refresh-url="<?= e(url_to('/admin/store/refresh')) ?>" data-install-url="<?= e(url_to('/admin/store/install')) ?>" data-update-url="<?= e(url_to('/admin/store/update')) ?>" data-retry-after="<?= (int) ($retryAfter ?? 0) ?>" data-needs-refresh="<?= !empty($needsRefresh) ? '1' : '0' ?>">
  <div class="admin-page-head">
    <h1 class="admin-h1"><?= e(t('admin.app_store')) ?></h1>
    <div class="admin-head-actions">
      <a class="btn btn-outline" href="<?= e(url_to('/admin/appearance')) ?>"><?= e(t('admin.themes_and_appearance')) ?></a>
      <a class="btn btn-outline" href="<?= e(url_to('/admin/plugins')) ?>"><?= e(t('admin.plugins')) ?></a>
    </div>
  </div>
  <p class="admin-backup-msg" id="storeMsg" role="status" hidden></p>
  <p class="admin-store-loading" id="storeLoading" role="status"<?= empty($needsRefresh) ? ' hidden' : '' ?>><?= e(t('admin.store_loading_catalogue')) ?></p>
  <div class="admin-stack admin-store-content" id="storeContent">
    <?php require __DIR__ . '/partials/store-content.php'; ?>
  </div>
</div>
<script src="<?= e(asset_url('/js/admin-store.js')) ?>" defer></script>
