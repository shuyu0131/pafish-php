<?php

declare(strict_types=1);

namespace Pafish\Http;

use Pafish\Core\DB;
use Pafish\Services\AiContent;
use Pafish\Services\ContentRepository;
use Pafish\Services\Posts;
use Pafish\Services\Settings;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * AI 可读内容层：文章 / 页面的 Markdown 版本（/post/{slug}.md、/page/{slug}.md）与站点索引 /llms.txt。
 * 只输出公开且未加密的内容；私有、草稿、定时、回收站文章一律 404。
 */
final class AiContentController
{
    private const LLMS_POST_LIMIT = 200;
    private const POST_SELECT = "SELECT p.*, COALESCE(NULLIF(u.nickname, ''), u.username) AS author_name, c.name AS category_name
        FROM posts p
        LEFT JOIN users u ON u.id = p.author_id
        LEFT JOIN categories c ON c.id = p.category_id";

    public function post(Request $request, Response $response, array $args): Response
    {
        $id = isset($args['id']) && ctype_digit((string) $args['id']) ? (int) $args['id'] : 0;
        $slug = rawurldecode((string) ($args['slug'] ?? ''));
        if ($id > 0) {
            $post = DB::fetchOne(self::POST_SELECT . ' WHERE p.id = ? AND p.deleted_at IS NULL', [$id]);
        } else {
            $post = DB::fetchOne(self::POST_SELECT . ' WHERE p.slug = ? AND p.deleted_at IS NULL', [$slug]);
        }
        if ($post === null || !Posts::isPublic($post) || !empty($post['password'])) {
            return $this->notFound($response);
        }
        $post['tags'] = DB::fetchAll(
            'SELECT t.name FROM post_tags pt JOIN tags t ON t.id = pt.tag_id WHERE pt.post_id = ? ORDER BY t.id ASC',
            [(int) $post['id']]
        );
        $response->getBody()->write(AiContent::postMarkdown($post));
        return $response->withHeader('Content-Type', 'text/markdown; charset=utf-8');
    }

    public function page(Request $request, Response $response, array $args): Response
    {
        $slug = rawurldecode((string) ($args['slug'] ?? ''));
        $page = ContentRepository::publishedPageBySlug($slug);
        if ($page === null) {
            return $this->notFound($response);
        }
        $response->getBody()->write(AiContent::pageMarkdown($page));
        return $response->withHeader('Content-Type', 'text/markdown; charset=utf-8');
    }

    public function llms(Request $request, Response $response): Response
    {
        $siteName = trim(site_name());
        $description = trim((string) Settings::get('site_description', ''));
        $out = '# ' . ($siteName !== '' ? $siteName : 'Site') . "\n\n";
        if ($description !== '') {
            $out .= '> ' . self::inline($description) . "\n\n";
        }
        $out .= "每个内容页面都提供 Markdown 版本：在页面地址末尾加上 `.md` 即可获取。\n\n";

        $posts = DB::fetchAll(
            'SELECT p.id, p.title, p.slug, p.excerpt, p.published_at, p.created_at FROM posts p
             WHERE ' . Posts::publicWhere('p', false) . "
               AND (p.password IS NULL OR p.password = '')
             ORDER BY p.published_at DESC, p.id DESC LIMIT " . self::LLMS_POST_LIMIT
        );
        if ($posts !== []) {
            $out .= "## 文章\n\n";
            foreach ($posts as $post) {
                $excerpt = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) ($post['excerpt'] ?? ''))));
                $out .= '- [' . self::inline((string) $post['title']) . '](' . \absolute_url(AiContent::postPath($post)) . ')'
                    . ($excerpt !== '' ? ': ' . $excerpt : '') . "\n";
            }
            $out .= "\n";
        }
        $pages = ContentRepository::publishedPages();
        if ($pages !== []) {
            $out .= "## 页面\n\n";
            foreach ($pages as $page) {
                $out .= '- [' . self::inline((string) $page['title']) . '](' . \absolute_url(AiContent::pagePath($page)) . ")\n";
            }
            $out .= "\n";
        }
        $out .= "## 站点\n\n";
        $out .= '- [Sitemap](' . \absolute_url('/sitemap.xml') . ")\n";
        $out .= '- [RSS](' . \absolute_url('/rss.xml') . ")\n";

        $response->getBody()->write($out);
        return $response->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    private function notFound(Response $response): Response
    {
        $response->getBody()->write('Not Found');
        return $response->withStatus(404)->withHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    private static function inline(string $text): string
    {
        $text = str_replace(['[', ']'], ['\\[', '\\]'], $text);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
