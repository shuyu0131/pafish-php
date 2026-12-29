<?php

declare(strict_types=1);

namespace Pafish\Admin;

use Pafish\Core\DB;
use Pafish\Services\Plugin;
use Pafish\Services\Settings;
use Pafish\Services\Slug;
use Pafish\Services\PermalinkRedirects;
use Pafish\Services\Permalinks;
use Pafish\Services\Theme;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * 页面管理
 * - 列表 / 新建 / 编辑 / 保存；可用模板校验；硬删除（无回收站）
 * - "设为首页"写入 settings.home_page_id（前台首页优先渲染该页面）
 */
final class PagesController extends AdminController
{
    private const PER_PAGE_OPTIONS = [10, 20, 50, 100];

    /** 页面模板选项：default + 激活主题 + 激活插件 */
    public static function templateOptions(): array
    {
        $options = ['default' => t('admin.system_default_template')];
        foreach (Theme::pageTemplates(Theme::active()) as $tpl) {
            $options[$tpl['name']] = t('admin.theme') . $tpl['title'];
        }
        foreach (Plugin::activeNames() as $name) {
            $desc = Plugin::describe($name);
            if ($desc['error'] !== null) {
                continue;
            }
            foreach (($desc['manifest']['pageTemplates'] ?? []) as $tpl) {
                $options[$tpl['name']] ??= t('admin.plugin') . $tpl['title'];
            }
        }
        return $options;
    }

    /** 列表 */
    public function index(Request $request, Response $response): Response
    {
        $this->guardAdmin();
        $perRaw = (int) ($_GET['per'] ?? 0);
        $perPref = (int) ($_COOKIE['admin_pages_per_page'] ?? 0);
        $per = in_array($perRaw, self::PER_PAGE_OPTIONS, true) ? $perRaw
            : (in_array($perPref, self::PER_PAGE_OPTIONS, true) ? $perPref : 20);
        if ($perRaw > 0 && $perRaw !== $perPref) {
            setcookie('admin_pages_per_page', (string) $per, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Lax']);
        }
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $q = trim((string) ($_GET['q'] ?? ''));
        $status = in_array((string) ($_GET['status'] ?? ''), ['PUBLISHED', 'DRAFT'], true)
            ? (string) $_GET['status'] : '';
        $where = ['1=1'];
        $params = [];
        if ($q !== '') {
            $where[] = '(title LIKE ? OR slug LIKE ?)';
            $params[] = "%{$q}%";
            $params[] = "%{$q}%";
        }
        if ($status !== '') {
            $where[] = 'status = ?';
            $params[] = $status;
        }
        $condition = implode(' AND ', $where);
        $total = (int) DB::value("SELECT COUNT(*) FROM pages WHERE {$condition}", $params);
        $totalPages = max(1, (int) ceil($total / $per));
        $page = min($page, $totalPages);
        $items = DB::fetchAll(
            "SELECT id, title, slug, status, template, updated_at FROM pages WHERE {$condition} ORDER BY updated_at DESC, id DESC LIMIT {$per} OFFSET " . (($page - 1) * $per),
            $params
        );
        $response->getBody()->write($this->render('pages', [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'totalPages' => $totalPages,
            'per' => $per,
            'perOptions' => self::PER_PAGE_OPTIONS,
            'filters' => ['q' => $q, 'status' => $status],
            'homePageId' => (string) Settings::get('home_page_id', ''),
            'templateOptions' => self::templateOptions(),
        ], t('admin.pages')));
        return $response;
    }

    /** 新建编辑器 */
    public function createEditor(Request $request, Response $response): Response
    {
        $this->guardAdmin();
        $response->getBody()->write($this->render('page-editor', [
            'isEdit' => false,
            'page' => null,
            'templateOptions' => self::templateOptions(),
            'headExtra' => editor_head_extra(),
        ], t('admin.new_page')));
        return $response;
    }

    /** 编辑编辑器 */
    public function editEditor(Request $request, Response $response, array $args): Response
    {
        $this->guardAdmin();
        $page = DB::fetchOne('SELECT * FROM pages WHERE id = ?', [(int) ($args['id'] ?? 0)]);
        if (!$page) {
            $this->flash('error', t('admin.page_not_found'));
            return $this->redirect($response, '/admin/pages');
        }
        $response->getBody()->write($this->render('page-editor', [
            'isEdit' => true,
            'page' => $page,
            'templateOptions' => self::templateOptions(),
            'headExtra' => editor_head_extra(),
        ], t('admin.edit_page')));
        return $response;
    }

    /** 保存页面。 */
    public function save(Request $request, Response $response, array $args): Response
    {
        $this->guardAdmin();
        $body = $request->getParsedBody() ?? [];
        $id = isset($args['id']) ? (int) $args['id'] : 0;

        try {
            $result = $this->savePage($body, $id > 0 ? $id : null);
        } catch (\RuntimeException $e) {
            if ($e instanceof \Pafish\Services\ContentConflictException) {
                if ($this->isAjax($request)) {
                    return $this->json($response, ['error' => $e->getMessage(), 'code' => 'CONTENT_CONFLICT', 'currentVersion' => $e->currentVersion()], 409);
                }
                $this->flash('error', $e->getMessage());
                return $this->redirect($response, "/admin/pages/{$id}/edit");
            }
            if ($this->isAjax($request)) {
                return $this->json($response, ['error' => $e->getMessage()], 400);
            }
            $this->flash('error', $e->getMessage());
            return $this->redirect($response, $id > 0 ? "/admin/pages/{$id}/edit" : '/admin/pages/new');
        }

        \Pafish\Core\Cache::clearPrefix('nav.');

        if ($this->isAjax($request)) {
            return $this->json($response, ['ok' => true, 'id' => $result['id'], 'contentVersion' => (int) ($result['contentVersion'] ?? 1)]);
        }
        $this->flash('success', $result['created'] ? t('admin.page_saved') : t('admin.page_updated'));
        return $this->redirect($response, "/admin/pages/{$result['id']}/edit");
    }

    /** 删除（硬删除，无回收站；删除首页页面时同步清空 home_page_id） */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $this->guardAdmin();
        $id = (int) ($args['id'] ?? 0);
        $commentEvents = [];
        \Pafish\Services\MediaReferences::transaction(static function () use ($id, &$commentEvents): void {
            if ((string) Settings::get('home_page_id', '') === (string) $id) {
                Settings::remove('home_page_id');
            }
            if ($id > 0) $commentEvents = \Pafish\Services\Comments::deleteForPage($id);
            if ($id > 0) \Pafish\Services\EntityMeta::deleteSubject('page', $id);
            foreach (DB::fetchAll('SELECT id FROM nav_items WHERE page_id = ? FOR UPDATE', [$id]) as $nav) {
                \Pafish\Services\MediaReferences::forget('nav', (int) $nav['id']);
            }
            \Pafish\Services\ContentCollaboration::purge('page', $id);
            DB::execute('DELETE FROM pages WHERE id = ?', [$id]);
            if ($id > 0) \Pafish\Services\MediaReferences::forget('page', $id);
        });
        \Pafish\Services\Comments::emit($commentEvents);
        \Pafish\Core\Cache::clearPrefix('nav.');
        if ($this->isAjax($request)) {
            return $this->json($response, ['ok' => true]);
        }
        $this->flash('success', t('admin.page_deleted'));
        return $this->redirect($response, '/admin/pages');
    }

