<?php
$results = is_array($results ?? null) ? $results : [];
$labels = [
    'navigation' => t('admin.search_result_navigation'),
    'posts' => t('admin.search_result_posts'),
    'pages' => t('admin.search_result_pages'),
    'users' => t('admin.search_result_users'),
];
?>
<div class="admin-stack admin-search-results-page">
  <div class="admin-page-head">
    <div>
      <h1 class="admin-h1"><?= e(t('admin.search_results_for', ['query' => $query])) ?></h1>
      <p class="admin-page-sub"><?= e(t('admin.search_results_count', ['count' => (string) $total])) ?></p>
    </div>
  </div>
  <?php if ($query === '' || $total === 0): ?>
    <div class="card admin-search-empty"><?= e(t('admin.search_no_results')) ?></div>
  <?php else: ?>
    <?php foreach ($labels as $type => $label): ?>
      <?php if (!empty($results[$type])): ?>
        <section class="admin-search-result-group" aria-labelledby="admin-search-<?= e($type) ?>">
          <h2 class="admin-search-result-heading" id="admin-search-<?= e($type) ?>"><?= e($label) ?></h2>
          <div class="card admin-search-result-list">
            <?php foreach ($results[$type] as $item): ?>
              <a class="admin-search-result" href="<?= e($item['url']) ?>">
                <span class="admin-search-result-main"><?= admin_icon($type === 'navigation' ? (string) ($item['icon'] ?? 'search') : match ($type) { 'posts' => 'file-text', 'pages' => 'file-plus', default => 'user' }, 16) ?>
                  <span class="admin-search-result-title"><?= e($item['title']) ?></span>
                </span>
                <?php if (isset($item['detail'])): ?>
                  <span class="admin-search-result-detail"><?= e($item['detail']) ?></span>
                <?php endif; ?>
              </a>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endif; ?>
    <?php endforeach; ?>
  <?php endif; ?>
</div>