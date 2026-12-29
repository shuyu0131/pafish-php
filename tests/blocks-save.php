<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
define('PAFISH_ROOT', dirname(__DIR__));
require PAFISH_ROOT . '/vendor/autoload.php';
require PAFISH_ROOT . '/app/Core/helpers.php';
require __DIR__ . '/Fixtures/MySql.php';

use Pafish\Admin\PostsController;
use Pafish\Core\{Auth, Config, DB, Session, SqlScript, Url};
use Pafish\Services\{Content, Posts, Settings, Theme};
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
    DB::execute("INSERT INTO users(id,username,email,password_hash,role) VALUES(1,'blocks-admin','blocks@invalid.test','fixture','ADMIN')");
    \Pafish\Tests\authenticate(1);
    (new ReflectionProperty(Auth::class, 'user'))->setValue(null, null);
    $controller = new PostsController();
    $save = static function (array $body, ?int $id = null) use ($controller, $request): array {
        $args = $id === null ? [] : ['id' => $id];
        try {
            $response = $controller->save($request->withParsedBody($body), new Response(), $args);
            return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
        } catch (RuntimeException $e) {
            return [400, ['error' => $e->getMessage()]];
        }
    };

    $doc = ['version' => 1, 'blocks' => [
        ['id' => 'b_first001', 'type' => 'heading', 'props' => ['level' => 2], 'content' => [['type' => 'text', 'text' => '块标题']]],
        ['id' => 'b_first002', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '块正文关键词 NEEDLEBLOCK']]],
    ]];
    [$status, $result] = $save([
        'title' => '块文章', 'slug' => 'blocks-post', 'content' => json_encode($doc, JSON_UNESCAPED_UNICODE),
        'content_format' => 'blocks', 'action' => 'publish',
    ]);
    $check('Block article saves through the admin controller', $status === 200 && (int) ($result['id'] ?? 0) > 0);
    $id = (int) $result['id'];
    $row = DB::fetchOne('SELECT content_format, content_text, content_version FROM posts WHERE id=?', [$id]);
    $check('Block article persists blocks format and derived plain text', $row['content_format'] === 'blocks'
        && str_contains((string) $row['content_text'], 'NEEDLEBLOCK') && (int) $row['content_version'] === 1);

    $found = Posts::query(['search' => 'NEEDLEBLOCK']);
    $foundIds = array_map('intval', array_column($found['posts'] ?? [], 'id'));
    $check('Search finds block article through content_text', in_array($id, $foundIds, true));

    $doc['blocks'][1]['content'][0]['text'] = '更新后的正文';
    [$status] = $save([
        'title' => '块文章', 'slug' => 'blocks-post', 'content' => json_encode($doc, JSON_UNESCAPED_UNICODE),
        'content_format' => 'blocks', 'action' => 'publish',
    ], $id);
    $row = DB::fetchOne('SELECT content_format, content_text, content_version FROM posts WHERE id=?', [$id]);
    $check('Updating block article refreshes plain text and bumps version', $status === 200
        && str_contains((string) $row['content_text'], '更新后的正文') && (int) $row['content_version'] === 2);

    [$status] = $save([
        'title' => '坏块', 'slug' => 'bad-blocks', 'content' => '{"blocks":[{"type":"image","props":{"url":"javascript:alert(1)"}}]}',
        'content_format' => 'blocks', 'action' => 'draft',
    ]);
    $check('Invalid block document is rejected on save', $status === 400);

    $html = Content::render(json_encode($doc, JSON_UNESCAPED_UNICODE), 'blocks');
    $check('Saved block article renders HTML', str_contains($html, '<h2>块标题</h2>') && str_contains($html, '更新后的正文'));
    echo $passed . " passed\n";
} finally {
    $pdo->cleanup();
}
