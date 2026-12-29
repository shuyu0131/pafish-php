<?php

declare(strict_types=1);

namespace Pafish\Api;

use Pafish\Core\ApiKey;
use Pafish\Core\Config;
use Pafish\Core\DB;
use Pafish\Http\Responses;
use Pafish\Services\Settings;
use Pafish\Services\MicroStatuses;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * 开放 API v1：
 * - GET /api/v1/posts          文章列表（分页 + category/tag/q 过滤，两级置顶排序）
 * - GET /api/v1/posts/{slug}   文章详情（含正文与自定义字段）
 * - GET /api/v1/categories     分类列表（含文章数与层级）
 * - GET /api/v1/tags           标签列表（含文章数）
 * - GET /api/v1/comments       文章评论（仅已通过，含 parentId 便于组回复树）
 * 鉴权：X-API-Key 头（api_enabled + api_key 设置），常量时间比较
 */
final class V1Controller
{
    private const POSTS_MAX_PER_PAGE = 50;
    private const POSTS_DEFAULT_PER_PAGE = 10;
    private const COMMENTS_MAX_PER_PAGE = 100;

    /** 输出 JSON；$status 默认 200 */
    private function json(Response $response, array $data, int $status = 200): Response
    {
        $response = Responses::json($response, $data, $status);
        $cors = trim((string) Settings::get('api_cors', ''));
        if ($cors !== '') {
            $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
            $allowed = array_map('trim', explode(',', $cors));
            if (in_array('*', $allowed, true) || ($origin !== '' && in_array($origin, $allowed, true))) {
                $response = $response->withHeader('Access-Control-Allow-Origin', $origin !== '' ? $origin : '*');
                $response = $response->withHeader('Vary', 'Origin');
            }
        }
        return $response;
    }

    /** 鉴权失败响应 */
    private function authError(Response $response, array $fail): Response
    {
        return $this->json($response, ['error' => $fail[1]], $fail[0]);
    }

