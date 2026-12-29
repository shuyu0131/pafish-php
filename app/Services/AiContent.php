<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Services\Blocks\{Document, Exporter, HtmlImporter, MarkdownImporter};

/**
 * AI 可读内容层：把正文统一转成 Markdown / 块文档，生成 .md 端点地址与 FAQ 结构化数据。
 * 供 /post/{slug}.md、/page/{slug}.md、/llms.txt 与开放 API 的 ?format= 共用。
 */
final class AiContent
{
    private const FORMATS = ['markdown', 'html', 'blocks'];
    private static bool $registered = false;

    /** 注册 frontend_meta 过滤器；helpers.php 加载时调用一次。 */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        \Pafish\Core\Hooks::addFilter('frontend_meta', static function (array $meta, array $context = []): array {
            return self::meta($meta, $context);
        }, 10, 'core');
    }

    public static function normalizeFormat(string $format): string
    {
        return in_array($format, self::FORMATS, true) ? $format : 'markdown';
    }

    /** 任意正文格式 → Markdown 文本。 */
    public static function toMarkdown(string $content, string $format): string
    {
        $format = self::normalizeFormat($format);
        if ($format === 'markdown') {
            $text = rtrim(str_replace(["\r\n", "\r"], "\n", $content));
            return $text === '' ? '' : $text . "\n";
        }
        try {
            $doc = $format === 'blocks' ? Document::parse($content) : HtmlImporter::fromHtml($content);
            return Exporter::toMarkdown($doc);
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * 任意正文格式 → 块文档数组。
     *
     * @return array{version:int,blocks:array<int,array<string,mixed>>}
     */
    public static function toDocument(string $content, string $format): array
    {
        $format = self::normalizeFormat($format);
        try {
            if ($format === 'blocks') {
                return Document::parse($content);
            }
            if ($format === 'html') {
                return HtmlImporter::fromHtml($content);
            }
            return MarkdownImporter::fromMarkdown($content);
        } catch (\Throwable) {
            return Document::empty();
        }
    }

    /** 文章的 Markdown 版本路径（沿用当前固定链接结构，末尾加 .md）。 */
    public static function postPath(array $post): string
    {
        return Permalinks::path('post', $post) . '.md';
    }

    /** 页面的 Markdown 版本路径（沿用当前固定链接结构，末尾加 .md）。 */
    public static function pagePath(array $page): string
    {
        return Permalinks::path('page', $page) . '.md';
    }

    /** 文章 Markdown 文档：YAML 头信息 + 一级标题 + 正文。 */
    public static function postMarkdown(array $post): string
    {
        $title = (string) ($post['title'] ?? '');
        $tags = [];
        foreach ((array) ($post['tags'] ?? []) as $tag) {
            $name = is_array($tag) ? (string) ($tag['name'] ?? '') : (string) $tag;
            if (trim($name) !== '') {
                $tags[] = trim($name);
            }
        }
        $description = trim((string) ($post['meta_description'] ?? '')) ?: trim((string) ($post['excerpt'] ?? ''));
        $head = self::frontMatter([
            'title' => $title,
            'description' => $description,
            'url' => \absolute_url(Permalinks::path('post', $post)),
            'published' => self::iso($post['published_at'] ?? $post['created_at'] ?? null),
            'updated' => self::iso($post['updated_at'] ?? null),
            'author' => trim((string) ($post['author_name'] ?? '')),
            'category' => trim((string) ($post['category_name'] ?? '')),
            'tags' => $tags,
        ]);
        $body = self::toMarkdown((string) ($post['content'] ?? ''), (string) ($post['content_format'] ?? 'markdown'));
        return $head . ($title !== '' ? '# ' . $title . "\n\n" : '') . $body;
    }

    /** 页面 Markdown 文档：YAML 头信息 + 一级标题 + 正文。 */
    public static function pageMarkdown(array $page): string
    {
        $title = (string) ($page['title'] ?? '');
        $head = self::frontMatter([
            'title' => $title,
            'description' => trim((string) ($page['meta_description'] ?? '')),
            'url' => \absolute_url(Permalinks::path('page', $page)),
            'published' => self::iso($page['published_at'] ?? null),
            'updated' => self::iso($page['updated_at'] ?? null),
        ]);
        $body = self::toMarkdown((string) ($page['content'] ?? ''), (string) ($page['content_format'] ?? 'markdown'));
        return $head . ($title !== '' ? '# ' . $title . "\n\n" : '') . $body;
    }

    /**
     * 块文档中的 FAQ 条目（仅 blocks 格式有结构化 FAQ）。
     *
     * @return list<array{question:string,answer:string}>
     */
    public static function faqItems(string $content, string $format): array
    {
        if (self::normalizeFormat($format) !== 'blocks') {
            return [];
        }
        try {
            $doc = Document::parse($content);
        } catch (\Throwable) {
            return [];
        }
        return self::collectFaq((array) ($doc['blocks'] ?? []));
    }

    /** FAQPage JSON-LD；没有 FAQ 条目时返回 null。 */
    public static function faqJsonLd(array $items): ?array
    {
        if ($items === []) {
            return null;
        }
        return [
            '@context' => 'https://schema.org',
            '@type' => 'FAQPage',
            'mainEntity' => array_map(static fn (array $item): array => [
                '@type' => 'Question',
                'name' => $item['question'],
                'acceptedAnswer' => ['@type' => 'Answer', 'text' => $item['answer']],
            ], $items),
        ];
    }

    /**
     * frontend_meta 过滤器：为文章/页面补上 Markdown 版本链接（alternate）与 FAQ JSON-LD。
     *
     * @param array<string,mixed> $meta
     * @param array<string,mixed> $context
     * @return array<string,mixed>
     */
    public static function meta(array $meta, array $context = []): array
    {
        $template = is_array($context['template'] ?? null) ? $context['template'] : [];
        $post = is_array($template['post'] ?? null) ? $template['post'] : null;
        if ($post !== null && !empty($post['id'])) {
            $locked = !empty($template['locked']) || !empty($post['is_password_protected']);
            if ($locked) {
                return $meta;
            }
            $meta['alternate'] = \absolute_url(self::postPath($post));
            $faq = self::faqJsonLd(self::faqItems(
                (string) ($post['content'] ?? ''),
                (string) ($post['content_format'] ?? 'markdown')
            ));
            if ($faq !== null) {
                $jsonLd = is_array($meta['jsonLd'] ?? null) ? $meta['jsonLd'] : [];
                $jsonLd[] = $faq;
                $meta['jsonLd'] = $jsonLd;
            }
            return $meta;
        }
        $page = is_array($template['page'] ?? null) ? $template['page'] : null;
        if ($page !== null && !empty($page['id'])) {
            $meta['alternate'] = \absolute_url(self::pagePath($page));
        }
        return $meta;
    }

    /** @param array<int,array<string,mixed>> $blocks @return list<array{question:string,answer:string}> */
    private static function collectFaq(array $blocks): array
    {
        $items = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['type'] ?? '') === 'faq') {
                foreach ((array) ($block['props']['items'] ?? []) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $question = trim((string) ($item['question'] ?? ''));
                    $answer = trim((string) ($item['answer'] ?? ''));
                    if ($question !== '' && $answer !== '') {
                        $items[] = ['question' => $question, 'answer' => $answer];
                    }
                }
            }
            if (!empty($block['children']) && is_array($block['children'])) {
                $items = array_merge($items, self::collectFaq($block['children']));
            }
        }
        return $items;
    }

    /** @param array<string,mixed> $fields */
    private static function frontMatter(array $fields): string
    {
        $out = "---\n";
        foreach ($fields as $key => $value) {
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            $out .= $key . ': ' . self::yamlValue($value) . "\n";
        }
        return $out . "---\n\n";
    }

    /** JSON 字符串同时是合法的 YAML 双引号标量，避免标题里的冒号、引号破坏头信息。 */
    private static function yamlValue(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $item) {
                $parts[] = self::yamlValue((string) $item);
            }
            return '[' . implode(', ', $parts) . ']';
        }
        return (string) json_encode((string) $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function iso(mixed $value): string
    {
        if (!is_string($value) || trim($value) === '') {
            return '';
        }
        $ts = strtotime($value);
        return $ts === false ? '' : date('c', $ts);
    }
}
