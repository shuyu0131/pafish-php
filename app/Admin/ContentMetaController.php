<?php

declare(strict_types=1);

namespace Pafish\Admin;

use Pafish\Core\Auth;
use Pafish\Core\DB;
use Pafish\Core\Session;
use Pafish\Services\Content;
use Pafish\Services\ContentCollaboration;
use Pafish\Services\CollaborationMembers;
use Pafish\Services\ContentDiff;
use Pafish\Services\ContentHistory;
use Pafish\Services\ContentLock;
use Pafish\Services\MediaReferences;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** 内容修订与编辑占用的后台 JSON 接口：/admin/content/{post|page}/{id}/... */
final class ContentMetaController extends AdminController
{
    public function inbox(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        $action = $body['action'] ?? 'list';
        if (!Auth::id() || !Session::verifyCsrf((string) ($body['_csrf'] ?? ''))) return $this->json($response, ['error'=>'请求已过期'], 419);
        if (!in_array($action, ['count','list','unread','read'], true)) return $this->json($response, ['error'=>'操作无效'], 400);
        return $this->json($response->withHeader('Cache-Control', 'no-store'),
            \Pafish\Services\CollaborationInbox::load($action, (int) ($body['offset'] ?? 0)));
    }

    public function patterns(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody() ?? [];
        if (!Auth::can('posts.manage') && !Auth::can('pages.manage')) return $this->json($response, ['error'=>'无权限'], 403);
        if (!Session::verifyCsrf((string) ($body['_csrf'] ?? ''))) return $this->json($response, ['error'=>'请求已过期'], 419);
        try {
            return $this->json($response->withHeader('Cache-Control', 'no-store'), \Pafish\Services\ContentPatterns::handle((int) Auth::id(), $body));
        } catch (\InvalidArgumentException $e) {
            return $this->json($response, ['error'=>$e->getMessage()], 400);
        }
    }