    /**
     * 墙钟（Asia/Shanghai）DATETIME → UTC ISO-8601
     */
    private function iso(?string $dt): ?string
    {
        if ($dt === null || $dt === '') {
            return null;
        }
        $tz = new \DateTimeZone((string) Config::get('timezone', 'Asia/Shanghai'));
        return (new \DateTimeImmutable($dt, $tz))
            ->setTimezone(new \DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
    }

    /** 文章基础 SELECT 片段（列表与详情共用列） */
    private const POST_COLS = 'p.content_format, p.id, p.title, p.slug, p.excerpt, p.cover_url, p.published_at,
        p.view_count, p.like_count, p.favorite_count, p.is_pinned, p.category_pinned,
        p.password, p.external_url, p.status, p.updated_at, p.custom_fields, p.allow_comments, p.seo_title, p.meta_description';

    /** 行 → 开放 API 输出结构（列表版，无正文/自定义字段） */
    private function postListItem(array $p): array
    {
        $hasPassword = $p['password'] !== null && $p['password'] !== '';
        return [
            'id' => (string) $p['id'],
            'title' => $p['title'],
            'slug' => $p['slug'],
            'excerpt' => $hasPassword ? '本文章已加密，请输入密码后查看' : $p['excerpt'],
            'coverUrl' => $p['cover_url'],
            'publishedAt' => $this->iso($p['published_at']),
            'viewCount' => (int) $p['view_count'],
            'likeCount' => (int) $p['like_count'],
            'favoriteCount' => (int) $p['favorite_count'],
            'isPinned' => (bool) $p['is_pinned'],
            'categoryPinned' => (bool) $p['category_pinned'],
            'hasPassword' => $hasPassword,
            'commentsEnabled' => \Pafish\Services\Posts::commentsOpen($p),
            'externalUrl' => \Pafish\Services\Content::safeExternalUrl($p['external_url'] ?? null),
            'category' => $p['category_name'] !== null ? ['name' => $p['category_name'], 'slug' => $p['category_slug']] : null,
            'tags' => $p['tags'],
            'author' => $p['author_name'],
        ];
    }

    /** 取文章行（列表列 + 分类/作者），null 表示不存在 */
    private function fetchPostBySlug(string $slug): ?array
    {
        $p = DB::fetchOne(
            "SELECT " . self::POST_COLS . ", p.content,
                    u.username AS author_name,
                    c.name AS category_name, c.slug AS category_slug
             FROM posts p
             LEFT JOIN users u ON u.id = p.author_id
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE p.slug = ? AND p.deleted_at IS NULL",
            [$slug]
        );
        if ($p === null) {
            return null;
        }
        $p['tags'] = array_map(
            static fn (array $t): array => ['name' => $t['name'], 'slug' => $t['slug']],
            DB::fetchAll('SELECT t.name, t.slug FROM post_tags pt JOIN tags t ON t.id = pt.tag_id WHERE pt.post_id = ? ORDER BY t.id ASC', [(int) $p['id']])
        );
        return $p;
    }

    /** GET /api/v1/posts */
    public function posts(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request);
        if ($fail !== null) {
            return $this->authError($response, $fail);
        }

        $sp = $request->getQueryParams();
        $page = max(1, (int) ($sp['page'] ?? 1));
        $maxLimit = min(self::POSTS_MAX_PER_PAGE, max(1, (int) Settings::get('api_max_limit', (string) self::POSTS_MAX_PER_PAGE)));
        $perPage = min($maxLimit, max(1, (int) ($sp['perPage'] ?? self::POSTS_DEFAULT_PER_PAGE)));
        $categorySlug = trim((string) ($sp['category'] ?? ''));
        $tagSlug = trim((string) ($sp['tag'] ?? ''));
        $q = trim((string) ($sp['q'] ?? ''));

        $where = \Pafish\Services\Posts::publicWhere('p');
        $params = [];

        if ($categorySlug !== '') {
            $cat = DB::fetchOne('SELECT id FROM categories WHERE slug = ?', [$categorySlug]);
            if ($cat === null) {
                return $this->json($response, ['error' => '分类不存在'], 404);
            }
            // 与前台一致：包含子分类的文章
            $ids = array_keys(\Pafish\Services\Categories::descendants(
                DB::fetchAll('SELECT id,parent_id FROM categories'), (int) $cat['id']
            ));
            $where .= ' AND p.category_id IN (' . implode(',', $ids) . ')';
        }
        if ($tagSlug !== '') {
            $where .= ' AND p.id IN (SELECT pt.post_id FROM post_tags pt JOIN tags t ON t.id = pt.tag_id WHERE t.slug = ?)';
            $params[] = $tagSlug;
        }
        if ($q !== '') {
            $where .= ' AND (p.title LIKE ? OR ((p.password IS NULL OR p.password = \'\') AND p.content LIKE ?))';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $like;
        }

        $total = (int) DB::value("SELECT COUNT(*) FROM posts p WHERE {$where}", $params);
        $offset = ($page - 1) * $perPage;
        // Match website lists: category pinning applies only to a category listing.
        $order = $categorySlug !== ''
            ? 'p.is_pinned DESC, p.category_pinned DESC, p.published_at DESC, p.id DESC'
            : 'p.is_pinned DESC, p.published_at DESC, p.id DESC';
        $rows = DB::fetchAll(
            "SELECT " . self::POST_COLS . ",
                    u.username AS author_name,
                    c.name AS category_name, c.slug AS category_slug
             FROM posts p
             LEFT JOIN users u ON u.id = p.author_id
             LEFT JOIN categories c ON c.id = p.category_id
             WHERE {$where}
             ORDER BY {$order}
             LIMIT {$perPage} OFFSET {$offset}",
            $params
        );
        $postIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $tagsByPost = [];
        if ($postIds !== []) {
            $ph = implode(',', array_fill(0, count($postIds), '?'));
            foreach (DB::fetchAll("SELECT pt.post_id, t.name, t.slug FROM post_tags pt JOIN tags t ON t.id = pt.tag_id WHERE pt.post_id IN ({$ph}) ORDER BY t.id ASC", $postIds) as $tag) {
                $tagsByPost[(int) $tag['post_id']][] = ['name' => $tag['name'], 'slug' => $tag['slug']];
            }
        }

        $posts = [];
        foreach ($rows as $r) {
            $r['tags'] = $tagsByPost[(int) $r['id']] ?? [];
            $posts[] = $this->postListItem($r);
        }

        return $this->json($response, [
            'posts' => $posts,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    /** GET /api/v1/posts/{slug}?format=markdown|blocks */
    public function postDetail(Request $request, Response $response, array $args): Response
    {
        $fail = ApiKey::check($request);
        if ($fail !== null) {
            return $this->authError($response, $fail);
        }

        $format = strtolower(trim((string) ($request->getQueryParams()['format'] ?? '')));
        if ($format !== '' && !in_array($format, ['markdown', 'blocks'], true)) {
            return $this->json($response, ['error' => 'format 取值 markdown|blocks'], 400);
        }

        $p = $this->fetchPostBySlug((string) ($args['slug'] ?? ''));
        $isPublic = \Pafish\Services\Posts::isPublic($p);
        if (!$isPublic) {
            return $this->json($response, ['error' => '文章不存在'], 404);
        }

        // API Key 只证明调用方能访问 API，不能替代文章自身的阅读密码。
        if ($p['password'] !== null && $p['password'] !== '') {
            return $this->json($response, [
                'error' => '文章需要密码',
                'hasPassword' => true,
            ], 403);
        }

        // 自定义字段 JSON 解析（坏数据容错为空数组）
        $customFields = \Pafish\Services\EntityMeta::postCustomFields((int) $p['id'], $p['custom_fields'] ?? null);

        $item = $this->postListItem($p);
        $item['content'] = $p['content'];
        $item['contentFormat'] = $p['content_format'] ?? 'markdown';
        $item['contentHtml'] = \Pafish\Services\Content::render((string) $p['content'], (string) ($p['content_format'] ?? 'markdown'));
        if ($format === 'markdown') {
            $item['content'] = \Pafish\Services\AiContent::toMarkdown((string) $p['content'], (string) ($p['content_format'] ?? 'markdown'));
            $item['contentFormat'] = 'markdown';
        } elseif ($format === 'blocks') {
            $item['content'] = \Pafish\Services\AiContent::toDocument((string) $p['content'], (string) ($p['content_format'] ?? 'markdown'));
            $item['contentFormat'] = 'blocks';
        }
        $item['seoTitle'] = $p['seo_title'];
        $item['metaDescription'] = $p['meta_description'];
        $item['updatedAt'] = $this->iso($p['updated_at']);
        $item['customFields'] = $customFields;

        return $this->json($response, $item);
    }

    /** GET /api/v1/categories */
    public function categories(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request);
        if ($fail !== null) {
            return $this->authError($response, $fail);
        }

        $publicWhere = \Pafish\Services\Posts::publicWhere('p');
        $rows = DB::fetchAll(
            "SELECT c.id, c.name, c.slug, c.description, c.parent_id, c.cover_url, c.seo_title, c.meta_description,
                    (SELECT COUNT(*) FROM posts p WHERE p.category_id = c.id AND {$publicWhere}) AS post_count
             FROM categories c
             ORDER BY c.parent_id ASC, c.sort_order ASC, c.id ASC"
        );
        $categories = array_map(static fn (array $c): array => [
            'id' => (string) $c['id'],
            'name' => $c['name'],
            'slug' => $c['slug'],
            'description' => $c['description'],
            'coverUrl' => $c['cover_url'],
            'seoTitle' => $c['seo_title'],
            'metaDescription' => $c['meta_description'],
            'parentId' => $c['parent_id'] !== null ? (string) $c['parent_id'] : null,
            'postCount' => (int) $c['post_count'],
        ], $rows);

        return $this->json($response, ['categories' => $categories]);
    }

    /** GET /api/v1/tags */
    public function tags(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request);
        if ($fail !== null) {
            return $this->authError($response, $fail);
        }

        $publicWhere = \Pafish\Services\Posts::publicWhere('p');
        $rows = DB::fetchAll(
            "SELECT t.id, t.name, t.slug, t.description, t.seo_title, t.meta_description,
                    (SELECT COUNT(*) FROM post_tags pt JOIN posts p ON p.id = pt.post_id
                     WHERE pt.tag_id = t.id AND {$publicWhere}) AS post_count
             FROM tags t
             ORDER BY t.name ASC"
        );
        $tags = array_map(static fn (array $t): array => [
            'id' => (string) $t['id'],
            'name' => $t['name'],
            'slug' => $t['slug'],
            'description' => $t['description'],
            'seoTitle' => $t['seo_title'],
            'metaDescription' => $t['meta_description'],
            'postCount' => (int) $t['post_count'],
        ], $rows);

        return $this->json($response, ['tags' => $tags]);
    }

    /** GET /api/v1/comments?postId=2&page=1&perPage=50 (pageId also supported) */
    public function comments(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request);
        if ($fail !== null) {
            return $this->authError($response, $fail);
        }

        $sp = $request->getQueryParams();
        $targetType = isset($sp['pageId']) ? 'page' : 'post';
        $targetIdRaw = trim((string) ($targetType === 'page' ? $sp['pageId'] : ($sp['postId'] ?? '')));
        if (!preg_match('/^\d+$/', $targetIdRaw)) {
            return $this->json($response, ['error' => '缺少有效的 postId 或 pageId 参数'], 400);
        }
        $targetId = (int) $targetIdRaw;
        $page = max(1, (int) ($sp['page'] ?? 1));
        $perPage = min(self::COMMENTS_MAX_PER_PAGE, max(1, (int) ($sp['perPage'] ?? 50)));

        try {
            \Pafish\Services\Comments::target($targetType, $targetId, sessionUnlock: false);
        } catch (\DomainException $e) {
            return $this->json($response, ['error' => $e->getMessage()], $e->getCode());
        }

        $targetColumn = $targetType === 'post' ? 'post_id' : 'page_id';
        $where = "{$targetColumn} = ? AND status = ?";
        $params = [$targetId, 'APPROVED'];
        $total = (int) DB::value("SELECT COUNT(*) FROM comments WHERE {$where}", $params);
        $rows = DB::fetchAll(
            "SELECT id, post_id, page_id, parent_id, author_name, author_url, content, created_at, is_pinned
             FROM comments
             WHERE {$where}
             ORDER BY is_pinned DESC, created_at ASC
             LIMIT {$perPage} OFFSET " . (($page - 1) * $perPage),
            $params
        );
        $tz = new \DateTimeZone((string) Config::get('timezone', 'Asia/Shanghai'));
        $comments = array_map(static fn (array $c): array => [
            'id' => (string) $c['id'],
            'postId' => $c['post_id'] !== null ? (string) $c['post_id'] : null,
            'pageId' => $c['page_id'] !== null ? (string) $c['page_id'] : null,
            'parentId' => $c['parent_id'] !== null ? (string) $c['parent_id'] : null,
            'authorName' => $c['author_name'],
            'authorUrl' => \Pafish\Http\Comments::safeAuthorUrl((string) ($c['author_url'] ?? '')),
            'content' => $c['content'],
            'createdAt' => (new \DateTimeImmutable($c['created_at'], $tz))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s\Z'),
            'isPinned' => (bool) $c['is_pinned'],
        ], $rows);

        return $this->json($response, [
            'targetType' => $targetType,
            'targetId' => (string) $targetId,
            'comments' => $comments,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => max(1, (int) ceil($total / $perPage)),
        ]);
    }

