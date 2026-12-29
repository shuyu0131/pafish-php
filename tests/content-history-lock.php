<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
define('PAFISH_ROOT', dirname(__DIR__));
require PAFISH_ROOT . '/vendor/autoload.php';
require PAFISH_ROOT . '/app/Core/helpers.php';
require __DIR__ . '/Fixtures/MySql.php';

use Pafish\Admin\PagesController;
use Pafish\Admin\PostsController;
use Pafish\Core\{Auth, Config, DB, Session, SqlScript, Url};
use Pafish\Services\{ContentHistory, ContentLock, Settings, Theme};
use Pafish\Tests\MySql;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

Config::load(Config::resolveFile(PAFISH_ROOT));
date_default_timezone_set('Asia/Shanghai');
Session::start();
Url::init('/index.php');
$pdo = new MySql('qa_core_' . bin2hex(random_bytes(6)) . '_');
(new ReflectionProperty(DB::class, 'pdo'))->setValue(null, $pdo);
$passed = 0;
$check = static function (string $label, bool $ok) use (&$passed): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    $passed++;
    echo 'PASS ' . $label . PHP_EOL;
};
$factory = new ServerRequestFactory();
$request = $factory->createServerRequest('POST', '/')->withHeader('X-Requested-With', 'XMLHttpRequest');
try {
    foreach (SqlScript::split(file_get_contents(PAFISH_ROOT . '/app/install/schema.sql')) as $sql) $pdo->query($sql);
    Settings::setMany(['active_theme' => 'default', 'active_plugins' => '[]', 'posts_per_page' => '10', 'home_page_id' => '']);
    Theme::reset();
    $check('Compact numbers preserve integer zeroes', compact_number(1000000) === '100万'
        && compact_number(1200000) === '120万' && compact_number(12500) === '1.3万');
    DB::execute("INSERT INTO users(id,username,email,password_hash,role) VALUES(1,'history-admin','history@invalid.test','fixture','ADMIN')");
    DB::execute("INSERT INTO users(id,username,email,password_hash,role) VALUES(2,'history-editor','editor@invalid.test','fixture','ADMIN')");
    \Pafish\Tests\authenticate(1);
    (new ReflectionProperty(Auth::class, 'user'))->setValue(null, null);

    $posts = new PostsController();
    $savePost = static function (array $body, ?int $id = null) use ($posts, $request): array {
        $args = $id === null ? [] : ['id' => $id];
        $response = $posts->save($request->withParsedBody($body), new Response(), $args);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    };

    [$status, $result] = $savePost(['title' => '历史测试', 'slug' => 'history-post', 'content' => 'v1 正文', 'content_format' => 'markdown', 'action' => 'publish']);
    $id = (int) ($result['id'] ?? 0);
    $check('Creating a post returns contentVersion 1', $status === 200 && $id > 0 && ($result['contentVersion'] ?? 0) === 1);

    [$status, $result] = $savePost(['title' => '历史测试', 'slug' => 'history-post', 'content' => 'v2 正文', 'content_format' => 'markdown', 'action' => 'publish', 'content_version' => 1], $id);
    $check('Saving with the current version succeeds and bumps the version', $status === 200 && ($result['contentVersion'] ?? 0) === 2);
    $revisions = ContentHistory::list('post', $id);
    $check('Saving changed content records the previous snapshot', count($revisions) === 1
        && $revisions[0]['source'] === 'save' && $revisions[0]['content_format'] === 'markdown'
        && str_contains((string) $revisions[0]['preview'], 'v1 正文'));

    [$status, $result] = $savePost(['title' => '历史测试', 'slug' => 'history-post', 'content' => 'v3 正文', 'content_format' => 'markdown', 'action' => 'publish', 'content_version' => 1], $id);
    $check('Saving with a stale version returns 409 CONTENT_CONFLICT', $status === 409
        && ($result['code'] ?? '') === 'CONTENT_CONFLICT' && ($result['currentVersion'] ?? 0) === 2);
    $check('Rejected save does not change the stored content', DB::value('SELECT content FROM posts WHERE id = ?', [$id]) === 'v2 正文'
        && (int) DB::value('SELECT content_version FROM posts WHERE id = ?', [$id]) === 2);

    $blocksJson = json_encode(['version' => 1, 'blocks' => [['id' => 'b_hist0001', 'type' => 'paragraph', 'props' => [], 'content' => [['type' => 'text', 'text' => '块正文', 'marks' => []]]]]], JSON_UNESCAPED_UNICODE);
    [$status, $result] = $savePost(['title' => '历史测试', 'slug' => 'history-post', 'content' => $blocksJson, 'content_format' => 'blocks', 'action' => 'publish', 'content_version' => 2], $id);
    $revisions = ContentHistory::list('post', $id);
    $check('Converting Markdown to blocks records the original as an import revision', $status === 200
        && ($result['contentVersion'] ?? 0) === 3
        && $revisions[0]['source'] === 'import' && $revisions[0]['content_format'] === 'markdown'
        && str_contains((string) $revisions[0]['preview'], 'v2 正文'));
    $full = ContentHistory::find((int) $revisions[0]['id']);
    $check('Revision lookup returns the full original content', $full !== null && $full['content'] === 'v2 正文');

    // 后台 JSON 接口：编辑占用、修订列表与恢复。
    $meta = new \Pafish\Admin\ContentMetaController();
    $csrf = Session::csrfToken();
    $withCsrf = static fn (array $body): array => $body + ['_csrf' => $csrf];
    $response = $meta->lock($request->withParsedBody($withCsrf(['action' => 'status'])), new Response(), ['type' => 'post', 'id' => $id]);
    $json = json_decode((string) $response->getBody(), true);
    $check('Lock endpoint reports status with CSRF', $response->getStatusCode() === 200 && ($json['ok'] ?? false) === true && array_key_exists('locked', $json));
    $response = $meta->lock($request->withParsedBody(['action' => 'status']), new Response(), ['type' => 'post', 'id' => $id]);
    $check('Lock endpoint rejects missing CSRF', $response->getStatusCode() === 419);
    $response = $meta->lock($request->withParsedBody($withCsrf(['action' => 'acquire'])), new Response(), ['type' => 'post', 'id' => $id]);
    $json = json_decode((string) $response->getBody(), true);
    $lockToken = (string) ($json['token'] ?? '');
    $check('Lock endpoint acquires a lock for the current user', $response->getStatusCode() === 200 && ($json['acquired'] ?? false) === true && strlen($lockToken) === 64);
    $response = $meta->lock($request->withParsedBody($withCsrf(['action' => 'release', 'token' => $lockToken])), new Response(), ['type' => 'post', 'id' => $id]);
    $json = json_decode((string) $response->getBody(), true);
    $check('Lock endpoint releases with the matching token', $response->getStatusCode() === 200 && ($json['ok'] ?? false) === true);

    $response = $meta->revisions($request, new Response(), ['type' => 'post', 'id' => $id]);
    $json = json_decode((string) $response->getBody(), true);
    $check('Revisions endpoint lists snapshots', $response->getStatusCode() === 200 && ($json['ok'] ?? false) === true && count($json['items'] ?? []) === 2);
    $importRevisionId = (int) ($revisions[0]['id'] ?? 0);
    $response = $meta->restore($request->withParsedBody($withCsrf(['content_version' => 2])), new Response(), ['type' => 'post', 'id' => $id, 'revisionId' => $importRevisionId]);
    $json = json_decode((string) $response->getBody(), true);
    $check('Restoring a revision checks the current content version', $response->getStatusCode() === 409 && ($json['code'] ?? '') === 'CONTENT_CONFLICT');
    $response = $meta->restore($request->withParsedBody($withCsrf([])), new Response(), ['type' => 'post', 'id' => $id, 'revisionId' => $importRevisionId]);
    $check('Restore requires a valid version', $response->getStatusCode() === 400);
    $locked = false;
    $pdo->afterExecute = static function (string $sql) use ($pdo, &$locked): void {
        if (str_contains($sql, 'SELECT * FROM') && str_contains($sql, 'posts WHERE id = ? FOR UPDATE')) {
            $locked = $pdo->inTransaction();
        }
    };
    $response = $meta->restore($request->withParsedBody($withCsrf(['content_version' => 3])), new Response(), ['type' => 'post', 'id' => $id, 'revisionId' => $importRevisionId]);
    $pdo->afterExecute = null;
    $check('Restore reads the current version under a transactional lock', $locked);
    $json = json_decode((string) $response->getBody(), true);
    $check('Restoring a revision restores content, format and bumps version', $response->getStatusCode() === 200
        && ($json['contentVersion'] ?? 0) === 4 && ($json['contentFormat'] ?? '') === 'markdown'
        && DB::value('SELECT content FROM posts WHERE id = ?', [$id]) === 'v2 正文');
    $restoredRevs = ContentHistory::list('post', $id);
    $check('Restoring records a restore revision of the replaced content', ($restoredRevs[0]['source'] ?? '') === 'restore'
        && str_contains((string) $restoredRevs[0]['preview'], '块正文'));

    // 修订历史页面：与当前内容对比并给出恢复表单。
    $pageResponse = $meta->revisionsPage($request, new Response(), ['type' => 'post', 'id' => $id]);
    $pageHtml = (string) $pageResponse->getBody();
    $check('Revisions page renders one card per snapshot', $pageResponse->getStatusCode() === 200
        && substr_count($pageHtml, 'class="card admin-revision-card"') === 3
        && str_contains($pageHtml, 'data-revision-id="' . $importRevisionId . '"'));
    $check('Revisions page includes diff lines against the current content', str_contains($pageHtml, 'admin-diff-line is-del')
        && str_contains($pageHtml, 'admin-diff-line is-add') && str_contains($pageHtml, '块正文'));
    $check('Revisions page offers a restore form for each snapshot with CSRF and version', str_contains($pageHtml, 'action="' . url_to('/admin/content/post/' . $id . '/revisions/' . $importRevisionId . '/restore') . '"')
        && str_contains($pageHtml, 'name="content_version" value="4"') && str_contains($pageHtml, 'name="_csrf"'));
    $check('Revisions page links back to the editor', str_contains($pageHtml, url_to('/admin/posts/' . $id . '/edit')));
    $missingPage = $meta->revisionsPage($request, new Response(), ['type' => 'post', 'id' => 999999]);
    $check('Revisions page returns 404 for a missing target', $missingPage->getStatusCode() === 404);

    for ($i = 0; $i < 55; $i++) {
        ContentHistory::record('post', $id, ['title' => '历史测试', 'content' => '批量 ' . $i, 'content_format' => 'markdown'], 1, 'save');
    }
    $check('Revision history keeps only the newest 50 snapshots', count(ContentHistory::list('post', $id, 100)) === ContentHistory::KEEP);
    $older = $meta->revisionsPage($request->withQueryParams(['page'=>'2']), new Response(), ['type'=>'post','id'=>$id]);
    $check('Revision comparison paginates and shows older snapshots', substr_count((string) $older->getBody(), 'data-revision-id=') === 10
        && str_contains((string) $older->getBody(), '批量 44'));

    $rejected = false;
    try { ContentHistory::record('user', 1, ['content' => 'x']); } catch (InvalidArgumentException) { $rejected = true; }
    $check('Revision history rejects unsupported subject types', $rejected);

    // 页面：同样的冲突检测与修订记录。
    $pages = new PagesController();
    $savePage = static function (array $body, ?int $id = null) use ($pages, $request): array {
        $args = $id === null ? [] : ['id' => $id];
        $response = $pages->save($request->withParsedBody($body), new Response(), $args);
        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    };
    [$status, $result] = $savePage(['title' => '历史页面', 'slug' => 'history-page', 'content' => '页面 v1', 'content_format' => 'markdown', 'status' => 'DRAFT']);
    $pageId = (int) ($result['id'] ?? 0);
    $check('Creating a page returns contentVersion 1', $status === 200 && $pageId > 0 && ($result['contentVersion'] ?? 0) === 1);
    [$status, $result] = $savePage(['title' => '历史页面', 'slug' => 'history-page', 'content' => '页面 v2', 'content_format' => 'markdown', 'status' => 'DRAFT', 'content_version' => 1], $pageId);
    $check('Updating a page with the current version records a revision', $status === 200
        && count(ContentHistory::list('page', $pageId)) === 1);
    [$status, $result] = $savePage(['title' => '历史页面', 'slug' => 'history-page', 'content' => '页面 v3', 'content_format' => 'markdown', 'status' => 'DRAFT', 'content_version' => 1], $pageId);
    $check('Stale page version returns 409 CONTENT_CONFLICT', $status === 409 && ($result['code'] ?? '') === 'CONTENT_CONFLICT' && ($result['currentVersion'] ?? 0) === 2);
    $pageRevs = $meta->revisionsPage($request, new Response(), ['type' => 'page', 'id' => $pageId]);
    $pageRevsHtml = (string) $pageRevs->getBody();
    $check('Revisions page works for pages too', $pageRevs->getStatusCode() === 200
        && str_contains($pageRevsHtml, 'class="card admin-revision-card"')
        && str_contains($pageRevsHtml, url_to('/admin/pages/' . $pageId . '/edit'))
        && str_contains($pageRevsHtml, url_to('/admin/content/page/' . $pageId . '/revisions/')));

    $payload = ['format' => 'pafish-content',
        'posts' => [['slug' => 'history-post', 'content' => 'imported post']],
        'pages' => [['slug' => 'history-page', 'content' => 'imported page']],
    ];
    \Pafish\Services\ContentTransfer::import($payload, 'update');
    foreach (['post' => $id, 'page' => $pageId] as $kind => $key) {
        $latest = ContentHistory::list($kind, $key, 1)[0];
        $check("Import snapshots the previous $kind", $latest['source'] === 'import'
            && $latest['preview'] === ($kind === 'post' ? 'v2 正文' : '页面 v2'));
        $save = $kind === 'post' ? $savePost : $savePage;
        [$code, $reply] = $save(['title' => 'old', 'content' => 'old', 'action' => 'draft', 'status' => 'DRAFT',
            'content_version' => $kind === 'post' ? 4 : 2], $key);
        $check("Import invalidates a stale $kind editor", $code === 409 && $reply['code'] === 'CONTENT_CONFLICT'
            && DB::value("SELECT content FROM {$kind}s WHERE id=?", [$key]) === "imported $kind");
    }

    // Verify the core protocol even when the optional editor package is not checked out.
    $pageBase = (int) DB::value('SELECT content_version FROM pages WHERE id=?', [$pageId]);
    $sync = static function (array $fields) use ($meta, $request, $withCsrf, $pageId, $pageBase): array {
        $res = $meta->collab($request->withParsedBody($withCsrf($fields + ['base' => $pageBase, 'client' => str_repeat('a', 24)])),
            new Response(), ['type' => 'page', 'id' => $pageId]);
        return [$res->getStatusCode(), json_decode((string) $res->getBody(), true)];
    };
    [$code, $joined] = $sync(['action' => 'join']);
    $check('Pages can open a shared draft from Markdown', $code === 200 && $joined['revision'] === 0 && $joined['seed']['blocks'][0]['type'] === 'paragraph');
    $room = $joined['room'];
    $note = ['request' => str_repeat('1', 24), 'kind' => 'create', 'name' => 'not-the-author',
        'block' => $joined['seed']['blocks'][0]['id'], 'quote' => 'imported', 'offset' => 0, 'text' => '内部批注'];
    $sendNote = ['room' => $room, 'since' => 0, 'note' => json_encode($note)];
    [, $recorded] = $sync($sendNote);
    [, $again] = $sync($sendNote);
    $check('Page notes use server identity and survive retry without changing the body revision',
        $recorded['revision'] === 0 && count($again['notes']) === 1 && $again['notes'][0]['name'] !== 'not-the-author'
        && $recorded['notes'] === $again['notes']);
    $cursor = $recorded['notes'][0]['id'];
    [, $invalid] = $sync(['room' => $room, 'since' => 0, 'noteCursor' => $cursor,
        'note' => json_encode(['kind' => 'reply', 'request' => str_repeat('2', 24), 'thread' => '99999999', 'text' => '无效回复'])]);
    $check('Missing note thread is rejected without cancelling sync', $invalid['ok'] && $invalid['noteError'] && !$invalid['notes']);
    $mention = static fn (array $targets) => $sync(['room' => $room, 'since' => 0, 'noteCursor' => $cursor,
        'note' => json_encode(['kind' => 'reply', 'request' => str_repeat('3', 24), 'thread' => $cursor,
            'text' => '请核对', 'mentions' => $targets])])[1];
    $check('Only other online document members can be mentioned', $mention(['1'])['noteError'] && $mention(['2'])['noteError']);
    \Pafish\Tests\authenticate(2);
    [, $guest] = $sync(['action' => 'join', 'viewPos' => -50, 'viewRatio' => 2000]);
    $guestPeer = $guest['peers'][1];
    $check('Viewport bounds and authenticated member ID', $guestPeer['userId'] === '2' && $guestPeer['viewPos'] === -1 && $guestPeer['viewRatio'] === 1000);
    \Pafish\Tests\authenticate(1);
    $sent = $mention(['2','2']);
    $retried = $mention(['2']);
    $check('Duplicate mentions and retries create one recipient, with server display name',
        $sent['notes'] === $retried['notes'] && count($sent['notes']) === 1 && $sent['notes'][0]['mentions'][2] === 'history-editor'
        && !$sent['notes'][0]['mentioned'] && (int) DB::value('SELECT COUNT(*) FROM content_mentions') === 1);
    $read = ['room' => $room, 'since' => 0, 'readMention' => $sent['notes'][0]['id']];
    $sync($read);
    \Pafish\Tests\authenticate(2);
    [, $inbox] = $sync(['action' => 'join']);
    [, $seen] = $sync($read);
    $check('Only recipient can mark a mention read', $inbox['notes'][1]['unread'] && $seen['notes'][1]['mentioned']
        && !$seen['notes'][1]['unread'] && $seen['readMention'] === $read['readMention']);
    \Pafish\Tests\authenticate(1);
    DB::execute("UPDATE content_collab SET expires_at=DATE_SUB(NOW(),INTERVAL 1 DAY) WHERE subject_type='page' AND subject_id=?", [$pageId]);
    [, $rejoined] = $sync(['action' => 'join']);
    $check('Markdown notes keep their original anchor in a fresh room', $rejoined['room'] !== $room
        && $rejoined['notes'][0]['block'] === $rejoined['seed']['blocks'][0]['id']);
    $room = $rejoined['room'];
    $change = ['room' => $room, 'since' => 0, 'anchor' => 2, 'head' => 2,
        'steps' => '[{"stepType":"replace","from":1,"to":1,"slice":{"content":[{"type":"text","text":"A"}]}}]'];
    [, $first] = $sync($change);
    [, $retry] = $sync($change);
    $check('Retried steps are acknowledged once without publishing', $first['revision'] === 1 && $retry['revision'] === 1
        && $first['batches'] === $retry['batches'] && DB::value('SELECT content FROM pages WHERE id=?', [$pageId]) === 'imported page');
    [$code, $second] = $sync(['action' => 'join', 'client' => str_repeat('b', 24)]);
    $check('New clients receive the same seed, steps and peer positions', $code === 200 && count($second['peers']) === 2
        && $second['peers'][0]['head'] === 2 && $second['seed'] === $joined['seed'] && $second['batches'] === $first['batches']);
    $saveShared = ['title' => '历史页面', 'slug' => 'history-page', 'content' => 'Aimported page', 'status' => 'DRAFT', 'content_version' => $pageBase];
    $check('Saving an older non-shared form cannot overwrite shared edits', $savePage($saveShared, $pageId)[0] === 409);
    $revisionId = ContentHistory::list('page', $pageId)[0]['id'];
    $restorePage = $meta->restore($request->withParsedBody($withCsrf(['content_version' => $pageBase])), new Response(),
        ['type' => 'page', 'id' => $pageId, 'revisionId' => $revisionId]);
    $check('Restoring history cannot discard unsaved collaboration steps', $restorePage->getStatusCode() === 409);
    $check('Server requires a matching room revision', $savePage($saveShared + ['collab_room' => $room, 'collab_revision' => 0], $pageId)[0] === 409);
    [$code, $saved] = $savePage($saveShared + ['collab_room' => $room, 'collab_revision' => 1], $pageId);
    $check('Explicit page save closes the room atomically', $code === 200 && $saved['contentVersion'] === $pageBase + 1 && $sync($change)[0] === 409);
    $check('Private notes survive closing a room', DB::value("SELECT payload FROM content_notes WHERE subject_type='page' AND subject_id=?", [$pageId]) !== null);
    $base = $pageBase + 1;
    [, $again] = $sync(['action' => 'join', 'base' => $base]);
    $pageChange = ['base' => $base, 'room' => $again['room']] + $change;
    $sync($pageChange);
    $doc = $again['seed'];
    $doc['blocks'][0]['content'][0]['text'] = 'AAimported page';
    [$code, $checkpoint] = $savePage(['content_version' => $base, 'content' => json_encode($doc), 'content_format' => 'blocks',
        'collab_room' => $again['room'], 'collab_revision' => 1, 'collab_continue' => '1'] + $saveShared, $pageId);
    [, $next] = $sync(['action' => 'join', 'base' => $base + 1]);
    $check('Page checkpoint is replayed exactly once for new clients', $code === 200 && $checkpoint['contentVersion'] === $base + 1
        && $next['room'] === $again['room'] && $next['seedRevision'] === 1 && !$next['batches']
        && $next['seed']['blocks'][0]['content'][0]['text'] === 'AAimported page');
    [, $continued] = $sync(['since' => 1] + $pageChange);
    $check('Existing page clients continue after checkpoint', $continued['revision'] === 2 && $continued['base'] === $base + 1);
    $teamHistory = ContentHistory::list('page', $pageId);
    $check('Collaborative saves record the saver and type', $teamHistory[0]['source'] === 'collab' && $teamHistory[0]['saved_by'] === 'history-admin');
    $compare = $meta->revisionsPage($request->withQueryParams(['compare'=>$teamHistory[0]['id'], 'scope'=>'collab']), new Response(), ['type'=>'page','id'=>$pageId]);
    $compareHtml = (string) $compare->getBody();
    $check('Historical baseline and collaboration filter omit unrelated snapshots', str_contains($compareHtml, '#' . $teamHistory[0]['id'] . ' → #' . $teamHistory[1]['id'])
        && substr_count($compareHtml, 'data-revision-id=') === 1);
    \Pafish\Services\ContentCollaboration::purge('page', $pageId);
    $check('Permanent cleanup removes private discussions', DB::value("SELECT payload FROM content_notes WHERE subject_type='page' AND subject_id=?", [$pageId]) === null);
    $check('Permanent cleanup also removes mentions', (int) DB::value('SELECT COUNT(*) FROM content_mentions') === 0);

    // 编辑占用租约。
    $lock = ContentLock::acquire('post', $id, 1, '历史管理员');
    $check('First user acquires the edit lock', $lock['acquired'] === true && is_string($lock['token']) && strlen($lock['token']) === 64);
    $other = ContentLock::acquire('post', $id, 2, '另一位管理员');
    $check('Another user cannot acquire an active lock and sees the holder', $other['acquired'] === false
        && ($other['holder']['user_id'] ?? 0) === 1 && ($other['holder']['user_name'] ?? '') === '历史管理员');
    $status = ContentLock::status('post', $id, 2);
    $check('Lock status reports holder for other users', $status['locked'] === true && $status['mine'] === false && ($status['holder']['user_id'] ?? 0) === 1);
    $check('Heartbeat extends the lease only with the matching token', ContentLock::heartbeat('post', $id, 1, $lock['token']) === true
        && ContentLock::heartbeat('post', $id, 1, str_repeat('0', 64)) === false);
    $check('Another user cannot release the lock', ContentLock::release('post', $id, 2, $lock['token']) === false
        && ContentLock::status('post', $id, 2)['locked'] === true);
    $check('Owner releases the lock', ContentLock::release('post', $id, 1, $lock['token']) === true
        && ContentLock::status('post', $id, 2)['locked'] === false);
    $again = ContentLock::acquire('post', $id, 2, '另一位管理员');
    DB::execute('UPDATE content_locks SET expires_at = ? WHERE subject_type = ? AND subject_id = ?', [date('Y-m-d H:i:s', time() - 60), 'post', $id]);
    $expired = ContentLock::status('post', $id, 1);
    $taken = ContentLock::acquire('post', $id, 1, '历史管理员');
    $check('Expired locks are treated as free', $again['acquired'] === true && $expired['locked'] === false && $taken['acquired'] === true);
    echo $passed . " passed\n";
} finally {
    Settings::reset();
    Theme::reset();
    $pdo->cleanup();
    ob_end_flush();
}