    /** 设为首页 / 取消（写入 settings.home_page_id） */
    public function setHome(Request $request, Response $response): Response
    {
        $this->guardAdmin();
        $body = $request->getParsedBody() ?? [];
        $id = (int) ($body['id'] ?? 0);
        $set = (bool) ($body['set'] ?? false);

        if ($set) {
            $page = DB::fetchOne('SELECT id FROM pages WHERE id = ?', [$id]);
            if (!$page) {
                return $this->json($response, ['error' => t('admin.page_not_found')], 404);
            }
            Settings::set('home_page_id', (string) $id);
        } else {
            Settings::remove('home_page_id');
        }
        return $this->json($response, ['ok' => true]);
    }

    /** 保存逻辑：校验 + slug 去冲突 + 写入 */
    private function savePage(array $body, ?int $id = null): array
    {
        return \Pafish\Services\MediaReferences::transaction(function () use ($body, $id): array {
            $result = $this->persistPage($body, $id);
            \Pafish\Services\MediaReferences::sync('page', $result['id']);
            return $result;
        });
    }
    private function persistPage(array $body, ?int $id = null): array
    {
        $stored = $id !== null ? DB::fetchOne('SELECT * FROM pages WHERE id=? FOR UPDATE', [$id]) : null;
        if ($id !== null && $stored === null) throw new \RuntimeException(t('admin.page_not_found'));
        // 乐观锁：客户端带回 content_version 且与库中不一致，说明内容已被其它窗口或用户修改。
        if ($stored !== null && isset($body['content_version']) && is_scalar($body['content_version'])
            && trim((string) $body['content_version']) !== '') {
            $expectedVersion = (int) $body['content_version'];
            $currentVersion = (int) ($stored['content_version'] ?? 1);
            if ($expectedVersion > 0 && $expectedVersion !== $currentVersion) {
                throw new \Pafish\Services\ContentConflictException($currentVersion);
            }
        }
        if ($stored !== null) {
            \Pafish\Services\ContentCollaboration::checkSave('page', $id, (int) $stored['content_version'], $body);
        }
        $seo = \Pafish\Services\Content::seoFields($body, $stored ?? []);
        $title = trim((string) ($body['title'] ?? ''));
        if ($title === '') {
            throw new \RuntimeException(t('admin.title_is_required'));
        }
        if (mb_strlen($title) > 100) {
            throw new \RuntimeException(t('admin.title_cannot_exceed_100_characters'));
        }

        $slug = Slug::forSave(
            array_key_exists('slug', $body) ? (string) $body['slug'] : null,
            $title,
            $stored !== null ? (string) $stored['slug'] : null,
            static fn (string $candidate): bool => DB::fetchOne(
                'SELECT id FROM pages WHERE slug = ? AND (? IS NULL OR id <> ?) LIMIT 1',
                [$candidate, $id, $id]
            ) !== null,
            !empty($body['slug_auto']),
            100
        );
        if (mb_strlen($slug) > 100) {
            throw new \RuntimeException(t('admin.page_slug_cannot_exceed_100_characters'));
        }
        $status = ($body['status'] ?? '') === 'PUBLISHED' ? 'PUBLISHED' : 'DRAFT';

        // 保存时保留主题或插件暂时不可用的历史选择。
        $template = trim((string) ($body['template'] ?? ($stored['template'] ?? 'default')));
        if ($template === '') {
            $template = 'default';
        }
        if (!preg_match('/^[a-z0-9-]{1,40}$/', $template)) {
            throw new \RuntimeException(t('admin.template_names_can_contain_only_lowercase_letters_numbers'));
        }
        if ($template !== ($stored['template'] ?? null) && !array_key_exists($template, self::templateOptions())) {
            throw new \RuntimeException(t('admin.the_selected_page_template_is_unavailable_choose_another'));
        }

        $contentFormat = \Pafish\Services\Content::format($body['content_format'] ?? ($id !== null ? (DB::value('SELECT content_format FROM pages WHERE id = ?', [$id]) ?: 'markdown') : 'markdown'));
        $allowComments = $body['allow_comments'] ?? $stored['allow_comments'] ?? 1;
        if (!in_array($allowComments, [true, false, 1, 0, '1', '0'], true)) throw new \RuntimeException(t('admin.invalid_comments_setting'));
        $content = (string) ($body['content'] ?? '');
        if (mb_strlen($content) > 16000000) throw new \RuntimeException(t('admin.content_is_too_long'));
        if ($contentFormat === 'html') $content = \Pafish\Services\Content::sanitize($content);
        if ($contentFormat === 'blocks' && trim($content) !== '') $content = \Pafish\Services\Content::normalize($content, 'blocks');
        $contentText = \Pafish\Services\Content::plain($content, $contentFormat);

        if ($id !== null) {
            if ((string) $stored['content'] !== $content || (string) $stored['content_format'] !== $contentFormat) {
                $revisionSource = ((string) $stored['content_format'] !== 'blocks' && $contentFormat === 'blocks') ? 'import' : 'save';
                $summary = $revisionSource === 'import' ? '转为块文档前的原文' : '保存前自动备份';
                if (isset($body['collab_room'])) {
                    $revisionSource = 'collab';
                    $summary = '协作保存前快照 · 操作版本 ' . (int) $body['collab_revision'];
                }
                \Pafish\Services\ContentHistory::record('page', (int) $stored['id'], [
                    'title' => (string) $stored['title'],
                    'content' => (string) $stored['content'],
                    'content_format' => (string) $stored['content_format'],
                    'content_text' => $stored['content_text'] ?? null,
                ], (int) (\Pafish\Core\Auth::id() ?? 0), $revisionSource, $summary);
            }
            PermalinkRedirects::recordEntityChange('page', $stored, array_replace($stored, ['slug' => $slug, 'status' => $status]));
            DB::execute(
                'UPDATE pages SET title = ?, slug = ?, content = ?, content_format = ?, content_text = ?, status = ?, template = ?, allow_comments=?, seo_title=?, meta_description=?, updated_at = NOW(), content_version = content_version + 1 WHERE id = ?',
                [$title, $slug, $content, $contentFormat, $contentText, $status, $template, (int) (bool) $allowComments, $seo['seo_title'], $seo['meta_description'], $id]
            );
            \Pafish\Services\ContentCollaboration::checkpoint('page', $id, $body, $content, $contentFormat);
            return ['id' => $id, 'created' => false, 'contentVersion' => (int) DB::value('SELECT content_version FROM pages WHERE id = ?', [$id])];
        }

        // 新建：发布时记录 published_at
        $publishedAt = $status === 'PUBLISHED' ? date('Y-m-d H:i:s') : null;
        DB::execute(
            'INSERT INTO pages (title, slug, content, content_format, content_text, status, template, published_at, allow_comments, seo_title, meta_description, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            [$title, $slug, $content, $contentFormat, $contentText, $status, $template, $publishedAt, (int) (bool) $allowComments, $seo['seo_title'], $seo['meta_description']]
        );
        $newId = (int) DB::pdo()->lastInsertId();
        PermalinkRedirects::forgetPaths(Permalinks::paths('page', ['slug' => $slug]));
        return ['id' => $newId, 'created' => true, 'contentVersion' => 1];
    }
}