    public function shared(Request $request, Response $response, array $args): Response
    {
        $type = $args['type'] ?? '';
        $id = (int) ($args['id'] ?? 0);
        if (!in_array($type, ['post','page'], true) || !$id) return $response->withStatus(404);
        $fields = $type === 'post' ? ',author_id,deleted_at' : '';
        $row = DB::fetchOne("SELECT title,content_version{$fields} FROM {$type}s WHERE id=?", [$id]);
        $access = $row && empty($row['deleted_at']) ? CollaborationMembers::role($type, $id, $row) : null;
        if (!$access) {
            $response->getBody()->write('当前账号没有访问权限，或邀请已过期。');
            return $response->withStatus(403)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        if ($access === 'owner') return $this->redirect($response, "/admin/{$type}s/{$id}/edit#collaborate");
        $provider = \Pafish\Services\Editor::configured($type);
        if ($provider['id'] !== 'blocks') {
            $response->getBody()->write('本站尚未启用块编辑器。');
            return $response->withStatus(409)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        $response->getBody()->write($this->render('content-shared', compact('row','type','id','access','provider'), 'admin.dashboard'));
        return $response->withHeader('Cache-Control', 'no-store');
    }

    public function collab(Request $request, Response $response, array $args): Response
    {
        $body = $request->getParsedBody() ?? [];
        if (!Session::verifyCsrf((string) ($body['_csrf'] ?? ''))) {
            return $this->json($response, ['error' => t('js.session_page_expired_message')], 419);
        }
        try {
            $result = ContentCollaboration::sync((string) ($args['type'] ?? ''), (int) ($args['id'] ?? 0), $body);
            return $this->json($response->withHeader('Cache-Control', 'no-store'), $result, $result['status'] ?? 200);
        } catch (\JsonException|\InvalidArgumentException $e) {
            return $this->json($response, ['error' => '协作数据无效'], 400);
        }
    }

    /** POST /admin/content/{type}/{id}/lock：action=acquire|heartbeat|release|status */
    public function lock(Request $request, Response $response, array $args): Response
    {
        $target = $this->target($args, $response);
        if ($target instanceof Response) {
            return $target;
        }
        [$type, $id] = $target;
        $body = $request->getParsedBody() ?? [];
        if (!Session::verifyCsrf((string) ($body['_csrf'] ?? ''))) {
            return $this->json($response, ['error' => t('js.session_page_expired_message'), 'code' => 'CSRF_EXPIRED'], 419);
        }
        $user = Auth::user() ?? [];
        $userId = (int) ($user['id'] ?? 0);
        $name = trim((string) ($user['nickname'] ?? '')) ?: (string) ($user['username'] ?? '');
        $action = (string) ($body['action'] ?? 'acquire');
        $token = is_string($body['token'] ?? null) ? (string) $body['token'] : '';
        if ($action === 'heartbeat') {
            return $this->json($response, ['ok' => ContentLock::heartbeat($type, $id, $userId, $token)]);
        }
        if ($action === 'release') {
            return $this->json($response, ['ok' => ContentLock::release($type, $id, $userId, $token)]);
        }
        if ($action === 'status') {
            return $this->json($response, ['ok' => true] + ContentLock::status($type, $id, $userId));
        }
        return $this->json($response, ['ok' => true] + ContentLock::acquire($type, $id, $userId, $name));
    }

    /** GET /admin/content/{type}/{id}/revisions */
    public function revisions(Request $request, Response $response, array $args): Response
    {
        $target = $this->target($args, $response);
        if ($target instanceof Response) {
            return $target;
        }
        [$type, $id] = $target;
        return $this->json($response, ['ok' => true, 'items' => ContentHistory::list($type, $id)]);
    }

    /** GET /admin/content/{type}/{id}/revisions/page：修订历史页面（对比 + 恢复） */
    public function revisionsPage(Request $request, Response $response, array $args): Response
    {
        $target = $this->target($args, $response);
        if ($target instanceof Response) {
            return $target;
        }
        [$type, $id] = $target;
        $table = $type === 'post' ? 'posts' : 'pages';
        $row = DB::fetchOne("SELECT * FROM {$table} WHERE id = ?", [$id]);
        if ($row === null) {
            return $this->json($response, ['error' => '内容不存在'], 404);
        }
        $query = $request->getQueryParams();
        $compare = (int) ($query['compare'] ?? 0);
        $onlyTeam = ($query['scope'] ?? '') === 'collab';
        $history = ContentHistory::list($type, $id, ContentHistory::KEEP);
        $base = $compare && in_array($compare, array_map('intval', array_column($history, 'id')), true) ? ContentHistory::find($compare) : null;
        if (!$base) $compare = 0;
        $baseline = $base ?? $row;
        $currentText = ContentDiff::textFor((string) $baseline['content'], (string) ($baseline['content_format'] ?? 'markdown'));
        $revisions = [];
        $filtered = array_filter($history, static fn ($item) => (!$onlyTeam || $item['source'] === 'collab') && (int) $item['id'] !== $compare);
        $total = count($filtered);
        $pages = max(1, (int) ceil($total / 10));
        $page = max(1, min($pages, (int) ($query['page'] ?? 1)));
        foreach (array_slice($filtered, ($page - 1) * 10, 10) as $item) {
            $full = ContentHistory::find((int) $item['id']);
            if ($full === null) {
                continue;
            }
            $revisionText = ContentDiff::textFor((string) $full['content'], (string) $full['content_format']);
            $ops = ContentDiff::lines($currentText, $revisionText);
            $item['ops'] = $ops;
            $item['changed'] = ContentDiff::changedCount($ops);
            $item['added'] = count(array_filter($ops, static fn ($op) => $op['type'] === 'add'));
            $revisions[] = $item;
        }
        $html = $this->render('content-revisions', [
            'type' => $type,
            'contentId' => $id,
            'contentTitle' => (string) $row['title'],
            'contentVersion' => (int) ($row['content_version'] ?? 1),
            'revisions' => $revisions,
            'history' => $history, 'compare' => $compare, 'onlyTeam' => $onlyTeam,
            'page' => $page, 'pages' => $pages, 'total' => $total,
            'restoreBase' => url_to('/admin/content/' . $type . '/' . $id . '/revisions/'),
            'csrf' => Session::csrfToken(),
            'editUrl' => url_to('/admin/' . ($type === 'post' ? 'posts' : 'pages') . '/' . $id . '/edit'),
        ], 'admin.content_revisions');
        $response->getBody()->write($html);
        return $response;
    }

    /** POST /admin/content/{type}/{id}/revisions/{revisionId}/restore */
    public function restore(Request $request, Response $response, array $args): Response
    {
        $target = $this->target($args, $response);
        if ($target instanceof Response) {
            return $target;
        }
        [$type, $id] = $target;
        $body = $request->getParsedBody() ?? [];
        if (!Session::verifyCsrf((string) ($body['_csrf'] ?? ''))) {
            return $this->json($response, ['error' => t('js.session_page_expired_message'), 'code' => 'CSRF_EXPIRED'], 419);
        }
        $revision = ContentHistory::find((int) ($args['revisionId'] ?? 0));
        if ($revision === null || $revision['subject_type'] !== $type || (int) $revision['subject_id'] !== $id) {
            return $this->json($response, ['error' => '修订不存在'], 404);
        }
        $table = $type === 'post' ? 'posts' : 'pages';
        $expected = filter_var($body['content_version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($expected === false) {
            return $this->json($response, ['error' => '缺少有效的内容版本，请刷新页面后重试。'], 400);
        }
        $content = (string) $revision['content'];
        $format = Content::format($revision['content_format']);
        $text = Content::plain($content, $format);
        return MediaReferences::transaction(function () use ($response, $type, $id, $table, $expected, $content, $format, $text): Response {
            $current = DB::fetchOne("SELECT * FROM {$table} WHERE id = ? FOR UPDATE", [$id]);
            if ($current === null) {
                return $this->json($response, ['error' => '内容不存在'], 404);
            }
            $version = (int) $current['content_version'];
            if ($expected !== $version) {
                return $this->json($response, ['error' => '内容已被其他人修改，请刷新页面后重试。', 'code' => 'CONTENT_CONFLICT', 'currentVersion' => $version], 409);
            }
            if (DB::value('SELECT 1 FROM content_collab WHERE subject_type=? AND subject_id=? AND base_version=?
                AND expires_at>NOW() AND revision>seed_revision FOR UPDATE', [$type, $id, $version])) {
                return $this->json($response, ['error' => '有尚未归档的协作修改，请先保存协作稿再恢复修订。', 'code' => 'CONTENT_CONFLICT', 'currentVersion' => $version], 409);
            }
            ContentHistory::record($type, $id, $current, (int) Auth::id(), 'restore', '恢复修订前自动备份');
            DB::execute(
                "UPDATE {$table} SET content = ?, content_format = ?, content_text = ?, content_version = content_version + 1 WHERE id = ?",
                [$content, $format, $text, $id]
            );
            MediaReferences::sync($type, $id);
            return $this->json($response, ['ok' => true, 'contentVersion' => $version + 1, 'content' => $content, 'contentFormat' => $format]);
        });
    }

    /**
     * 校验类型、权限与目标存在性。
     *
     * @return array{0:string,1:int}|Response
     */
    private function target(array $args, Response $response): array|Response
    {
        $type = (string) ($args['type'] ?? '');
        $id = (int) ($args['id'] ?? 0);
        if (!in_array($type, ['post', 'page'], true)) {
            return $this->json($response, ['error' => '内容类型无效'], 400);
        }
        if (!Auth::can($type === 'page' ? 'pages.manage' : 'posts.manage')) {
            return $this->json($response, ['error' => '无权限'], 403);
        }
        $table = $type === 'post' ? 'posts' : 'pages';
        $row = $id > 0 ? DB::fetchOne('SELECT ' . ($type === 'post' ? 'author_id' : 'id') . " FROM {$table} WHERE id=?", [$id]) : null;
        if (!$row) {
            return $this->json($response, ['error' => $type === 'post' ? t('admin.post_not_found') : t('admin.page_not_found')], 404);
        }
        if ($type === 'post' && !Auth::isAdmin() && (int) $row['author_id'] !== (int) Auth::id()) {
            return $this->json($response, ['error' => '无权限'], 403);
        }
        return [$type, $id];
    }
}
