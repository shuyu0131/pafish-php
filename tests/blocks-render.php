<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$root = sys_get_temp_dir() . '/pafish-blocks-qa-' . bin2hex(random_bytes(4));
mkdir($root, 0775, true);
define('PAFISH_ROOT', $root);
require dirname(__DIR__) . '/vendor/autoload.php';

use Pafish\Services\Blocks\{Document, Exporter, HtmlImporter, MarkdownImporter, PlainText, Renderer, Validator};
use Pafish\Services\Content;

$passed = 0;
$check = static function (string $label, bool $ok) use (&$passed): void {
    if (!$ok) throw new RuntimeException('FAIL ' . $label);
    $passed++;
    echo 'PASS ' . $label . PHP_EOL;
};
$doc = static fn (array $blocks): array => ['version' => 1, 'blocks' => $blocks];
$text = static fn (string $value, array $marks = []): array => ['type' => 'text', 'text' => $value, 'marks' => $marks];
$paragraph = static fn (array $content): array => ['type' => 'paragraph', 'content' => $content];

try {
    // 1. 基础渲染与行内 marks
    $html = Renderer::render($doc([$paragraph([
        $text('你好 '),
        $text('世界', [['type' => 'bold']]),
        $text('链接', [['type' => 'link', 'attrs' => ['href' => 'https://example.com/a', 'title' => '示例']]]),
    ])]));
    $check('Paragraph renders inline text with marks', str_contains($html, '<p>你好 <strong>世界</strong>') && str_contains($html, '<a href="https://example.com/a" title="示例"'));
    $check('Links open in a new window with opener isolation', str_contains($html, 'target="_blank"') && str_contains($html, 'noopener'));

    // 2. 标题、列表、引用、代码块、分割线
    $html = Renderer::render($doc([
        ['type' => 'heading', 'props' => ['level' => 3], 'content' => [$text('小标题')]],
        ['type' => 'bulletList', 'children' => [
            ['type' => 'listItem', 'children' => [['type' => 'paragraph', 'content' => [$text('一')]]]],
            ['type' => 'listItem', 'children' => [['type' => 'paragraph', 'content' => [$text('二')]]]],
        ]],
        ['type' => 'orderedList', 'props' => ['start' => 3], 'children' => [
            ['type' => 'listItem', 'children' => [['type' => 'paragraph', 'content' => [$text('三')]]]],
        ]],
        ['type' => 'blockquote', 'children' => [['type' => 'paragraph', 'content' => [$text('引用')]]]],
        ['type' => 'codeBlock', 'props' => ['language' => 'php', 'code' => 'echo "<script>";']],
        ['type' => 'divider'],
    ]));
    $check('Heading renders requested level', str_contains($html, '<h3>小标题</h3>'));
    $check('Bullet and ordered lists render nested paragraphs', str_contains($html, '<ul><li><p>一</p></li><li><p>二</p></li></ul>') && str_contains($html, '<ol start="3">'));
    $check('Blockquote renders nested blocks', str_contains($html, '<blockquote><p>引用</p></blockquote>'));
    $check('Code block escapes HTML and keeps language class', str_contains($html, '<code class="language-php">echo "&lt;script&gt;";</code>') && !str_contains($html, '<script>'));
    $check('Divider renders hr', str_contains($html, '<hr'));

    // 3. 图片、图集、卡片、文件、FAQ、提示块、表格
    $html = Renderer::render($doc([
        ['type' => 'image', 'props' => ['url' => '/uploads/a.webp', 'alt' => '图', 'caption' => '图注', 'width' => 800]],
        ['type' => 'gallery', 'props' => ['columns' => 2, 'images' => [
            ['url' => '/uploads/1.webp', 'alt' => '一', 'caption' => '甲'],
            ['url' => '/uploads/2.webp', 'alt' => '二', 'caption' => ''],
        ]]],
        ['type' => 'card', 'props' => ['url' => 'https://example.com', 'title' => '卡片', 'description' => '描述']],
        ['type' => 'file', 'props' => ['url' => '/uploads/doc.pdf', 'name' => '说明.pdf', 'size' => 12, 'mime' => 'application/pdf']],
        ['type' => 'faq', 'props' => ['items' => [['question' => '问题', 'answer' => '答案']]]],
        ['type' => 'callout', 'props' => ['tone' => 'tip', 'title' => '提示'], 'children' => [['type' => 'paragraph', 'content' => [$text('内容')]]]],
        ['type' => 'table', 'props' => ['header' => true, 'rows' => [['列一', '列二'], ['值一', '值二']], 'caption' => '表注']],
    ]));
    $check('Image renders figure with caption and dimensions', str_contains($html, '<figure class="pf-block pf-block--image"><img src="/uploads/a.webp" alt="图" width="800" /><figcaption>图注</figcaption></figure>'));
    $check('Gallery renders columns and images', str_contains($html, 'pf-gallery--cols-2') && str_contains($html, 'src="/uploads/1.webp"') && str_contains($html, 'src="/uploads/2.webp"') && str_contains($html, 'pf-gallery__caption'));
    $check('Card renders title link and description', str_contains($html, 'pf-card') && str_contains($html, '<a href="https://example.com"') && str_contains($html, 'pf-card__desc'));
    $check('File renders download link', str_contains($html, 'pf-file__link') && str_contains($html, '说明.pdf'));
    $check('FAQ renders details/summary', str_contains($html, '<details class="pf-block pf-faq"><summary>问题</summary><p>答案</p></details>'));
    $check('Callout renders tone and children', str_contains($html, 'pf-callout--tip') && str_contains($html, 'pf-callout__title') && str_contains($html, '<p>内容</p>'));
    $check('Table renders wrapped table with header and body', str_contains($html, '<div class="md-table-wrap"><table><thead><tr><th>列一</th><th>列二</th></tr></thead><tbody><tr><td>值一</td><td>值二</td></tr></tbody></table></div>') && str_contains($html, 'pf-table-caption'));

    $framed = Validator::validate($doc([
        ['type' => 'image', 'props' => ['url' => '/photo.jpg', 'ratio' => '4:5', 'position' => 0, 'link' => '/photo']],
        ['type' => 'gallery', 'props' => ['layout' => 'carousel', 'ratio' => '3:2', 'images' => [
            ['url' => '/one.jpg', 'position' => 100], ['url' => '/two.jpg', 'position' => 50],
        ]]],
    ]));
    $html = Renderer::render($framed);
    $check('Framing keeps source URL and link through sanitization', str_contains($html, 'pf-ratio-4-5 pf-pos-0')
        && str_contains($html, 'href="/photo"') && str_contains($html, 'src="/photo.jpg"'));
    $check('Carousel shares ratio but preserves individual positions', str_contains($html, 'pf-gallery--carousel pf-ratio-3-2')
        && str_contains($html, 'pf-gallery__item pf-pos-100') && !str_contains($html, 'pf-pos-50'));
    $legacy = Validator::validate($doc([
        ['type' => 'gallery', 'props' => ['layout' => 'carousel', 'images' => [['url' => '/old.jpg']]]],
        ['type' => 'gallery', 'props' => ['layout' => 'invalid', 'ratio' => 'other', 'images' => [['url' => '/old.jpg', 'position' => 17]]]],
        ['type' => 'image', 'props' => ['url' => '/old.jpg', 'ratio' => ['1:1'], 'position' => 105]],
    ]));
    $html = Renderer::render($legacy);
    $check('Single images and invalid framing fall back to legacy display', !str_contains($html, 'pf-gallery--carousel')
        && !str_contains($html, 'pf-pos-') && !str_contains($html, 'pf-ratio-') && substr_count($html, '/old.jpg') === 3);

    // 4. 安全边界
    $html = Renderer::render($doc([$paragraph([$text('<script>alert(1)</script>')])]));
    $check('Paragraph text is escaped', !str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'));
    $threw = false;
    try { Validator::validate($doc([['type' => 'image', 'props' => ['url' => 'javascript:alert(1)']]])); } catch (RuntimeException) { $threw = true; }
    $check('Validator rejects javascript image URLs', $threw);
    $threw = false;
    try { Validator::validate($doc([$paragraph([$text('x', [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]])])])); } catch (RuntimeException) { $threw = true; }
    $check('Validator rejects javascript link marks', $threw);
    $html = Renderer::render($doc([['type' => 'html', 'props' => ['html' => '<p onclick="alert(1)">保留<script>alert(1)</script></p>']]]));
    $check('HTML block is sanitized on render', str_contains($html, '<p>保留</p>') && !str_contains($html, '<script') && !str_contains($html, 'onclick'));

    // 5. 嵌入：白名单 iframe，其它降级为链接卡片
    $html = Renderer::render($doc([['type' => 'embed', 'props' => ['provider' => 'bilibili', 'src' => 'https://player.bilibili.com/player.html?bvid=BV1xx411c7mD', 'caption' => '视频']]]));
    $check('Whitelisted embed renders iframe after sanitization', str_contains($html, '<iframe src="https://player.bilibili.com/player.html?bvid=BV1xx411c7mD"') && str_contains($html, 'allowfullscreen') && str_contains($html, '<figcaption>视频</figcaption>'));
    $html = Renderer::render($doc([['type' => 'embed', 'props' => ['provider' => 'youtube', 'src' => 'https://evil.example/embed/x']]]));
    $check('Non-whitelisted embed host degrades to link card', !str_contains($html, '<iframe') && str_contains($html, 'pf-card'));

    // 6. 校验与规范化
    $doc = Document::parse(json_encode(['version' => 1, 'blocks' => [
        ['type' => 'paragraph', 'content' => [$text('无 ID')]],
        ['type' => 'paragraph', 'id' => 'b_duplicate1', 'content' => [$text('一')]],
        ['type' => 'paragraph', 'id' => 'b_duplicate1', 'content' => [$text('二')]],
    ]]));
    $ids = array_column($doc['blocks'], 'id');
    $check('Missing IDs are generated', preg_match('/^b_[a-z0-9_]{6,31}$/', $ids[0]) === 1);
    $check('Duplicate IDs are reassigned', count(array_unique($ids)) === 3);
    $threw = false;
    try { Document::parse('{bad json'); } catch (RuntimeException) { $threw = true; }
    $check('Invalid JSON is rejected', $threw);
    $threw = false;
    try { Document::parse('[]'); } catch (RuntimeException) { $threw = true; }
    $check('List-shaped document is rejected', $threw);
    $deep = ['type' => 'paragraph', 'content' => [$text('深')]];
    for ($i = 0; $i < 10; $i++) $deep = ['type' => 'blockquote', 'children' => [$deep]];
    $threw = false;
    try { Document::parse(json_encode(['blocks' => [$deep]])); } catch (RuntimeException) { $threw = true; }
    $check('Excessive nesting depth is rejected', $threw);
    $doc = Document::parse(json_encode(['blocks' => [['type' => 'futureBlock', 'props' => ['x' => 1], 'content' => [['weird' => true]]]]]));
    $check('Unknown block types are preserved', $doc['blocks'][0]['type'] === 'futureBlock' && $doc['blocks'][0]['props']['x'] === 1);
    $check('Unknown block types render nothing', Renderer::render($doc) === '');

    // 7. 纯文本与 Content 接入
    $doc = ['version' => 1, 'blocks' => [
        ['type' => 'heading', 'props' => ['level' => 2], 'content' => [$text('标题')]],
        $paragraph([$text('正文'), $text('内容')]),
        ['type' => 'codeBlock', 'props' => ['language' => '', 'code' => 'echo 1;']],
        ['type' => 'faq', 'props' => ['items' => [['question' => '问', 'answer' => '答']]]],
        ['type' => 'table', 'props' => ['rows' => [['甲', '乙']]]],
    ]];
    $plain = PlainText::fromDocument($doc);
    $check('Plain text includes headings, paragraphs, code, FAQ and tables', str_contains($plain, '标题 正文内容') && str_contains($plain, 'echo 1;') && str_contains($plain, '问 答') && str_contains($plain, '甲 乙'));
    $json = Document::toJson($doc);
    $check('Content::format accepts blocks', Content::format('blocks') === 'blocks');
    $check('Content::render renders block JSON', str_contains(Content::render($json, 'blocks'), '<h2>标题</h2>'));
    $check('Content::plain extracts block text', str_contains(Content::plain($json, 'blocks'), '正文内容'));
    $normalized = Content::normalize($json, 'blocks');
    $decodedNormalized = json_decode($normalized, true);
    $check('Content::normalize canonicalizes block JSON and assigns IDs', Content::normalize($normalized, 'blocks') === $normalized && preg_match('/^b_/', (string) ($decodedNormalized['blocks'][0]['id'] ?? '')) === 1);
    $threw = false;
    try { Content::normalize('{"blocks":"bad"}', 'blocks'); } catch (RuntimeException) { $threw = true; }
    $check('Content::normalize rejects invalid block documents', $threw);
    $check('Invalid block JSON renders as empty without throwing', Content::render('{bad', 'blocks') === '');
    $check('Invalid block JSON yields empty plain text', Content::plain('{bad', 'blocks') === '');

    // 8. 导出 Markdown
    $markdown = Exporter::toMarkdown($doc);
    $check('Exporter writes headings, lists, code and FAQ as Markdown', str_contains($markdown, '## 标题') && str_contains($markdown, '```' ) && str_contains($markdown, '**问**'));

    // 9. Markdown 导入
    $imported = MarkdownImporter::fromMarkdown("## 标题\n\n段落 **加粗** 与 [链接](https://example.com)\n\n- 一\n- 二\n\n```php\necho 1;\n```\n\n> 引用\n\n![图](/uploads/a.webp)\n\n| A | B |\n| --- | --- |\n| 1 | 2 |\n");
    $types = array_column($imported['blocks'], 'type');
    $check('Markdown import maps headings, paragraphs, lists, code, quotes, images and tables',
        in_array('heading', $types, true) && in_array('paragraph', $types, true) && in_array('bulletList', $types, true)
        && in_array('codeBlock', $types, true) && in_array('blockquote', $types, true) && in_array('image', $types, true) && in_array('table', $types, true));
    $importedHtml = Renderer::render($imported);
    $check('Imported Markdown renders back to equivalent HTML', str_contains($importedHtml, '<h2>标题</h2>') && str_contains($importedHtml, '<strong>加粗</strong>') && str_contains($importedHtml, 'language-php') && str_contains($importedHtml, '<table>'));

    // 10. HTML 导入：details → faq，figure → image
    $htmlImported = HtmlImporter::fromHtml('<p>甲</p><details><summary>问一</summary><p>答一</p></details><figure><img src="/uploads/x.webp" alt="x"><figcaption>图注</figcaption></figure>');
    $types = array_column($htmlImported['blocks'], 'type');
    $check('HTML import maps details to FAQ and figure to image with caption',
        $types === ['paragraph', 'faq', 'image']
        && $htmlImported['blocks'][1]['props']['items'][0]['question'] === '问一'
        && $htmlImported['blocks'][2]['props']['caption'] === '图注');
    echo $passed . " passed\n";
} finally {
    foreach (glob($root . '/*') ?: [] as $file) @unlink($file);
    @rmdir($root);
}
