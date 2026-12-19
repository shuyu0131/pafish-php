<?php

declare(strict_types=1);

namespace Pafish\Admin;

use Pafish\Core\Auth;
use Pafish\Core\DB;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** 搜索当前账号有权管理的后台内容。 */
final class AdminSearchController extends AdminController
{
    private const RESULT_LIMIT = 8;

    public function index(Request $request, Response $response): Response
    {
        $this->guardCanManage();
        $rawQuery = $request->getQueryParams()['q'] ?? '';
        $query = is_string($rawQuery) ? mb_substr(trim($rawQuery), 0, 100, 'UTF-8') : '';
        $results = [];
        if ($query !== '') {
            // 将搜索词中的 % 和 _ 作为普通字符匹配。
            $term = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $results['navigation'] = $this->searchNavigation($query);
            $where = "deleted_at IS NULL AND (title LIKE ? ESCAPE '!' OR excerpt LIKE ? ESCAPE '!' OR content LIKE ? ESCAPE '!')";
            $params = [$term, $term, $term];
            if (!Auth::isAdmin()) {
                $where .= ' AND author_id = ?';
                $params[] = (int) Auth::id();
            }
            $rows = DB::fetchAll(
                'SELECT id, title, status FROM posts WHERE ' . $where . ' ORDER BY updated_at DESC, id DESC LIMIT ' . self::RESULT_LIMIT,
                $params
            );
            $results['posts'] = array_map(static fn (array $row): array => [
                'title' => (string) $row['title'],
                'detail' => self::postStatusLabel((string) $row['status']),
                'url' => url_to('/admin/posts/' . (int) $row['id'] . '/edit'),
            ], $rows);
        }

        if ($query !== '' && Auth::isAdmin()) {
            $rows = DB::fetchAll(
                "SELECT id, title, slug, status FROM pages WHERE deleted_at IS NULL AND (title LIKE ? ESCAPE '!' OR slug LIKE ? ESCAPE '!' OR content LIKE ? ESCAPE '!') ORDER BY updated_at DESC, id DESC LIMIT " . self::RESULT_LIMIT,
                [$term, $term, $term]
            );
            $results['pages'] = array_map(static fn (array $row): array => [
                'title' => (string) $row['title'],
                'detail' => (string) $row['slug'] . ' · ' . t((string) $row['status'] === 'PUBLISHED' ? 'admin.published' : 'admin.draft'),
                'url' => url_to('/admin/pages/' . (int) $row['id'] . '/edit'),
            ], $rows);

            $rows = DB::fetchAll(
                "SELECT id, username, nickname, email FROM users WHERE username LIKE ? ESCAPE '!' OR nickname LIKE ? ESCAPE '!' OR email LIKE ? ESCAPE '!' ORDER BY created_at DESC, id DESC LIMIT " . self::RESULT_LIMIT,
                [$term, $term, $term]
            );
            $results['users'] = array_map(static fn (array $row): array => [
                'title' => (string) (($row['nickname'] ?? '') !== '' ? $row['nickname'] : $row['username']),
                'detail' => (string) $row['username'] . ' · ' . (string) $row['email'],
                'url' => url_to('/admin/users/' . (int) $row['id'] . '/edit'),
            ], $rows);
        }

        $html = $this->render('search-results', [
            'query' => $query,
            'results' => $results,
            'total' => array_sum(array_map('count', $results)),
        ], 'admin.search_admin_content');
        $response->getBody()->write($html);
        return $response->withHeader('Cache-Control', 'private, no-store');
    }

    private function searchNavigation(string $query): array
    {
        // 与侧栏共用按权限过滤后的导航，包括插件入口。
        $nav = $this->navForRole((string) (Auth::user()['role'] ?? ''));
        $items = $nav['top'];
        foreach ($nav['groups'] as $group) {
            array_push($items, ...$group['items']);
        }
        $matches = [];
        foreach ($items as $item) {
            $label = t($item['label']);
            $navLabel = t($item['navLabel'] ?? $item['label']);
            if (mb_stripos($label, $query, 0, 'UTF-8') === false
                && mb_stripos($navLabel, $query, 0, 'UTF-8') === false) {
                continue;
            }
            $url = url_to($item['href']);
            if (!empty($item['query'])) {
                $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($item['query']);
            }
            $matches[] = ['title' => $navLabel, 'url' => $url, 'icon' => (string) ($item['icon'] ?? 'search')];
        }
        return $matches;
    }

    private static function postStatusLabel(string $status): string
    {
        return t(match ($status) {
            'DRAFT' => 'admin.draft',
            'PENDING' => 'admin.pending_review',
            'CHANGES_REQUESTED' => 'admin.request_changes',
            'SCHEDULED' => 'admin.scheduled',
            default => 'admin.published',
        });
    }
}