<?php
/** 应用商店目录与安装更新。 */

$allCategories = [];
foreach (($themeCat['items'] ?? []) as $storeItem) {
    $storeCat = (string)($storeItem['category'] ?? '');
    if ($storeCat !== '' && !in_array($storeCat, $allCategories, true)) {
        $allCategories[] = $storeCat;
    }
}
sort($allCategories);
?>
  <?php if (($catalogNotice ?? '') !== ''): ?>
    <p class="admin-backup-msg admin-backup-msg-error" id="storeCatError"><?= e($catalogNotice) ?></p>
  <?php endif; ?>

  <div class="admin-store-source">
    <span class="admin-store-source-name"><?= e(t('admin.built_in_official_store')) ?></span>
    <?php if ($storeAccount): ?>
      <span class="badge badge-primary"><?= e(t('admin.linked')) ?> <?= e((string)($storeAccount['account']['email'] ?? $storeAccount['account']['name'] ?? t('admin.store_account'))) ?></span>
    <?php elseif (($storeAccountStatus ?? 'unbound') === 'loading'): ?>
      <span class="admin-muted"><?= e(t('admin.store_checking_account')) ?></span>
    <?php elseif (($storeAccountStatus ?? 'unbound') === 'invalid_token'): ?>
      <span class="badge badge-accent"><?= e(t('admin.the_store_token_has_expired')) ?></span>
      <span class="admin-muted"><?= e(t('admin.generate_a_new_token_in_site_settings')) ?></span>
    <?php elseif (($storeAccountStatus ?? 'unbound') === 'unreachable'): ?>
      <span class="badge"><?= e(t('admin.the_official_store_is_temporarily_unreachable')) ?></span>
      <span class="admin-muted"><?= e(t('admin.free_apps_can_still_use_the_cached_catalogue')) ?></span>
    <?php else: ?>
      <span class="admin-muted"><?= e(t('admin.no_store_account_linked_before_settings')) ?><a href="<?= e(url_to('/admin/settings#settings-extensions')) ?>"><?= e(t('admin.site_settings')) ?></a><?= e(t('admin.no_store_account_linked_after_settings')) ?></span>
    <?php endif; ?>
    <button type="button" class="btn btn-ghost btn-sm" id="storeRefresh"><?= e(t('admin.refresh_catalogue')) ?></button>
  </div>

  <div class="admin-tabs admin-store-kind-tabs" role="tablist" aria-label="<?= e(t('admin.app_type')) ?>">
    <button type="button" class="admin-tab is-active" data-kind="theme" role="tab" aria-selected="true"><?= e(t('admin.theme_e848dd')) ?> <span class="admin-tab-count">(<?= !empty($themeCat['loading']) && $themeCat['items'] === [] ? '…' : count($themeCat['items']) ?>)</span></button>
    <button type="button" class="admin-tab" data-kind="plugin" role="tab" aria-selected="false"><?= e(t('admin.plugin_76fcd7')) ?> <span class="admin-tab-count">(<?= !empty($pluginCat['loading']) && $pluginCat['items'] === [] ? '…' : count($pluginCat['items']) ?>)</span></button>
  </div>

  <div class="admin-store-filter-row">
    <div class="admin-tabs admin-status-tabs admin-store-view-tabs" role="tablist" aria-label="<?= e(t('admin.app_status')) ?>">
      <button type="button" class="admin-tab is-active" data-store-state="all" role="tab" aria-selected="true"><?= e(t('common.all')) ?></button>
      <button type="button" class="admin-tab" data-store-state="installed" role="tab" aria-selected="false"><?= e(t('admin.installed')) ?></button>
      <button type="button" class="admin-tab" data-store-state="upgradeable" role="tab" aria-selected="false"><?= e(t('admin.update_available')) ?></button>
    </div>
    <div class="admin-store-toolbar">
      <input type="search" id="storeSearch" class="input admin-store-search" aria-label="<?= e(t('admin.search_available_themes_and_plugins')) ?>" placeholder="<?= e(t('admin.search_available_themes_and_plugins')) ?>" autocomplete="off">
        <select id="storeCategory" class="input admin-store-cat" aria-label="<?= e(t('admin.filter_by_category')) ?>">
          <option value=""><?= e(t('admin.all_categories')) ?></option>
          <?php foreach ($allCategories as $storeCat): ?>
            <option value="<?= e($storeCat) ?>"><?= e($storeCat) ?></option>
          <?php endforeach; ?>
        </select>
    </div>
  </div>

  <?php foreach (['theme' => $themeCat, 'plugin' => $pluginCat] as $kind => $cat): ?>
    <div class="admin-store-pane" data-pane="<?= e($kind) ?>"<?= $kind === 'theme' ? '' : ' hidden' ?>>
      <?php if ($cat['items'] === []): ?>
        <div class="admin-empty" data-store-empty><?= e(t(!empty($cat['loading']) ? 'common.loading' : 'admin.store_no_apps')) ?></div>
      <?php else: ?>
        <div class="admin-theme-grid">
          <?php foreach ($cat['items'] as $item): ?>
            <?php $detailUrl = rtrim($storeUrl, '/') . '/store/' . ($kind === 'theme' ? 'themes' : 'extensions') . '/' . rawurlencode((string)$item['name']); ?>
            <div class="card admin-theme-card" data-search="<?= e(mb_strtolower(($item['title'] ?? '') . ' ' . ($item['name'] ?? '') . ' ' . ($item['author'] ?? '') . ' ' . ($item['description'] ?? ''))) ?>" data-category="<?= e($item['category'] ?? '') ?>" data-installed="<?= $item['installed'] ? '1' : '0' ?>" data-upgradeable="<?= $item['updateAvailable'] ? '1' : '0' ?>">
              <div class="admin-store-card-main">
                <?php if (($item['preview'] ?? '') !== ''): ?>
                  <a class="admin-store-detail-link" href="<?= e($detailUrl) ?>" target="_blank" rel="noopener" title="<?= e(t('admin.view_app_details')) ?>"><div class="admin-store-thumb">
                    <img src="<?= e($item['preview']) ?>" alt="<?= e($item['title']) ?>" loading="lazy" decoding="async" width="160" height="100" onerror="this.closest('.admin-store-thumb').classList.add('is-empty'); this.remove()">
                  </div></a>
                <?php else: ?>
                  <a class="admin-store-detail-link" href="<?= e($detailUrl) ?>" target="_blank" rel="noopener" title="<?= e(t('admin.view_app_details')) ?>"><div class="admin-store-thumb is-empty" aria-hidden="true"></div></a>
                <?php endif; ?>
                <div class="admin-theme-head">
                  <p class="admin-theme-name">
                    <a class="admin-store-detail-link" href="<?= e($detailUrl) ?>" target="_blank" rel="noopener"><span class="admin-theme-title-text"><?= e($item['title']) ?></span></a>
                    <?php if (!empty($item['paid'])): ?><span class="badge badge-accent"><?= e(t('admin.paid')) ?></span><?php else: ?><span class="badge admin-badge-neutral"><?= e(t('admin.free')) ?></span><?php endif; ?>
                  </p>
                  <p class="admin-theme-desc"><?= e($item['description'] !== '' ? $item['description'] : t('admin.no_description')) ?></p>
                  <p class="admin-theme-meta">
                    <span><?= e(t('admin.author_40deed')) ?><?= e($item['author'] !== '' ? $item['author'] : t('admin.unknown')) ?></span>
                    <span><?= e(t('admin.latest_v')) ?><?= e($item['version']) ?></span>
                  </p>
                </div>
              </div>
              <div class="admin-store-card-info">
                <?php if (($item['category'] ?? '') !== ''): ?><span><?= e($item['category']) ?></span><?php endif; ?>
                <?php if (!empty($item['paid']) && !empty($item['purchased'])): ?><span><?= e(t('admin.purchased')) ?></span><?php endif; ?>
                <?php if ($item['installed']): ?><span><?= e(t('admin.installed_v')) ?><?= e($item['localVersion']) ?></span><?php endif; ?>
              </div>
              <div class="admin-theme-ops">
                <?php if (!empty($cat['loading'])): ?>
                  <span class="admin-muted"><?= e(t('admin.store_checking_catalogue')) ?></span>
                <?php elseif (empty($cat['installable'])): ?>
                  <span class="badge"><?= e(t('admin.catalogue_unavailable')) ?></span>
                <?php elseif ($item['installed']): ?>
                  <?php if ($item['updateAvailable']): ?>
                    <button type="button" class="btn btn-primary btn-sm admin-store-update" data-kind="<?= e($kind) ?>" data-name="<?= e($item['name']) ?>" data-title="<?= e($item['title']) ?>" data-version="<?= e($item['version']) ?>" data-local-version="<?= e($item['localVersion']) ?>" data-changelog="<?= e($item['changelog'] ?? '') ?>"><?= e(t('admin.update_to_v')) ?><?= e($item['version']) ?></button>
                  <?php else: ?>
                    <span class="badge"><?= e(t('admin.already_up_to_date')) ?></span>
                  <?php endif; ?>
                <?php elseif (!empty($item['paid']) && empty($item['purchased'])): ?>
                  <span class="badge badge-accent"><?= e(t('admin.purchase_required')) ?></span>
                  <a class="btn btn-ghost btn-sm" href="<?= e(rtrim($storeUrl, '/') . '/store/' . ($kind === 'theme' ? 'themes' : 'extensions') . '/' . rawurlencode($item['name'])) ?>" target="_blank" rel="noopener"><?= e(t('admin.buy_on_official_website')) ?></a>
                <?php else: ?>
                  <button type="button" class="btn btn-primary btn-sm admin-store-install" data-kind="<?= e($kind) ?>" data-name="<?= e($item['name']) ?>" data-title="<?= e($item['title']) ?>" data-version="<?= e($item['version']) ?>" data-paid="<?= !empty($item['paid']) ? '1' : '0' ?>" data-purchased="<?= !empty($item['purchased']) ? '1' : '0' ?>"><?= e(t('admin.install')) ?></button>
                <?php endif; ?>
              </div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
