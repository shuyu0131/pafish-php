<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();
define('PAFISH_ROOT', dirname(__DIR__));
require PAFISH_ROOT . '/vendor/autoload.php';
require PAFISH_ROOT . '/app/Core/helpers.php';
require __DIR__ . '/Fixtures/MySql.php';

use Pafish\Core\{Config, DB, HttpMiddleware, RequestPath, Session, SqlScript, Url};
use Pafish\Services\{AiContent, Permalinks, Settings, Theme};
use Pafish\Tests\MySql;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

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
$createApp = static function () {
    AppFactory::setContainer(new DI\Container());
    $app = AppFactory::create();
    require PAFISH_ROOT . '/app/Http/routes.php';
    HttpMiddleware::install($app,
        static fn (string $path, ?string $query = null): array => RequestPath::normalize($path, '', $query), false);
    return $app;
};
$siteBase = rtrim((string) Config::get('site_url', ''), '/');
try {
    foreach (SqlScript::split(file_get_contents(PAFISH_ROOT . '/app/install/schema.sql')) as $sql) $pdo->query($sql);
    \Pafish\Services\Migrator::run($pdo, PAFISH_ROOT . '/migrations');
    Settings::setMany([
        'active_theme' => 'default', 'active_plugins' => '[]', 'comments_enabled' => 'false',
        'site_name' => 'AI 内容站', 'site_description' => '把内容交给 AI 阅读',
        'permalink_structure' => '/post/%postname%', 'page_permalink_structure' => '/pages/%pagename%',
        'api_enabled' => 'true', 'api_key' => 'fixture-ai', 'api_rate_limit' => '0',
    ]);
    Theme::reset();
    DB::execute("INSERT INTO users(id,username,nickname,email,password_hash,role) VALUES(1,'ai-author','作者小明','ai@invalid.test','fixture','ADMIN')");
    $blocks = \Pafish\Services\Blocks\Document::toJson(['version' => 1, 'blocks' => [
        ['type' => 'heading', 'props' => ['level' => 2], 'content' => [['type' => 'text', 'text' => '块标题']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '块段落']]],
        ['type' => 'faq', 'props' => ['items' => [
            ['question' => '如何导出？', 'answer' => '在文章地址后加 .md。'],
            ['question' => '有结构化数据吗？', 'answer' => 'FAQ 会输出 JSON-LD。'],
        ]]],
    ]]);
    DB::execute('INSERT INTO posts(id,title,slug,excerpt,meta_description,content,content_format,status,published_at,updated_at,deleted_at,password,author_id) VALUES
        (10,?,?,?,?,?,?,?,?,?,?,?,1),
        (11,?,?,?,?,?,?,?,?,?,?,?,1),
        (12,?,?,?,?,?,?,?,?,?,?,?,1),
        (13,?,?,?,?,?,?,?,?,?,?,?,1),
        (14,?,?,?,?,?,?,?,?,?,?,?,1),
        (15,?,?,?,?,?,?,?,?,?,?,?,1),
        (16,?,?,?,?,?,?,?,?,?,?,?,1)',
        [
            'Markdown 文章', 'md-markdown', '摘要文字', '', "## 二级标题\n\n第一段 **加粗**\n\n- 列表项", 'markdown', 'PUBLISHED', '2024-01-02 10:00:00', '2024-01-03 09:00:00', null, null,
            '块文章', 'md-blocks', '', '块文章描述', $blocks, 'blocks', 'PUBLISHED', '2024-01-04 10:00:00', '2024-01-05 09:00:00', null, null,
            'HTML 文章', 'md-html', '', '', '<h2>HTML 标题</h2><p>段落 <strong>粗</strong></p>', 'html', 'PUBLISHED', '2024-01-06 10:00:00', '2024-01-06 10:00:00', null, null,
            '草稿文章', 'md-draft', '', '', '草稿正文', 'markdown', 'DRAFT', null, '2024-01-06 10:00:00', null, null,
            '密码文章', 'md-password', '', '', '密码正文', 'markdown', 'PUBLISHED', '2024-01-06 10:00:00', '2024-01-06 10:00:00', null, password_hash('fixture-password', PASSWORD_BCRYPT, ['cost' => 4]),
            '定时文章', 'md-future', '', '', '未来正文', 'markdown', 'PUBLISHED', '2099-01-01 00:00:00', '2024-01-06 10:00:00', null, null,
            '回收站文章', 'md-deleted', '', '', '删除正文', 'markdown', 'PUBLISHED', '2024-01-06 10:00:00', '2024-01-06 10:00:00', '2024-01-07 10:00:00', null,
        ]
    );
    DB::execute("INSERT INTO pages(id,title,slug,content,content_format,status,published_at,updated_at) VALUES
        (20,'关于我们','about',?, 'markdown','PUBLISHED','2024-01-01 00:00:00','2024-01-02 00:00:00'),
        (21,'草稿页面','page-draft','草稿页面正文','markdown','DRAFT',NULL,'2024-01-02 00:00:00')", ["欢迎访问。\n\n- 第一条"]);
    $app = $createApp();
    // 每个请求前清空模板上下文（生产环境每个请求是独立进程，同一进程内的测试需手动隔离）。
    $get = static function (string $path) use ($app, $factory) {
        $GLOBALS['pafish_tpl_ctx'] = [];
        return $app->handle($factory->createServerRequest('GET', $path));
    };

    // 1. 文章 Markdown 端点
    $response = $get('/post/md-markdown.md');
    $md = (string) $response->getBody();
    $check('Markdown post endpoint returns text/markdown with front matter and body', $response->getStatusCode() === 200
        && str_starts_with($response->getHeaderLine('Content-Type'), 'text/markdown')
        && str_starts_with($md, "---\n")
        && str_contains($md, 'title: "Markdown 文章"')
        && str_contains($md, 'description: "摘要文字"')
        && str_contains($md, 'url: "' . $siteBase . '/post/md-markdown"')
        && str_contains($md, 'author: "作者小明"')
        && str_contains($md, 'published: "2024-01-02T10:00:00+08:00"')
        && str_contains($md, '# Markdown 文章')
        && str_contains($md, "## 二级标题")
        && str_contains($md, '第一段 **加粗**')
        && str_contains($md, '- 列表项'));

    // 2. 块文档转 Markdown，FAQ 也转成可读文本
    $response = $get('/post/md-blocks.md');
    $mdBlocks = (string) $response->getBody();
    $check('Blocks post converts to Markdown with headings, paragraphs and FAQ text', $response->getStatusCode() === 200
        && str_contains($mdBlocks, '## 块标题') && str_contains($mdBlocks, '块段落')
        && str_contains($mdBlocks, '**如何导出？**') && str_contains($mdBlocks, '在文章地址后加 .md。')
        && str_contains($mdBlocks, 'description: "块文章描述"'));

    // 3. HTML 正文也统一转成 Markdown
    $response = $get('/post/md-html.md');
    $mdHtml = (string) $response->getBody();
    $check('HTML post converts to Markdown', $response->getStatusCode() === 200
        && str_contains($mdHtml, '## HTML 标题') && str_contains($mdHtml, '**粗**'));

    // 4. 非公开内容 404
    foreach (['md-draft', 'md-password', 'md-future', 'md-deleted', 'md-missing'] as $slug) {
        $response = $get('/post/' . $slug . '.md');
        $check('Markdown endpoint hides non-public content: ' . $slug, $response->getStatusCode() === 404
            && !str_contains((string) $response->getBody(), '正文') && !str_contains((string) $response->getBody(), 'Markdown 文章'));
    }

    // 5. 页面 Markdown 端点
    $response = $get('/pages/about.md');
    $mdPage = (string) $response->getBody();
    $check('Page Markdown endpoint returns front matter and body', $response->getStatusCode() === 200
        && str_starts_with($response->getHeaderLine('Content-Type'), 'text/markdown')
        && str_contains($mdPage, 'title: "关于我们"') && str_contains($mdPage, 'url: "' . $siteBase . '/pages/about"')
        && str_contains($mdPage, '# 关于我们') && str_contains($mdPage, '欢迎访问。') && str_contains($mdPage, '- 第一条'));
    $check('Draft pages are hidden from the Markdown endpoint', $get('/pages/page-draft.md')->getStatusCode() === 404);
    Settings::set('page_permalink_structure', '/page/%pagename%');
    $check('Page Markdown endpoint follows the /page/ permalink template', $get('/page/about.md')->getStatusCode() === 200
        && str_contains((string) $get('/page/about.md')->getBody(), 'url: "' . $siteBase . '/page/about"'));
    Settings::set('page_permalink_structure', '/pages/%pagename%');

    // 6. 固定链接结构变化时 .md 路径随之变化
    Settings::set('permalink_structure', '/%postname%/');
    $check('Root permalink posts expose a root .md endpoint', $get('/md-markdown.md')->getStatusCode() === 200);
    Settings::set('permalink_structure', '/%year%/%month%/%postname%');
    $check('Date permalinks expose a dated .md endpoint', $get('/2024/01/md-markdown.md')->getStatusCode() === 200);
    Settings::set('permalink_structure', Permalinks::POST_ID);
    $check('ID permalinks expose an ID .md endpoint', $get('/post/id/10.md')->getStatusCode() === 200
        && str_contains((string) $get('/post/id/10.md')->getBody(), 'url: "' . $siteBase . '/post/id/10"'));
    $check('ID .md endpoint hides non-public posts', $get('/post/id/13.md')->getStatusCode() === 404
        && $get('/post/id/14.md')->getStatusCode() === 404 && $get('/post/id/99999.md')->getStatusCode() === 404);
    Settings::set('permalink_structure', '/post/%postname%');

    // 7. llms.txt 站点索引
    $response = $get('/llms.txt');
    $llms = (string) $response->getBody();
    $check('llms.txt lists site info, Markdown post links and pages', $response->getStatusCode() === 200
        && str_starts_with($response->getHeaderLine('Content-Type'), 'text/plain')
        && str_starts_with($llms, "# AI 内容站\n\n> 把内容交给 AI 阅读\n")
        && str_contains($llms, '- [Markdown 文章](' . $siteBase . '/post/md-markdown.md): 摘要文字')
        && str_contains($llms, '- [块文章](' . $siteBase . '/post/md-blocks.md)')
        && str_contains($llms, '- [关于我们](' . $siteBase . '/pages/about.md)')
        && str_contains($llms, 'Sitemap') && str_contains($llms, 'RSS'));
    $check('llms.txt omits drafts, password, scheduled and deleted content', !str_contains($llms, '草稿文章')
        && !str_contains($llms, '密码文章') && !str_contains($llms, '定时文章') && !str_contains($llms, '回收站文章')
        && !str_contains($llms, '草稿页面'));

    // 8. robots.txt 指向 llms.txt
    $robots = (string) $get('/robots.txt')->getBody();
    $check('robots.txt points to llms.txt', str_contains($robots, $siteBase . '/llms.txt')
        && str_contains($robots, $siteBase . '/sitemap.xml'));

    // 9. 主题 head 的 alternate 链接与 FAQ JSON-LD
    $html = (string) $get('/post/md-markdown')->getBody();
    $check('Post page advertises its Markdown alternate link', str_contains($html,
        '<link rel="alternate" type="text/markdown" href="' . $siteBase . '/post/md-markdown.md">'));
    $htmlBlocks = (string) $get('/post/md-blocks')->getBody();
    $check('Block post page emits FAQ JSON-LD', str_contains($htmlBlocks, '"@type":"FAQPage"')
        && str_contains($htmlBlocks, '"name":"如何导出？"') && str_contains($htmlBlocks, '"text":"在文章地址后加 .md。"'));
    $check('Non-FAQ posts do not emit FAQ JSON-LD', !str_contains($html, 'FAQPage'));
    $htmlPage = (string) $get('/pages/about')->getBody();
    $check('Page advertises its Markdown alternate link', str_contains($htmlPage,
        '<link rel="alternate" type="text/markdown" href="' . $siteBase . '/pages/about.md">'));
    $locked = (string) $get('/post/md-password')->getBody();
    $check('Password-protected posts do not leak the Markdown alternate link', !str_contains($locked, 'rel="alternate"')
        || !str_contains($locked, '/post/md-password.md'));
    $home = (string) $get('/')->getBody();
    $check('List pages do not emit an alternate link', !str_contains($home, 'rel="alternate"'));

    // 10. 开放 API ?format=markdown|blocks
    $api = static function (string $path) use ($app, $factory) {
        $GLOBALS['pafish_tpl_ctx'] = [];
        return $app->handle($factory->createServerRequest('GET', $path)->withHeader('X-API-Key', 'fixture-ai'));
    };
    $json = static fn ($response): array => (array) json_decode((string) $response->getBody(), true);
    $raw = $json($api('/api/v1/posts/md-blocks'));
    $check('Open API keeps the stored content without a format parameter', $raw['contentFormat'] === 'blocks' && is_string($raw['content']));
    $markdownApi = $json($api('/api/v1/posts/md-blocks?format=markdown'));
    $check('Open API format=markdown returns converted Markdown', ($markdownApi['contentFormat'] ?? '') === 'markdown'
        && str_contains((string) ($markdownApi['content'] ?? ''), '## 块标题'));
    $blocksApi = $json($api('/api/v1/posts/md-markdown?format=blocks'));
    $check('Open API format=blocks returns a block document array', ($blocksApi['contentFormat'] ?? '') === 'blocks'
        && is_array($blocksApi['content'] ?? null) && ($blocksApi['content']['version'] ?? 0) === 1
        && count($blocksApi['content']['blocks'] ?? []) >= 2);
    $badFormat = $api('/api/v1/posts/md-markdown?format=html');
    $check('Open API rejects unknown format values', $badFormat->getStatusCode() === 400
        && str_contains((string) $badFormat->getBody(), 'format'));
    $check('Open API format conversion still requires a valid API key',
        $app->handle($factory->createServerRequest('GET', '/api/v1/posts/md-markdown?format=markdown'))->getStatusCode() === 401);

    echo $passed . " passed\n";
} finally {
    Theme::reset();
    Settings::reset();
    $pdo->cleanup();
    ob_end_flush();
}
