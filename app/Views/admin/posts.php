<?php
/**
 * 文章管理列表
 * 变量：$posts $total $totalPages $page $per $perOptions $params(status/category/author/q/sort)
 *       $counts $isTrash $catTree $statusLabel $role
 */

/** 列表页 URL 构造（保留现有筛选，空值/默认排序不写入；仅翻页时写入页码） */
$postsUrl = static function (array $params, array $patch, int $per, bool $includePage = false): string
{
    $merged = array_merge($params, $patch);
    $sp = [];
    if (($merged['status'] ?? '') !== '') $sp['status'] = $merged['status'];
    if (($merged['category'] ?? '') !== '') $sp['category'] = $merged['category'];
    if (($merged['author'] ?? '') !== '') $sp['author'] = $merged['author'];
    if (($merged['q'] ?? '') !== '') $sp['q'] = $merged['q'];
    if (($merged['sort'] ?? '') !== 'latest') $sp['sort'] = $merged['sort'];
    if ($per !== 20) $sp['per'] = $per;
    if ($includePage && isset($merged['page'])) $sp['page'] = $merged['page'];
    $base = url_to('/admin/posts');
    return $sp ? $base . (str_contains($base, '?') ? '&' : '?') . http_build_query($sp) : $base;
};

$tabItems = [
    ['key' => '', 'label' => t('common.all'), 'count' => null],
    ['key' => 'PUBLISHED', 'label' => t('admin.published'), 'count' => $counts['PUBLISHED'] ?? 0],
    ['key' => 'PENDING', 'label' => t('admin.pending_review'), 'count' => $counts['PENDING'] ?? 0],
    ['key' => 'CHANGES_REQUESTED', 'label' => t('admin.request_changes'), 'count' => $counts['CHANGES_REQUESTED'] ?? 0],
    ['key' => 'DRAFT', 'label' => t('admin.draft'), 'count' => $counts['DRAFT'] ?? 0],
    ['key' => 'SCHEDULED', 'label' => t('admin.scheduled'), 'count' => $counts['SCHEDULED'] ?? 0],
    ['key' => 'trash', 'label' => t('admin.trash'), 'count' => $counts['TRASH'] ?? 0],
];
$sortItems = [
    ['key' => 'latest', 'label' => t('admin.recently_published')],
    ['key' => 'updated', 'label' => t('admin.recently_updated')],
    ['key' => 'pinned', 'label' => t('admin.pinned_first')],
    ['key' => 'views', 'label' => t('admin.most_viewed')],
    ['key' => 'comments', 'label' => t('admin.most_commented')],
];
$canEdit = in_array($role ?? '', ['ADMIN', 'EDITOR'], true);
$canReview = ($role ?? '') === 'ADMIN';
?>
<div class="admin-stack admin-list-page admin-posts-list admin-reference-list">
  <div class="admin-page-head">
    <div>
      <h1 class="admin-h1"><?= e(t('admin.posts')) ?></h1>
      <p class="admin-page-sub"><?= (int) $total ?> <?= e(t('admin.posts_69007d')) ?></p>
    </div>
    <div class="admin-head-actions">
      <?php if ($canEdit): ?>
        <a class="btn btn-primary" href="<?= e(url_to('/admin/posts/new')) ?>"><?= admin_icon('pen', 15) ?><?= e(t('admin.write_a_post')) ?></a>
        <a class="btn btn-outline" href="<?= e(url_to('/admin/posts/import')) ?>"><?= admin_icon('upload', 15) ?><?= e(t('admin.import_markdown')) ?></a>
      <?php endif; ?>
      <button type="button" class="btn btn-ghost post-batch-toggle" aria-pressed="false" hidden><?= e(t('admin.select_posts')) ?></button>
    </div>
  </div>
  <?php
  $commentsUrl = url_to('/admin/comments');
  $commentsUrl .= (str_contains($commentsUrl, '?') ? '&' : '?') . 'status=ALL&post_id=';
  $baseUrl = url_to('/admin/posts');
  $defaults = ['status' => '', 'category' => '', 'author' => '', 'sort' => 'latest'];
  $resetUrl = $postsUrl($params, $defaults + ['q' => ''], $per);
  $categoryLabels = ['' => t('admin.all_categories'), 'none' => t('admin.uncategorized')];
  foreach ($catTree as $cat) {
      $categoryLabels[$cat['id']] = str_repeat('　', (int) $cat['depth']) . $cat['name'];
  }
  $options = [
      'status' => ['' => t('admin.all_statuses')] + array_column($tabItems, 'label', 'key'),
      'category' => $categoryLabels,
      'sort' => array_column($sortItems, 'label', 'key'),
  ];
  $labels = ['status' => t('admin.post_status'), 'category' => t('common.category'), 'sort' => t('admin.sort')];
  $activeFilters = array_diff_assoc(array_intersect_key($params, $defaults), $defaults);
  $secondaryFilters = array_diff_key($activeFilters, ['status' => true]);
  ?>
  <div class="post-paper">
    <form class="post-query" action="<?= e(explode('?', $baseUrl, 2)[0]) ?>" method="get">
      <?php if (str_contains($baseUrl, '?')): ?><input type="hidden" name="p" value="admin/posts"><?php endif; ?>
      <?php if ($per !== 20): ?><input type="hidden" name="per" value="<?= $per ?>"><?php endif; ?>
      <?php if ($params['author'] !== ''): ?><input type="hidden" name="author" value="<?= e($params['author']) ?>"><?php endif; ?>
      <input type="hidden" name="status" value="<?= e($params['status']) ?>">
      <div class="admin-search">
        <button type="submit" aria-label="<?= e(t('common.search')) ?>"><?= admin_icon('search', 17) ?></button>
        <input class="input" type="search" name="q" value="<?= e($params['q']) ?>" aria-label="<?= e(t('admin.search_title_or_content')) ?>" placeholder="<?= e(t('admin.search_title_or_content')) ?>">
        <?php if ($activeFilters): ?><a class="post-mobile-reset" href="<?= e($postsUrl($params, $defaults, $per)) ?>"><?= e(t('admin.filter_reset')) ?></a><?php endif; ?>
      </div>
      <div class="post-secondary">
        <?php foreach (['category', 'sort'] as $field): ?>
          <select class="input admin-filter-select" name="<?= e($field) ?>" aria-label="<?= e($labels[$field]) ?>">
            <?php foreach ($options[$field] as $value => $label): ?>
              <option value="<?= e((string) $value) ?>" <?= (string) $value === $params[$field] ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
        <?php endforeach; ?>
      </div>
      <a class="btn btn-outline post-reset" href="<?= e($resetUrl) ?>"><?= admin_icon('refresh', 15) ?><?= e(t('admin.filter_reset')) ?></a>
      <button type="button" class="btn btn-ghost post-expand" aria-expanded="true" data-expand="<?= e(t('admin.filter')) ?>" data-collapse="<?= e(t('admin.filter_collapse')) ?>" hidden><span><?= e(t('admin.filter_collapse')) ?></span><?= admin_icon('chevron', 15) ?></button>
    </form>
    <?php if ($secondaryFilters): ?>
      <div class="post-criteria">
        <?php foreach ($secondaryFilters as $field => $value): ?>
          <?php $caption = $field === 'author' ? t('admin.author') . ' #' . $value : ltrim(str_replace('　', ' ', $options[$field][$value] ?? $value)); ?>
          <a data-field="<?= e($field) ?>" href="<?= e($postsUrl($params, [$field => $defaults[$field]], $per)) ?>" aria-label="<?= e(t('common.clear') . ' ' . $caption) ?>"><span><?= e($caption) ?></span><?= admin_icon('x', 14) ?></a>
        <?php endforeach; ?>
        <a class="post-clear" href="<?= e($postsUrl($params, $defaults, $per)) ?>"><?= e(t('admin.clear_all')) ?></a>
      </div>
    <?php endif; ?>
    <div class="post-state-bar">
      <nav class="admin-tabs admin-status-tabs" aria-label="<?= e(t('admin.post_status')) ?>">
        <?php foreach ($tabItems as $item): ?>
          <?php $active = $params['status'] === $item['key']; ?>
          <a class="admin-tab <?= $active ? 'is-active' : '' ?>" <?= $active ? 'aria-current="page"' : '' ?>
             href="<?= e($postsUrl($params, ['status' => $item['key']], $per)) ?>">
            <?= e($item['label']) ?><?php if ($item['count'] !== null): ?><span class="admin-tab-count"><?= (int) $item['count'] ?></span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </nav>
    </div>
    <div class="post-choices" hidden>
      <?php foreach ($options as $field => $choices): ?>
        <?php $selected = $choices[$params[$field]] ?? $choices[$defaults[$field]]; ?>
        <button type="button" aria-haspopup="dialog" aria-controls="postFilters" data-pick="<?= e($field) ?>"
                <?php if ($field === 'status'): ?>data-all="<?= e(t('admin.all_statuses')) ?>"<?php endif; ?>
                data-title="<?= e($labels[$field]) ?>" aria-label="<?= e($labels[$field] . ' · ' . trim($selected)) ?>"
                class="<?= isset($activeFilters[$field]) ? 'is-filtered' : '' ?>">
          <span><?= e(str_replace('　', '', $selected)) ?></span>
          <?php if ($field === 'sort'): ?><svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" stroke="currentColor" fill="none" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M3 8l4-4 4 4M7 4v16m6-4 4 4 4-4m-4 4V4"/></svg>
          <?php else: ?><?= admin_icon('chevron', 15) ?><?php endif; ?>
        </button>
      <?php endforeach; ?>
    </div>
    <dialog id="postFilters" aria-labelledby="postFilterTitle">
      <div class="filter-heading"><h2 id="postFilterTitle"></h2>
        <button class="admin-icon-btn" type="button" data-close-filters aria-label="<?= e(t('common.close')) ?>"><?= admin_icon('x', 20) ?></button>
      </div>
      <div class="filter-body"></div>
    </dialog>

    <div class="post-select-tools">
      <label><input type="checkbox" id="postSelectPage"> <?= e(t('admin.select_all_on_this_page')) ?></label>
      <button type="button" class="btn btn-ghost" data-exit-selection><?= e(t('common.cancel')) ?></button>
    </div>
  </div>

  <!-- 表格 -->
  <div class="admin-table-wrap" role="region" aria-label="<?= e(t('admin.posts')) ?>" tabindex="0">
    <table class="admin-table admin-posts-table">
      <thead>
        <tr>
          <th class="admin-col-check"><input type="checkbox" id="adminCheckAll" aria-label="<?= e(t('admin.select_all')) ?>"></th>
          <th><?= e(t('common.title')) ?></th>
          <th class="admin-post-category admin-table-secondary"><?= e(t('common.category')) ?></th>
          <th class="admin-post-author admin-table-secondary"><?= e(t('admin.author')) ?></th>
          <th class="admin-post-count"><?= e(t('common.comments')) ?></th>
          <th class="admin-post-count" data-stat="views"><?= e(t('admin.views')) ?></th>
          <th class="admin-post-engagement"><?= e(t('admin.likes_bookmarks')) ?></th>
          <th class="admin-list-date admin-table-secondary"><?= $isTrash ? t('admin.deleted_8d55c8') : ($params['sort'] === 'updated' ? t('admin.updated') : t('admin.published_b410c2')) ?></th>
          <th class="admin-col-ops"><?= e(t('common.actions')) ?></th>
        </tr>
      </thead>
      <tbody>
        <?php if ($posts === []): ?>
          <tr><td colspan="9">
            <div class="admin-empty-list">
              <?= admin_icon('file-text', 32) ?>
              <?php if ($activeFilters || $params['q'] !== ''): ?>
                <p><?= e(t('admin.filter_empty')) ?></p>
                <a class="btn btn-outline" href="<?= e($resetUrl) ?>"><?= e(t('admin.clear_filters')) ?></a>
              <?php else: ?>
                <p><?= e(t('admin.no_posts_yet')) ?></p>
                <?php if ($canEdit): ?>
                  <a class="btn btn-outline" href="<?= e(url_to('/admin/posts/new')) ?>"><?= e(t('admin.write_your_first_post')) ?></a>
                <?php endif; ?>
              <?php endif; ?>
            </div>
          </td></tr>
        <?php endif; ?>
        <?php foreach ($posts as $p): ?>
          <?php $listTime = $isTrash ? ($p['deleted_at'] ?: $p['updated_at']) : ($params['sort'] === 'updated' ? $p['updated_at'] : ($p['published_at'] ?: $p['updated_at'])); ?>
          <tr data-row-id="<?= (int) $p['id'] ?>">
            <td class="admin-col-check"><input type="checkbox" class="admin-row-check" aria-label="<?= e(t('common.select') . ' ' . $p['title']) ?>" value="<?= (int) $p['id'] ?>"></td>
            <td class="admin-post-title-cell" data-label="<?= e(t('common.title')) ?>">
              <div class="admin-post-title-line">
                <?php if ($p['is_pinned']): ?><span class="badge badge-accent"><?= e(t('admin.pin')) ?></span><?php endif; ?>
                <?php if ($p['category_pinned']): ?><span class="badge admin-badge-cat-pin"><?= e(t('admin.pinned_in_category')) ?></span><?php endif; ?>
                <?php if ($p['has_password']): ?><span class="admin-mini-badge" title="<?= e(t('admin.password_required')) ?>"><?= admin_icon('lock', 12) ?></span><?php endif; ?>
                <?php if ($p['is_external']): ?><span class="admin-mini-badge" title="<?= e(t('admin.external_post_the_title_links_to_an_external')) ?>"><?= admin_icon('external-link', 12) ?></span><?php endif; ?>
                <?php if ($p['status'] !== 'PUBLISHED' && !$isTrash): ?><span class="admin-list-status"><?= e($statusLabel[$p['status']] ?? $p['status']) ?></span><?php endif; ?>
                <a class="admin-post-title" title="<?= e($p['title']) ?>" href="<?= e(url_to('/admin/posts/' . $p['id'] . '/edit')) ?>"><span class="admin-post-title-text"><?= e($p['title']) ?></span></a>
              </div>
              <div class="admin-table-mobile-meta">
                <?php if (!$isTrash): ?><span class="post-mobile-status" data-state="<?= e($p['status']) ?>"><?= e($statusLabel[$p['status']] ?? $p['status']) ?></span><?php endif; ?>
                <?php if ($p['category_name']): ?><a href="<?= e($postsUrl($params, ['category' => (string) $p['category_id']], $per)) ?>"><?= e($p['category_name']) ?></a><?php else: ?><span><?= e(t('admin.uncategorized')) ?></span><?php endif; ?>
                <a class="post-author-link" href="<?= e($postsUrl($params, ['author' => (string) $p['author_id']], $per)) ?>"><?= e($p['author_username']) ?></a>
                <time title="<?= e(($isTrash ? t('admin.deleted_d9f0c4') : ($params['sort'] === 'updated' || !$p['published_at'] ? t('admin.updated_4668a1') : t('admin.published_55f0f1'))) . format_date($listTime, 'yyyy-MM-dd HH:mm')) ?>" datetime="<?= e((string) $listTime) ?>"><?= e(format_date($listTime, format_date($listTime, 'Y') === date('Y') ? (\Pafish\Core\I18n::locale() === 'zh-CN' ? 'n 月 j 日' : 'M j') : 'yyyy-MM-dd')) ?></time>
              </div>
            </td>
            <td class="admin-post-category admin-table-secondary" data-label="<?= e(t('common.category')) ?>">
              <?php if ($p['category_name']): ?>
                <a class="admin-table-filter-link" href="<?= e($postsUrl($params, ['category' => (string) $p['category_id']], $per)) ?>"><?= e($p['category_name']) ?></a>
              <?php else: ?><span class="admin-muted"><?= e(t('admin.uncategorized')) ?></span><?php endif; ?>
            </td>
            <td class="admin-post-author admin-table-secondary" data-label="<?= e(t('admin.author')) ?>"><a class="admin-table-filter-link" href="<?= e($postsUrl($params, ['author' => (string) $p['author_id']], $per)) ?>"><?= e($p['author_username']) ?></a></td>
            <td class="admin-post-count" data-label="<?= e(t('common.comments')) ?>"><a class="admin-table-filter-link" href="<?= e($commentsUrl . (int) $p['id']) ?>"><?= (int) $p['comment_count'] ?></a></td>
            <td class="admin-post-count" data-label="<?= e(t('admin.views')) ?>" title="<?= e(t('admin.views') . ': ' . number_format((int) $p['view_count'])) ?>"><?= e(compact_number((int) $p['view_count'])) ?></td>
            <td class="admin-post-engagement" data-label="<?= e(t('admin.likes_bookmarks')) ?>">
              <?php $engagementLabel = t('admin.likes_and_bookmarks', ['likes' => number_format((int) $p['like_count']), 'bookmarks' => number_format((int) $p['favorite_count'])]); ?>
              <span class="admin-engagement-items" role="img" aria-label="<?= e($engagementLabel) ?>" title="<?= e($engagementLabel) ?>">
                <span class="admin-engagement-item"><?= admin_icon('thumbs-up', 13) ?> <?= e(compact_number((int) $p['like_count'])) ?></span>
                <span class="admin-engagement-item"><?= admin_icon('star', 13) ?> <?= e(compact_number((int) $p['favorite_count'])) ?></span>
              </span>
            </td>
            <td class="admin-list-date admin-table-secondary" data-label="<?= e(t('admin.time')) ?>"><time title="<?= e(($isTrash ? t('admin.deleted_d9f0c4') : ($params['sort'] === 'updated' || !$p['published_at'] ? t('admin.updated_4668a1') : t('admin.published_55f0f1'))) . format_date($listTime, 'yyyy-MM-dd HH:mm')) ?>" datetime="<?= e((string) $listTime) ?>"><?= e(format_date($listTime, 'yyyy-MM-dd')) ?></time></td>
            <td class="admin-col-ops" data-label="<?= e(t('common.actions')) ?>">
              <div class="admin-row-ops">
                <div class="post-facts"><div class="post-author-menu"><?= e(t('admin.author')) ?> · <a href="<?= e($postsUrl($params, ['author' => (string) $p['author_id']], $per)) ?>"><?= e($p['author_username']) ?></a></div><a href="<?= e($commentsUrl . (int) $p['id']) ?>"><?= e(t('common.comments')) ?> <?= (int) $p['comment_count'] ?></a> · <?= e(t('admin.views')) ?> <?= (int) $p['view_count'] ?><br><?= e($engagementLabel) ?></div>
                <?php if ($canReview && !$isTrash && $p['status'] === 'PENDING'): ?>
                  <form class="admin-inline-form" method="post" action="<?= e(url_to('/admin/posts/' . (int) $p['id'] . '/review')) ?>">
                    <?= csrf_field() ?><input type="hidden" name="decision" value="publish">
                    <button type="submit" class="btn btn-primary btn-sm" title="<?= e(t('admin.approve_and_publish')) ?>"><?= e(t('admin.approve')) ?></button>
                  </form>
                  <details class="admin-review-return">
                    <summary class="admin-list-action" title="<?= e(t('admin.request_changes')) ?>"><?= e(t('admin.return')) ?></summary>
                    <form method="post" action="<?= e(url_to('/admin/posts/' . (int) $p['id'] . '/review')) ?>">
                      <?= csrf_field() ?><input type="hidden" name="decision" value="changes_requested">
                      <label class="admin-sr-only" for="review-note-list-<?= (int) $p['id'] ?>"><?= e(t('admin.change_request')) ?></label>
                      <textarea class="input" id="review-note-list-<?= (int) $p['id'] ?>" name="review_note" required maxlength="2000" rows="3" placeholder="<?= e(t('admin.describe_the_changes_required')) ?>"></textarea>
                      <button type="submit" class="btn btn-outline btn-sm"><?= e(t('admin.return')) ?></button>
                    </form>
                  </details>
                <?php endif; ?>
                <a class="admin-list-action" href="<?= e(url_to('/admin/posts/' . $p['id'] . '/edit')) ?>"><?= e(t('common.edit')) ?></a>
                <?php if (!$isTrash && $p['status'] === 'PUBLISHED'): ?>
                  <a class="admin-list-action" href="<?= e(content_url('post', $p)) ?>" target="_blank" rel="noopener"><?= e(t('admin.view')) ?></a>
                <?php endif; ?>
                <?php if ($isTrash): ?>
                  <form class="admin-inline-form" method="post" action="<?= e(url_to('/admin/posts/' . $p['id'] . '/restore')) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="admin-list-action"><?= e(t('admin.restore')) ?></button>
                  </form>
                  <form class="admin-inline-form" method="post" action="<?= e(url_to('/admin/posts/' . $p['id'] . '/purge')) ?>"
                        data-confirm="<?= e(t('admin.confirm_purge_post', ['title' => $p['title']])) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="admin-list-action admin-danger-btn"><?= e(t('admin.delete_permanently')) ?></button>
                  </form>
                <?php else: ?>
                  <form class="admin-inline-form" method="post" action="<?= e(url_to('/admin/posts/' . $p['id'] . '/delete')) ?>"
                        data-confirm="<?= e(t('admin.confirm_trash_post', ['title' => $p['title']])) ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="admin-list-action admin-danger-btn" title="<?= e(t('admin.move_to_trash')) ?>"><?= e(t('common.delete')) ?></button>
                  </form>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <!-- 批量操作栏 -->
  <form method="post" action="<?= e(url_to('/admin/posts/batch')) ?>" class="admin-batch-bar">
    <?= csrf_field() ?>
    <input type="hidden" name="ids" value="">
    <span class="admin-batch-count"><?= e(t('admin.selected')) ?> <span class="admin-batch-count-number">0</span> <?= e(t('admin.posts_69007d')) ?></span>
    <?php if ($isTrash): ?>
      <select class="input admin-batch-op" name="op" aria-label="<?= e(t('admin.batch_actions')) ?>">
        <option value=""><?= e(t('admin.choose_action')) ?></option>
        <option value="restore"><?= e(t('admin.restore')) ?></option>
        <option value="purge" data-batch-confirm="<?= e(t('admin.confirm_purge_posts')) ?>"><?= e(t('admin.delete_permanently')) ?></option>
      </select>
    <?php else: ?>
      <select class="input admin-batch-op" name="op" aria-label="<?= e(t('admin.batch_actions')) ?>">
        <option value=""><?= e(t('admin.choose_action')) ?></option>
        <option value="publish"><?= e(t('admin.publish_now')) ?></option>
        <option value="draft"><?= e(t('admin.move_to_draft')) ?></option>
        <option value="pin"><?= e(t('admin.pin')) ?></option>
        <option value="unpin"><?= e(t('admin.unpin')) ?></option>
        <option value="move"><?= e(t('admin.move_to_category')) ?></option>
        <option value="delete" data-batch-confirm="<?= e(t('admin.confirm_trash_posts')) ?>"><?= e(t('admin.move_to_trash')) ?></option>
      </select>
      <select class="input admin-batch-move" name="category_id" aria-label="<?= e(t('admin.choose_category')) ?>" hidden>
        <option value=""><?= e(t('admin.choose_category')) ?></option>
        <option value="none"><?= e(t('admin.uncategorized')) ?></option>
        <?php foreach ($catTree as $c): ?>
          <option value="<?= (int) $c['id'] ?>"><?= str_repeat('　', (int) $c['depth']) . e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
    <button type="submit" class="btn btn-primary admin-batch-apply"><?= e(t('common.apply')) ?></button>
    <button type="button" class="btn btn-ghost" data-batch-clear><?= e(t('admin.deselect')) ?></button>
  </form>

  <?= admin_pagination($page, $totalPages, $total, static function (int $p, int $size = 20) use ($params, $postsUrl): string {
    return $postsUrl($params, ['page' => $p], $size, true);
  }, $per, $perOptions) ?>
</div>

<script src="<?= e(asset_url('/js/admin-posts.js')) ?>"></script>
