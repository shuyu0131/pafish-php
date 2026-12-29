<?php

declare(strict_types=1);

use Pafish\Core\Auth;
use Pafish\Core\Config;
use Pafish\Core\DB;
use Pafish\Core\Hooks;
use Pafish\Core\Session;
use Pafish\Core\Url;
use Pafish\Services\Settings;
use Pafish\Services\Theme;

/* ============ 全局辅助函数（前台/后台模板通用） ============ */

/** HTML 转义 */
function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/** Translate plain text; escape at the final HTML/attribute output boundary. */
function t(string $key, array $parameters = []): string
{
    return \Pafish\Core\I18n::translate($key, $parameters);
}

/** Safe bootstrap shared by the admin layout and isolated extension pages. */
function i18n_script(): string
{
    $data = json_encode([
        'locale' => \Pafish\Core\I18n::locale(),
        'messages' => \Pafish\Core\I18n::browserMessages(),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    return '<script>window.pafishI18nData=' . $data . ';</script>'
        . '<script src="' . e(asset_url('/js/admin-i18n.js')) . '"></script>';
}

/** 站点设置（全部缓存于单请求内） */
function settings(?string $key = null, mixed $default = null): mixed
{
    return $key === null ? Settings::all() : Settings::get($key, $default);
}

/** 当前激活主题的设置值（按主题名隔离，缺省取 theme.json 默认值） */
function theme_value(string $key, string $default = ''): string
{
    $value = Theme::value($key, $default);
    $filtered = Hooks::applyFilters('theme_setting_value', $value, $key, $default);
    return is_scalar($filtered) ? (string) $filtered : $value;
}

/**
 * 站点名称（站点名的唯一权威来源）。
 *
 * 管理员清空设置时回退到默认名，避免前台标题、RSS、API 出现空白站名。
 * 其他调用点通过本函数读取站点名称。
 */
function site_name(): string
{
    $name = trim((string) Settings::get('site_name', ''));
    return $name !== '' ? $name : '纸鱼博客';
}

/** 站内链接（伪静态/查询串自动适配） */
function url_to(string $path): string
{
    return Url::to($path);
}

/** Canonical URL path for a post, page, category or tag. */
function content_permalink(string $type, array $entity): string
{
    return \Pafish\Services\Permalinks::path($type, $entity);
}

/** Deployment-aware URL for a core content entity. */
function content_url(string $type, array $entity): string
{
    return url_to(content_permalink($type, $entity));
}

/** 静态资源直链（public/ 下文件；不随 pretty_urls 变化） */
function asset_url(string $path): string
{
    return Url::asset($path);
}

/** 主题资源直链（主题目录直出，兼容 assets/ 子目录）。 */
function theme_asset_url(string $theme, string $path): string
{
    // Parent templates using their own explicit name still allow child asset overrides.
    if (Theme::includes($theme)) $theme = Theme::active();
    return Url::themeAsset($theme, $path);
}

/** Explicitly load the parent resource, e.g. when a child stylesheet extends its CSS. */
function parent_theme_asset_url(string $path): string
{
    $family = Theme::family(Theme::active());
    return Url::themeAsset($family[1] ?? Theme::active(), $path);
}

/** API 路径（含 query 适配，见 Url::api） */
function api_url(string $path): string
{
    return Url::api($path);
}

/** 编辑器与前台默认主题共用正文排版。 */
function editor_head_extra(): string
{
    return '<link rel="stylesheet" href="' . e(asset_url('/css/content.css')) . '">';
}

/** 当前登录用户的主题安全资料（数组或 null）；不把认证凭据/内部状态暴露给模板。 */
function current_user(): ?array
{
    $user = Auth::user();
    if ($user === null) {
        return null;
    }
    $publicFields = ['id', 'username', 'nickname', 'email', 'avatar_url', 'description', 'role', 'created_at'];
    $profile = array_intersect_key($user, array_fill_keys($publicFields, true));
    $profile['avatar_url'] = \Pafish\Services\Content::safeImageUrl($profile['avatar_url'] ?? null);
    return $profile;
}

function is_logged_in(): bool
{
    return Auth::check();
}

function is_admin(): bool
{
    return Auth::isAdmin();
}

/** 中文日期格式化（兼容 yyyy/MM/dd 等常用格式） */
function format_date(mixed $date, string $fmt = 'Y年n月j日'): string
{
    if (!$date) {
        return '';
    }
    $ts = $date instanceof DateTimeInterface ? $date->getTimestamp() : strtotime((string) $date);
    if (!$ts) {
        return '';
    }
    static $tokens = ['yyyy' => 'Y', 'MM' => 'm', 'dd' => 'd', 'HH' => 'H', 'mm' => 'i', 'ss' => 's'];
    return date(strtr($fmt, $tokens), $ts);
}

/** 紧凑数字：大数按当前语言缩写（中文 万/亿，英文 k/M/B），用于列表中的统计数字 */
function compact_number(int|float $number): string
{
    $value = (float) $number;
    $abs = abs($value);
    $locale = \Pafish\Core\I18n::locale();
    $units = $locale === 'zh-CN'
        ? [[100000000, '亿'], [10000, '万']]
        : [[1000000000, 'B'], [1000000, 'M'], [1000, 'k']];
    foreach ($units as [$base, $suffix]) {
        if ($abs >= $base) {
            $scaled = $value / $base;
            $decimals = abs($scaled) >= 100 ? 0 : 1;
            $text = number_format($scaled, $decimals, '.', '');
            if ($decimals > 0) $text = rtrim(rtrim($text, '0'), '.');
            return $text . $suffix;
        }
    }
    return number_format($value);
}

/** 渲染主题模板（主题覆盖 → 系统默认模板）并返回 HTML
 *  数据通过全局上下文在 header/footer/partial 之间共享：
 *  控制器传的 $title/$og/$description 等在 get_header() 中同样可见，
 *  局部模板传入的数据优先于上下文 */
function render(string $template, array $data = [], bool $partial = false): string
{
    $context = $GLOBALS['pafish_tpl_ctx'] ?? [];
    $vars = array_merge($context, $data);
    if ($template === 'page' && is_array($vars['page'] ?? null)) {
        // 插件提供正文，主题负责布局；所有主题模板及首页页面走同一分发入口。
        $vars['pluginHtml'] = '';
        $GLOBALS['pafish_tpl_ctx'] = $vars;
        $vars['pluginHtml'] = \Pafish\Services\Plugin::renderPageTemplate($vars['page']);
        if ($vars['pluginHtml'] !== '') $vars['contentHtml'] = $vars['pluginHtml'];
    }
    $vars = Theme::prepareViewData($template, $vars, $partial, $data);
    $GLOBALS['pafish_tpl_ctx'] = $vars;
    $file = Theme::template($template, $vars);
    extract($vars, EXTR_SKIP);
    ob_start();
    include $file;
    return (string) ob_get_clean();
}

/** 渲染局部模板（partials/）并返回 HTML */
function render_partial(string $name, array $data = []): string
{
    $hadContext = array_key_exists('pafish_tpl_ctx', $GLOBALS);
    $context = $GLOBALS['pafish_tpl_ctx'] ?? [];
    try {
        return render($name, $data, true);
    } finally {
        if ($hadContext) $GLOBALS['pafish_tpl_ctx'] = $context;
        else unset($GLOBALS['pafish_tpl_ctx']);
    }
}

/** 后台统一分页：紧凑页码、总数、每页数量和跳页。 */
function admin_pagination(int $page, int $pages, int $total, callable $url, int $per = 20, array $perOptions = []): string
{
    $page = max(1, min($page, max(1, $pages)));
    $pages = max(1, $pages);
    if ($pages <= 1 && $perOptions === []) {
        return '';
    }
    $items = [];
    for ($i = 1; $i <= $pages; $i++) {
        if ($i === 1 || $i === $pages || abs($i - $page) <= 1) {
            $items[] = $i;
        } elseif ($items !== [] && end($items) !== '…') {
            $items[] = '…';
        }
    }
    ob_start();
    ?>
    <nav class="admin-pagination" aria-label="<?= e(t('admin.pagination')) ?>">
      <span class="admin-pagination-total"><?= e(t('admin.pagination_total', ['count' => (int) $total])) ?></span>
      <div class="admin-pagination-pages">
        <?php if ($page > 1): ?><a class="admin-pg-btn admin-pg-prev" href="<?= e((string) $url($page - 1, $per)) ?>" aria-label="<?= e(t('admin.previous')) ?>">‹</a><?php endif; ?>
        <?php foreach ($items as $item): ?>
          <?php if ($item === '…'): ?><span class="admin-pg-ellipsis" aria-hidden="true">…</span>
          <?php elseif ((int) $item === $page): ?><span class="admin-pg-btn active" aria-current="page"><?= (int) $item ?></span>
          <?php else: ?><a class="admin-pg-btn" href="<?= e((string) $url((int) $item, $per)) ?>"><?= (int) $item ?></a><?php endif; ?>
        <?php endforeach; ?>
        <?php if ($page < $pages): ?><a class="admin-pg-btn admin-pg-next" href="<?= e((string) $url($page + 1, $per)) ?>" aria-label="<?= e(t('admin.next')) ?>">›</a><?php endif; ?>
      </div>
      <?php if ($perOptions !== []): ?>
        <label class="admin-pagination-size"><?= e(t('admin.per_page')) ?>
          <select class="input" onchange="location.href=this.value">
            <?php foreach ($perOptions as $option): ?><option value="<?= e((string) $url(1, (int) $option)) ?>"<?= (int) $option === $per ? ' selected' : '' ?>><?= (int) $option ?></option><?php endforeach; ?>
          </select>
        </label>
      <?php endif; ?>
      <?php if ($pages > 1): ?>
        <form class="admin-pagination-jump" method="get" onsubmit="this.page.value=Math.max(1,Math.min(<?= (int) $pages ?>,parseInt(this.page.value||'1',10)||1));">
          <?php foreach ($_GET as $key => $value): ?>
            <?php if ($key !== 'page' && is_scalar($value)): ?><input type="hidden" name="<?= e((string) $key) ?>" value="<?= e((string) $value) ?>"><?php endif; ?>
          <?php endforeach; ?>
          <label><?= e(t('admin.jump_to_page')) ?> <input class="input" type="number" name="page" min="1" max="<?= (int) $pages ?>" value="<?= (int) $page ?>"> <?= e(t('admin.page_suffix')) ?></label>
        </form>
      <?php endif; ?>
    </nav>
    <?php
    return (string) ob_get_clean();
}

/** 输出 CSRF 隐藏域 */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Session::csrfToken()) . '">';
}