    public function siteInfo(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request); if ($fail !== null) return $this->authError($response, $fail);
        // 统一走 site_name() 助手：空值时回退与前台一致，避免 API 返回空站名
        return $this->json($response, ['site' => ['name' => \site_name(), 'subtitle' => Settings::get('site_subtitle', ''), 'description' => Settings::get('site_description', ''), 'url' => \absolute_url('/'), 'version' => \Pafish\Core\Version::current()]]);
    }

    public function pages(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request); if ($fail !== null) return $this->authError($response, $fail);
        $rows = \Pafish\Services\ContentRepository::publishedPages();
        return $this->json($response, ['pages' => array_map(fn(array $p): array => ['id'=>(string)$p['id'],'title'=>$p['title'],'slug'=>$p['slug'],'content'=>$p['content'],'contentFormat'=>$p['content_format'],'publishedAt'=>$this->iso($p['published_at']),'updatedAt'=>$this->iso($p['updated_at']),'seoTitle'=>$p['seo_title'],'metaDescription'=>$p['meta_description']], $rows)]);
    }

    public function links(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request); if ($fail !== null) return $this->authError($response, $fail);
        $rows = DB::fetchAll('SELECT id,name,url,description,icon_url FROM links WHERE visible=1 ORDER BY sort_order,id');
        return $this->json($response, ['links' => array_map(static fn(array $r): array => [
            'id' => (string) $r['id'],
            'name' => $r['name'],
            'url' => (string) (\Pafish\Services\Content::safeLinkUrl($r['url'] ?? null) ?? ''),
            'description' => $r['description'],
            'iconUrl' => \Pafish\Services\Content::safeImageUrl($r['icon_url'] ?? null),
        ], $rows)]);
    }

    public function menus(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request); if ($fail !== null) return $this->authError($response, $fail);
        $menuSlug = trim((string) ($request->getQueryParams()['menu'] ?? ''));
        $rows = \nav_tree(\nav_items($menuSlug !== '' ? $menuSlug : null));
        $resolvedMenu = $menuSlug !== '' ? $menuSlug : (string) (DB::value('SELECT slug FROM nav_menus WHERE is_primary = 1 ORDER BY id LIMIT 1') ?? '');
        $menus = [];
        $toMenu = static fn (array $item): array => [
            'id' => (string) $item['id'],
            'parentId' => $item['parent_id'] !== null ? (string) $item['parent_id'] : null,
            'type' => ($item['type'] ?? 'link') === 'link' && !empty($item['category_id']) ? 'category' : (string) ($item['type'] ?? 'link'),
            'categoryId' => !empty($item['category_id']) ? (string) $item['category_id'] : null,
            'pageId' => !empty($item['page_id']) ? (string) $item['page_id'] : null,
            'postId' => !empty($item['post_id']) ? (string) $item['post_id'] : null,
            'tagId' => !empty($item['tag_id']) ? (string) $item['tag_id'] : null,
            'label' => $item['label'],
            'url' => ($item['type'] ?? '') === 'group' ? '' : \nav_url_value($item['url'], (bool) $item['is_external']),
            'external' => (bool) $item['is_external'],
        ];
        $flatten = null;
        $flatten = static function (array $items) use (&$flatten, &$menus, $toMenu): void {
            foreach ($items as $item) {
                $menus[] = $toMenu($item);
                $flatten($item['children'] ?? []);
            }
        };
        $flatten($rows);
        return $this->json($response, ['menu' => $resolvedMenu, 'menus' => $menus]);
    }

    /** GET /api/v1/micro-statuses */
    public function microStatuses(Request $request, Response $response): Response
    {
        $fail = ApiKey::check($request);
        if ($fail !== null) return $this->authError($response, $fail);
        $query = $request->getQueryParams();
        $data = MicroStatuses::publicPage(
            max(1, (int) ($query['page'] ?? 1)),
            (int) ($query['perPage'] ?? $query['per_page'] ?? self::POSTS_DEFAULT_PER_PAGE)
        );
        foreach ($data['items'] as &$item) {
            $item['publishedAt'] = $this->iso((string) ($item['publishedAt'] ?? ''));
            $item['updatedAt'] = $this->iso((string) ($item['updatedAt'] ?? ''));
        }
        unset($item);
        return $this->json($response, $data);
    }
}