/** 当前会话 CSRF token（供页面内联 JS 使用） */
function csrf_token(): string
{
    return Session::csrfToken();
}

/** 正文 → 安全 HTML；主题优先使用控制器提供的 $contentHtml。 */
function content_html(string $content, string $format = 'markdown'): string
{
    return \Pafish\Services\Content::render($content, $format);
}

/** Markdown → HTML（ParsedownExtra，主题模板可直接调用） */
function md(string $markdown): string
{
    return \Pafish\Services\Markdown::render($markdown);
}

/** 站点绝对 URL */
function absolute_url(string $path = ''): string
{
    return Url::absolute($path);
}

/**
 * 列表数据缓存：空结果不落缓存。
 *
 * 安装向导会在写入种子前先渲染页面，此时列表查询返回空数组；若把空数组缓存 300 秒，
 * 用户装完站点会看到空导航/空侧栏，误以为系统故障（见 docs/onboarding-audit-evidence.md 证据 4）。
 * 递归表示「确实没有数据」，每次重查的成本极低，因此空结果一律不缓存。
 */
function cache_list(string $key, callable $query): array
{
    return \Pafish\Core\Cache::remember($key, $query, 300, false);
}

/** Menu groups available to the active site. */
function nav_menus(): array
{
    return cache_list('nav.menus', static fn (): array => DB::fetchAll('SELECT id, name, slug, is_primary, sort_order FROM nav_menus ORDER BY sort_order, id'));
}

/** Visible items in a named menu (or the primary menu), with content-backed labels and URLs. */
function nav_items(?string $menuSlug = null): array
{
    $menuSlug = $menuSlug === null ? null : trim($menuSlug);
    if ($menuSlug !== null && preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_-]{0,99}$/uD', $menuSlug) !== 1) return [];
    // Cache keys are ASCII-only even though menu slugs may preserve Unicode.
    // Hash the dynamic slug to keep the key validator strict and filesystem safe.
    $cacheKey = $menuSlug === null ? 'nav.visible.primary' : 'nav.visible.slug.' . sha1($menuSlug);
    return cache_list($cacheKey, static function () use ($menuSlug): array {
        $items = DB::fetchAll("SELECT n.id, n.parent_id, n.item_type, n.category_id, n.page_id, n.post_id, n.tag_id,
                    n.label, n.url, n.is_external, n.visible,
                    c.name AS category_name, c.slug AS category_slug,
                    pg.title AS page_title, pg.slug AS page_slug,
                    p.title AS post_title, p.slug AS post_slug, p.published_at AS post_published_at, p.created_at AS post_created_at,
                    t.name AS tag_name, t.slug AS tag_slug
             FROM nav_items n
             LEFT JOIN categories c ON c.id = n.category_id
             LEFT JOIN pages pg ON pg.id = n.page_id AND pg.status = 'PUBLISHED' AND pg.deleted_at IS NULL
                    AND (pg.published_at IS NULL OR pg.published_at <= NOW())
             LEFT JOIN posts p ON p.id = n.post_id AND " . \Pafish\Services\Posts::publicWhere('p') . "
             LEFT JOIN tags t ON t.id = n.tag_id
             JOIN nav_menus m ON m.id = n.menu_id
             WHERE " . ($menuSlug === null ? 'm.is_primary = 1' : 'm.slug = ?') . "
               AND (n.item_type <> 'page' OR pg.id IS NOT NULL)
               AND (n.item_type <> 'post' OR p.id IS NOT NULL)
             ORDER BY n.sort_order, n.id", $menuSlug === null ? [] : [$menuSlug]);
        foreach ($items as &$item) {
            $item['type'] = (string) ($item['item_type'] ?? 'link');
            if ($item['type'] === 'link' && $item['category_id'] !== null) $item['type'] = 'category';
            switch ($item['type']) {
                case 'category':
                    if ($item['category_id'] !== null) {
                        $item['label'] = (string) $item['category_name'];
                        $item['url'] = \Pafish\Services\Permalinks::path('category', ['id' => $item['category_id'], 'slug' => $item['category_slug']]);
                    }
                    break;
                case 'page':
                    $item['label'] = (string) $item['page_title'];
                    $item['url'] = \Pafish\Services\Permalinks::path('page', ['slug' => $item['page_slug']]);
                    break;
                case 'post':
                    $item['label'] = (string) $item['post_title'];
                    $item['url'] = \Pafish\Services\Permalinks::path('post', ['id' => $item['post_id'], 'slug' => $item['post_slug'], 'published_at' => $item['post_published_at'], 'created_at' => $item['post_created_at']]);
                    break;
                case 'tag':
                    if ($item['tag_id'] !== null) {
                        $item['label'] = (string) $item['tag_name'];
                        $item['url'] = \Pafish\Services\Permalinks::path('tag', ['slug' => $item['tag_slug']]);
                    }
                    break;
                case 'home':
                    $item['label'] = '首页';
                    $item['url'] = '/';
                    break;
                case 'archive':
                    $item['label'] = '归档';
                    $item['url'] = '/archives';
                    break;
                case 'search':
                    $item['label'] = '搜索';
                    $item['url'] = '/search';
                    break;
            }
            if ($item['type'] !== 'link') $item['is_external'] = 0;
            unset($item['item_type'], $item['category_name'], $item['category_slug'], $item['page_title'], $item['page_slug'],
                $item['post_title'], $item['post_slug'], $item['post_published_at'], $item['post_created_at'], $item['tag_name'], $item['tag_slug']);
        }
        unset($item);
        $tree = nav_tree($items, true);
        $visible = [];
        $flatten = static function (array $nodes) use (&$flatten, &$visible): void {
            foreach ($nodes as $node) {
                $children = $node['children'] ?? [];
                unset($node['children'], $node['visible']);
                $visible[] = $node;
                $flatten($children);
            }
        };
        $flatten($tree);
        return $visible;
    });
}

/** Build a nested menu tree; $visibleOnly prunes hidden items and their descendants. */
function nav_tree(?array $items = null, bool $visibleOnly = false): array
{
    $items ??= nav_items();
    $nodes = [];
    $children = [];
    $roots = [];

    foreach ($items as $item) {
        $id = (int) ($item['id'] ?? 0);
        if ($id <= 0 || isset($nodes[$id])) continue;
        $item['children'] = [];
        $nodes[$id] = $item;
        $children[$id] = [];
    }

    foreach ($items as $item) {
        $id = (int) ($item['id'] ?? 0);
        if (!isset($nodes[$id])) continue;
        $parentId = (int) ($item['parent_id'] ?? 0);
        if ($parentId > 0 && isset($nodes[$parentId])) $children[$parentId][] = $id;
        elseif ($parentId <= 0) $roots[] = $id;
    }

    $build = null;
    $build = static function (int $id, array $path = []) use (&$build, $nodes, $children, $visibleOnly): ?array {
        if (!isset($nodes[$id]) || isset($path[$id])) return null;
        $path[$id] = true;
        $node = $nodes[$id];
        if ($visibleOnly && (int) ($node['visible'] ?? 0) !== 1) return null;
        foreach ($children[$id] ?? [] as $childId) {
            $child = $build($childId, $path);
            if ($child !== null) $node['children'][] = $child;
        }
        return $node;
    };

    $tree = [];
    foreach ($roots as $id) {
        $node = $build($id);
        if ($node !== null) $tree[] = $node;
    }
    return $tree;
}

/** Mark each menu item active when it or one of its descendants matches the current path. */
function nav_tree_active(array $tree, string $currentPath): array
{
    $mark = null;
    $mark = static function (array $item) use (&$mark, $currentPath): array {
        $children = [];
        $active = ($item['type'] ?? '') !== 'group' && (string) ($item['url'] ?? '') !== ''
            && empty($item['is_external']) && nav_is_active((string) ($item['url'] ?? '#'), $currentPath);
        foreach ($item['children'] ?? [] as $child) {
            $child = $mark($child);
            $active = $active || !empty($child['_menu_active']);
            $children[] = $child;
        }
        $item['children'] = $children;
        $item['_menu_active'] = $active;
        return $item;
    };
    return array_map($mark, $tree);
}

/** Current request path without the site's deployment subdirectory prefix. */
function nav_current_path(): string
{
    $current = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $base = rtrim(Url::base(), '/');
    if ($base !== '' && ($current === $base || str_starts_with($current, $base . '/'))) {
        $current = substr($current, strlen($base)) ?: '/';
    }
    if ($current === '/index.php') {
        $route = $_GET['p'] ?? null;
        if (is_string($route) && $route !== '') {
            $segments = explode('/', trim($route, '/'));
            return '/' . implode('/', array_map('rawurlencode', $segments));
        }
        return '/';
    }
    if (str_starts_with($current, '/index.php/')) $current = substr($current, strlen('/index.php')) ?: '/';
    return $current;
}

/** Allow only ordinary web, email, and telephone schemes for stored external links. */
function nav_external_url_is_safe(string $url): bool
{
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    return match ($scheme) {
        'http', 'https' => filter_var($url, FILTER_VALIDATE_URL) !== false,
        'mailto' => filter_var(substr($url, 7), FILTER_VALIDATE_EMAIL) !== false,
        'tel' => preg_match('/^tel:\+?[0-9(). -]+$/iD', $url) === 1,
        default => false,
    };
}

/** Render a navigation href safely while keeping local links deployment-aware. */
function nav_href(mixed $value, bool $external = false): string
{
    $url = trim((string) $value);
    if (parse_url($url, PHP_URL_SCHEME) !== null) {
        return $external && nav_external_url_is_safe($url) ? $url : '#';
    }
    if ($url !== '' && !str_starts_with($url, '/')) $url = '/' . $url;
    if (!Url::isLocalPath($url)) return '#';
    return url_to($url);
}

/** Raw menu URL for API clients; reject schemes and host forms unsafe to embed. */
function nav_url_value(mixed $value, bool $external = false): string
{
    $url = trim((string) $value);
    if (parse_url($url, PHP_URL_SCHEME) !== null) {
        return $external && nav_external_url_is_safe($url) ? $url : '#';
    }
    if ($url !== '' && !str_starts_with($url, '/')) $url = '/' . $url;
    return Url::isLocalPath($url) ? $url : '#';
}

/** 前台可见侧边栏组件（排序升序） */
function widget_items(string $area = 'sidebar'): array
{
    $area = preg_match('/^[a-z0-9_-]{1,50}$/', $area) === 1 ? $area : 'sidebar';
    return cache_list(
        'widgets.visible.' . $area,
        static fn (): array => DB::fetchAll("SELECT * FROM widgets WHERE visible = 1 AND area = ? ORDER BY sort_order ASC, id ASC", [$area])
    );
}

/** 前台可见友情链接（排序升序） */
function friend_links(): array
{
    return cache_list(
        'links.visible',
        static fn (): array => DB::fetchAll("SELECT * FROM links WHERE visible = 1 ORDER BY sort_order ASC, id ASC")
    );
}

/** 渲染主题 header/footer，主题可覆盖 header.php / footer.php。 */
function get_header(): void
{
    echo render_partial('header');
}

function get_footer(): void
{
    echo render_partial('footer');
}

/** 当前导航是否高亮（对比请求路径） */
function nav_is_active(string $navUrl, string $currentPath): bool
{
    if ($navUrl === '/') {
        return $currentPath === '/' || $currentPath === '';
    }
    return $currentPath === $navUrl || str_starts_with($currentPath, rtrim($navUrl, '/') . '/');
}

/* ============ 钩子全局函数（模板 / 插件直接可用） ============ */

function add_action(string $name, callable $fn, int $priority = 10, ?string $tag = null): void
{
    Hooks::addAction($name, $fn, $priority, $tag);
}

function do_action(string $name, mixed ...$args): void
{
    Hooks::doAction($name, ...$args);
}

function add_filter(string $name, callable $fn, int $priority = 10, ?string $tag = null): void
{
    Hooks::addFilter($name, $fn, $priority, $tag);
}

function apply_filters(string $name, mixed $value, mixed ...$args): mixed
{
    return Hooks::applyFilters($name, $value, ...$args);
}

/**
 * 应用正文 Markdown 过滤器。
 *
 * 正文过滤器是普通的内容变换，不参与拒绝或保存决策；非法返回值回退到原文。
 * context 使用 type/id/data，调用方可按需保留旧的 post/page 别名以兼容旧插件。
 */
function apply_content_filters(string $content, array $context): string
{
    $context['contentFormat'] ??= $context['data']['content_format'] ?? 'markdown';
    $filtered = apply_filters('filter_post_content', $content, $context);
    if (!is_string($filtered)) {
        \Pafish\Core\Logger::error('[pafish-filter] filter_post_content must return a content string');
        return $content;
    }
    return $filtered;
}

/** 应用决策型过滤器；false / allowed=false 会短路，不能被后续扩展放行。 */
function apply_decision_filters(string $name, mixed $value, mixed ...$args): mixed
{
    return Hooks::applyDecisionFilters($name, $value, ...$args);
}

/** 默认头像（未设置头像时使用本地占位图） */
function admin_gravatar(string $email): string
{
    return \Pafish\Http\Comments::avatarUrl(null, $email);
}

/** 内联 SVG 图标（lucide 风格：24 视口 stroke 线条，currentColor 继承；$fill=true 实心用于激活态） */
function admin_icon(string $name, int $size = 16, bool $fill = false): string
{
    static $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/>',
        'file-text' => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
        'file-plus' => '<path d="M14.5 22H18a2 2 0 0 0 2-2V7l-5-5H6a2 2 0 0 0-2 2v4"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M12 18v-6"/><path d="M9 15h6"/>',
        'folder' => '<path d="m6 14 1.5-2.9A2 2 0 0 1 9.24 10H20a2 2 0 0 1 1.94 2.5l-1.54 6a2 2 0 0 1-1.95 1.5H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h3.9a2 2 0 0 1 1.69.9l.81 1.2a2 2 0 0 0 1.67.9H18a2 2 0 0 1 2 2v2"/>',
        'tags' => '<path d="M12.586 2.586A2 2 0 0 0 11.172 2H4a2 2 0 0 0-2 2v7.172a2 2 0 0 0 .586 1.414l8.704 8.704a2.426 2.426 0 0 0 3.42 0l6.58-6.58a2.426 2.426 0 0 0 0-3.42z"/><circle cx="7.5" cy="7.5" r=".5" fill="currentColor"/>',
        'image' => '<rect width="18" height="18" x="3" y="3" rx="2" ry="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/>',
        'message' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'bell' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'link' => '<path d="M9 17H7A5 5 0 0 1 7 7h2"/><path d="M15 7h2a5 5 0 1 1 0 10h-2"/><line x1="8" x2="16" y1="12" y2="12"/>',
        'menu' => '<line x1="4" x2="20" y1="6" y2="6"/><line x1="4" x2="20" y1="12" y2="12"/><line x1="4" x2="20" y1="18" y2="18"/>',
        'list' => '<line x1="10" x2="21" y1="6" y2="6"/><line x1="10" x2="21" y1="12" y2="12"/><line x1="10" x2="21" y1="18" y2="18"/><line x1="3" x2="3.01" y1="6" y2="6"/><line x1="3" x2="3.01" y1="12" y2="12"/><line x1="3" x2="3.01" y1="18" y2="18"/>',
        'layout' => '<rect width="18" height="7" x="3" y="3" rx="1"/><rect width="9" height="7" x="3" y="14" rx="1"/><rect width="5" height="7" x="16" y="14" rx="1"/>',
        'palette' => '<circle cx="13.5" cy="6.5" r=".5" fill="currentColor"/><circle cx="17.5" cy="10.5" r=".5" fill="currentColor"/><circle cx="8.5" cy="12.5" r=".5" fill="currentColor"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.926 0 1.648-.746 1.648-1.688 0-.437-.18-.835-.437-1.125-.29-.289-.438-.652-.438-1.125a1.64 1.64 0 0 1 1.668-1.668h1.996c3.051 0 5.555-2.503 5.555-5.554C21.965 6.012 17.461 2 12 2z"/>',
        'settings' => '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
        'store' => '<path d="M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4Z"/><path d="M3 6h18"/><path d="M16 10a4 4 0 0 1-8 0"/>',
        'refresh' => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
        'puzzle' => '<path d="M19.439 7.85c-.049.322.059.648.289.878l1.568 1.568c.47.47.706 1.087.706 1.704s-.235 1.233-.706 1.704l-1.611 1.611a.98.98 0 0 1-.837.276c-.47-.07-.802-.48-.968-.925a2.501 2.501 0 1 0-3.214 3.214c.446.166.855.497.925.968a.979.979 0 0 1-.276.837l-1.61 1.61a2.404 2.404 0 0 1-1.705.707 2.402 2.402 0 0 1-1.704-.706l-1.568-1.568a1.026 1.026 0 0 0-.877-.29c-.493.074-.84.504-1.02.968a2.5 2.5 0 1 1-3.237-3.237c.464-.18.894-.527.967-1.02a1.026 1.026 0 0 0-.289-.877l-1.568-1.568A2.402 2.402 0 0 1 1.998 12c0-.617.236-1.234.706-1.704L4.23 8.77c.24-.24.581-.353.917-.303.515.077.877.528 1.073 1.01a2.5 2.5 0 1 0 3.259-3.259c-.482-.196-.933-.558-1.01-1.073-.05-.336.062-.676.303-.917l1.525-1.525A2.402 2.402 0 0 1 12 1.998c.617 0 1.234.236 1.704.706l1.568 1.568c.23.23.556.338.877.29.493-.074.84-.504 1.02-.968a2.5 2.5 0 1 1 3.237 3.237c-.464.18-.894.527-.967 1.02Z"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'database' => '<ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M3 5V19A9 3 0 0 0 21 19V5"/><path d="M3 12A9 3 0 0 0 21 12"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/>',
        'home' => '<path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'plus' => '<path d="M5 12h14"/><path d="M12 5v14"/>',
        'pen' => '<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>',
        'eye' => '<path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/>',
        'eye-off' => '<path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/>',
        'clock' => '<circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/>',
        'trend' => '<polyline points="22 7 13.5 15.5 8.5 10.5 2 17"/><polyline points="16 7 22 7 22 13"/>',
        'chevron' => '<path d="m6 9 6 6 6-6"/>',
        'chevron-right' => '<path d="m9 6 6 6-6 6"/>',
        'panel-left-close' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16m7-11-3 3 3 3"/>',
        'panel-left-open' => '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16m4-11 3 3-3 3"/>',
        'trash' => '<path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/><path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><line x1="10" x2="10" y1="11" y2="17"/><line x1="14" x2="14" y1="11" y2="17"/>',
        'search' => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'x' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        'arrow-left' => '<path d="m12 19-7-7 7-7"/><path d="M19 12H5"/>',
        'arrow-right' => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'play' => '<polygon points="5 3 19 12 5 21 5 3"/>',
        'check' => '<path d="M20 6 9 17l-5-5"/>',
        'edit' => '<path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4Z"/>',
        'upload' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" x2="12" y1="3" y2="15"/>',
        'chevron-up' => '<path d="m18 15-6-6-6 6"/>',
        'chevron-down' => '<path d="m6 9 6 6 6-6"/>',
        'ellipsis' => '<circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/><circle cx="5" cy="12" r="1"/>',
        'copy' => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
        'external-link' => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
        'globe' => '<circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/>',
        'file-archive' => '<path d="M10 12v-1"/><path d="M10 18v-2"/><path d="M10 7V6"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M15.5 22H18a2 2 0 0 0 2-2V7l-5-5H6a2 2 0 0 0-2 2v16a2 2 0 0 0 .274 1.01"/><circle cx="10" cy="20" r="2"/>',
        'file-audio' => '<path d="M17.5 22h.5a2 2 0 0 0 2-2V7l-5-5H6a2 2 0 0 0-2 2v3"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M2 19a2 2 0 1 1 4 0v1a2 2 0 1 1-4 0v-4a6 6 0 0 1 12 0v4a2 2 0 1 1-4 0v-1a2 2 0 1 1 4 0"/>',
        'file-video' => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="m10 11 5 3-5 3v-6Z"/>',
        'corner-down-right' => '<polyline points="15 10 20 15 15 20"/><path d="M4 4v7a4 4 0 0 0 4 4h12"/>',
        'pin' => '<path d="M12 17v5"/><path d="M9 10.76a2 2 0 0 1-1.11 1.79l-1.78.9A2 2 0 0 0 5 15.24V16a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-.76a2 2 0 0 0-1.11-1.79l-1.78-.9A2 2 0 0 1 15 10.76V6h1a2 2 0 0 0 0-4H8a2 2 0 0 0 0 4h1z"/>',
        'shield-ban' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1 1 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/><path d="m4.243 5.21 14.39 12.472"/>',
        'shield' => '<path d="M20 13c0 5-3.5 7.5-7.66 8.95a1 1 0 0 1-.67-.01C7.5 20.5 4 18 4 13V6a1 1 0 0 1 1-1c2 0 4.5-1.2 6.24-2.72a1 1 0 0 1 1.52 0C14.51 3.81 17 5 19 5a1 1 0 0 1 1 1z"/>',
        'mail' => '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
        'send' => '<path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"/><path d="m21.854 2.147-10.94 10.939"/>',
        'key' => '<path d="m15.5 7.5 2.3 2.3a1 1 0 0 0 1.4 0l2.1-2.1a1 1 0 0 0 0-1.4L19 4"/><path d="m21 2-9.6 9.6"/><circle cx="7.5" cy="15.5" r="5.5"/>',
        'calendar' => '<path d="M8 2v4"/><path d="M16 2v4"/><rect width="18" height="18" x="3" y="4" rx="2"/><path d="M3 10h18"/>',
        'heart' => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>',
        'lock' => '<rect width="18" height="11" x="3" y="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'moon' => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>',
        'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>',
        'star' => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
        'thumbs-up' => '<path d="M7 10v12"/><path d="M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H4a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h2.76a2 2 0 0 0 1.79-1.11L12 2a3.13 3.13 0 0 1 3 3.88Z"/>',
        'user' => '<path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" x2="12" y1="15" y2="3"/>',
        'rotate-cw' => '<path d="M21 12a9 9 0 1 1-2.64-6.36"/><path d="M21 3v6h-6"/>',
        'grip' => '<circle cx="9" cy="12" r="1"/><circle cx="9" cy="5" r="1"/><circle cx="9" cy="19" r="1"/><circle cx="15" cy="12" r="1"/><circle cx="15" cy="5" r="1"/><circle cx="15" cy="19" r="1"/>',
    ];
    $inner = $paths[$name] ?? $paths['file-text'];
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size
        . '" viewBox="0 0 24 24" fill="' . ($fill ? 'currentColor' : 'none') . '" stroke="currentColor" stroke-width="2" '
        . 'stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $inner . '</svg>';
}

/* 模板使用的全局类别名。 */

class_alias(\Pafish\Core\DB::class, 'DB');
class_alias(\Pafish\Core\Url::class, 'Url');
class_alias(\Pafish\Core\Config::class, 'Config');
class_alias(\Pafish\Services\Theme::class, 'Theme');
class_alias(\Pafish\Core\Hooks::class, 'Hooks');

/* AI 可读内容层：向 frontend_meta 注入 Markdown 版本链接（alternate）与 FAQ JSON-LD。 */
\Pafish\Services\AiContent::register();
