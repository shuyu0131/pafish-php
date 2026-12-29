<?php

declare(strict_types=1);

namespace Pafish\Services\Blocks;

use Pafish\Services\Content;

/** 已净化 HTML → 块文档。无法映射的容器整体落入 html 块，保证不丢内容。 */
final class HtmlImporter
{
    private const BLOCK_TAGS = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'pre',
        'figure', 'table', 'hr', 'details', 'div', 'section', 'aside', 'article',
        'header', 'footer', 'nav', 'img', 'video', 'audio',
    ];

    /** @return array{version:int,blocks:array<int,array<string,mixed>>} */
    public static function fromHtml(string $html): array
    {
        $html = Content::sanitize($html);
        if (trim($html) === '') {
            return Document::empty();
        }
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="UTF-8"><div id="pf-import-root">' . $html . '</div>');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($dom);
        $root = $xpath->query('//div[@id="pf-import-root"]')->item(0);
        if ($root === null) {
            return Document::empty();
        }
        return Validator::validate(['blocks' => self::blocks($root)]);
    }

    /** @return list<array<string,mixed>> */
    private static function blocks(\DOMNode $parent): array
    {
        $blocks = [];
        $buffer = [];
        $flush = static function () use (&$buffer, &$blocks): void {
            if ($buffer === []) {
                return;
            }
            $text = '';
            foreach ($buffer as $node) {
                $text .= ($node['type'] ?? '') === 'hardBreak' ? ' ' : (string) ($node['text'] ?? '');
            }
            if (trim($text) !== '') {
                $blocks[] = ['type' => 'paragraph', 'content' => $buffer];
            }
            $buffer = [];
        };
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && self::isBlock($child)) {
                $flush();
                foreach (self::mapBlock($child) as $block) {
                    $blocks[] = $block;
                }
            } elseif ($child instanceof \DOMText) {
                if (trim($child->nodeValue) === '' && $buffer === []) {
                    continue;
                }
                $buffer[] = ['type' => 'text', 'text' => $child->nodeValue, 'marks' => []];
            } elseif ($child instanceof \DOMElement) {
                foreach (self::inlineNodes($child, []) as $node) {
                    $buffer[] = $node;
                }
            }
        }
        $flush();
        return $blocks;
    }

    private static function isBlock(\DOMElement $element): bool
    {
        return in_array(strtolower($element->tagName), self::BLOCK_TAGS, true);
    }

    /** @return list<array<string,mixed>> */
    private static function mapBlock(\DOMElement $element): array
    {
        $tag = strtolower($element->tagName);
        switch ($tag) {
            case 'p':
                $images = $element->getElementsByTagName('img');
                if ($images->length > 0) {
                    // Markdown 图片常包在 <p> 内：拆成段落文本与独立图片块。
                    $blocks = [];
                    $clone = $element->cloneNode(true);
                    $remove = [];
                    foreach ($clone->getElementsByTagName('img') as $img) {
                        $remove[] = $img;
                    }
                    foreach ($remove as $img) {
                        if ($img->parentNode !== null) {
                            $img->parentNode->removeChild($img);
                        }
                    }
                    $inline = self::inlineNodes($clone, []);
                    if (!self::inlineIsEmpty($inline)) {
                        $blocks[] = ['type' => 'paragraph', 'content' => $inline];
                    }
                    foreach ($images as $img) {
                        $image = self::imageFromElement($img);
                        if ($image === null) {
                            continue;
                        }
                        $parent = $img->parentNode;
                        if ($parent instanceof \DOMElement && strtolower($parent->tagName) === 'a') {
                            $href = $parent->getAttribute('href');
                            if ($href !== '' && Content::safeLinkUrl($href, true) !== null) {
                                $image['props']['link'] = $href;
                            }
                        }
                        $blocks[] = $image;
                    }
                    return $blocks;
                }
                $inline = self::inlineNodes($element, []);
                return self::inlineIsEmpty($inline) ? [] : [['type' => 'paragraph', 'content' => $inline]];
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $level = max(2, min(4, (int) substr($tag, 1)));
                $inline = self::inlineNodes($element, []);
                return self::inlineIsEmpty($inline) ? [] : [['type' => 'heading', 'props' => ['level' => $level], 'content' => $inline]];
            case 'ul':
            case 'ol':
                return [self::listBlock($element, $tag === 'ol')];
            case 'blockquote':
                $children = self::blocks($element);
                if ($children === []) {
                    $inline = self::inlineNodes($element, []);
                    if (self::inlineIsEmpty($inline)) {
                        return [];
                    }
                    $children = [['type' => 'paragraph', 'content' => $inline]];
                }
                return [['type' => 'blockquote', 'children' => $children]];
            case 'pre':
                return [self::codeBlock($element)];
            case 'img':
                $image = self::imageFromElement($element);
                return $image === null ? [] : [$image];
            case 'figure':
                return self::figure($element);
            case 'table':
                $table = self::table($element);
                return $table === null ? [] : [$table];
            case 'hr':
                return [['type' => 'divider']];
            case 'details':
                return self::details($element);
            case 'div':
            case 'section':
            case 'aside':
            case 'article':
            case 'header':
            case 'footer':
            case 'nav':
                $children = self::blocks($element);
                if ($children !== []) {
                    return $children;
                }
                $inline = self::inlineNodes($element, []);
                return self::inlineIsEmpty($inline) ? [] : [['type' => 'paragraph', 'content' => $inline]];
            default:
                // audio / video 等无法映射的块：保留净化后的原 HTML。
                $html = self::outerHtml($element);
                return trim($html) === '' ? [] : [['type' => 'html', 'props' => ['html' => $html]]];
        }
    }

    /** @return array<string,mixed> */
    private static function listBlock(\DOMElement $element, bool $ordered): array
    {
        $items = [];
        foreach ($element->childNodes as $child) {
            if (!($child instanceof \DOMElement) || strtolower($child->tagName) !== 'li') {
                continue;
            }
            $children = self::blocks($child);
            if ($children === []) {
                $inline = self::inlineNodes($child, []);
                if (!self::inlineIsEmpty($inline)) {
                    $children = [['type' => 'paragraph', 'content' => $inline]];
                }
            }
            if ($children !== []) {
                $items[] = ['type' => 'listItem', 'children' => $children];
            }
        }
        $props = [];
        if ($ordered) {
            $start = $element->getAttribute('start');
            if ($start !== '' && ctype_digit($start) && (int) $start >= 1) {
                $props['start'] = (int) $start;
            }
        }
        return ['type' => $ordered ? 'orderedList' : 'bulletList', 'props' => $props, 'children' => $items];
    }

    /** @return array<string,mixed> */
    private static function codeBlock(\DOMElement $element): array
    {
        $language = '';
        foreach ($element->getElementsByTagName('code') as $code) {
            if (preg_match('/language-([a-z0-9+#._-]{1,32})/i', $code->getAttribute('class'), $match) === 1) {
                $language = strtolower($match[1]);
            }
            break;
        }
        return ['type' => 'codeBlock', 'props' => ['language' => $language, 'code' => $element->textContent]];
    }

    /** @return array<string,mixed>|null */
    private static function imageFromElement(\DOMElement $element): ?array
    {
        $src = trim($element->getAttribute('src'));
        if ($src === '' || Content::safeImageUrl($src) === null) {
            return null;
        }
        $props = [
            'url' => $src,
            'alt' => $element->getAttribute('alt'),
            'title' => $element->getAttribute('title'),
        ];
        foreach (['width', 'height'] as $dimension) {
            $value = $element->getAttribute($dimension);
            if ($value !== '' && ctype_digit($value) && (int) $value > 0) {
                $props[$dimension] = (int) $value;
            }
        }
        return ['type' => 'image', 'props' => $props];
    }

    /** @return list<array<string,mixed>> */
    private static function figure(\DOMElement $element): array
    {
        $images = [];
        foreach ($element->getElementsByTagName('img') as $img) {
            $image = self::imageFromElement($img);
            if ($image !== null) {
                $images[] = $image;
            }
        }
        if ($images === []) {
            return self::blocks($element);
        }
        $caption = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && strtolower($child->tagName) === 'figcaption') {
                $caption = trim($child->textContent);
                break;
            }
        }
        if (count($images) === 1) {
            if ($caption !== '') {
                $images[0]['props']['caption'] = $caption;
            }
            return [$images[0]];
        }
        $gallery = [];
        foreach ($images as $image) {
            $gallery[] = [
                'url' => $image['props']['url'],
                'alt' => (string) ($image['props']['alt'] ?? ''),
                'caption' => (string) ($image['props']['caption'] ?? ''),
            ];
        }
        return [['type' => 'gallery', 'props' => ['images' => $gallery, 'columns' => 3]]];
    }

    /** @return array<string,mixed>|null */
    private static function table(\DOMElement $element): ?array
    {
        $rows = [];
        $header = false;
        foreach ($element->getElementsByTagName('tr') as $tr) {
            $cells = [];
            $allTh = true;
            foreach ($tr->childNodes as $cell) {
                if (!($cell instanceof \DOMElement)) {
                    continue;
                }
                $tag = strtolower($cell->tagName);
                if ($tag !== 'td' && $tag !== 'th') {
                    continue;
                }
                if ($tag !== 'th') {
                    $allTh = false;
                }
                $cells[] = trim((string) preg_replace('/\s+/u', ' ', $cell->textContent));
            }
            if ($cells === []) {
                continue;
            }
            if ($rows === [] && $allTh) {
                $header = true;
            }
            $rows[] = $cells;
        }
        if ($rows === []) {
            return null;
        }
        $caption = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && strtolower($child->tagName) === 'caption') {
                $caption = trim($child->textContent);
                break;
            }
        }
        return ['type' => 'table', 'props' => ['header' => $header, 'rows' => $rows, 'caption' => $caption]];
    }

    /** @return list<array<string,mixed>> */
    private static function details(\DOMElement $element): array
    {
        $question = '';
        $answer = '';
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement && strtolower($child->tagName) === 'summary') {
                $question = trim($child->textContent);
                continue;
            }
            $answer .= trim($child->textContent) . "\n";
        }
        $question = $question !== '' ? $question : '详情';
        return [['type' => 'faq', 'props' => ['items' => [['question' => $question, 'answer' => trim($answer)]]]]];
    }

    /**
     * @param list<array<string,mixed>> $marks
     * @return list<array<string,mixed>>
     */
    private static function inlineNodes(\DOMNode $node, array $marks): array
    {
        $out = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMText) {
                if ($child->nodeValue !== '') {
                    $out[] = ['type' => 'text', 'text' => $child->nodeValue, 'marks' => $marks];
                }
                continue;
            }
            if (!($child instanceof \DOMElement)) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if ($tag === 'br') {
                $out[] = ['type' => 'hardBreak'];
                continue;
            }
            if ($tag === 'img') {
                continue; // 图片按块级处理
            }
            $next = $marks;
            switch ($tag) {
                case 'strong':
                case 'b':
                    $next[] = ['type' => 'bold'];
                    break;
                case 'em':
                case 'i':
                    $next[] = ['type' => 'italic'];
                    break;
                case 'u':
                    $next[] = ['type' => 'underline'];
                    break;
                case 's':
                case 'del':
                case 'strike':
                    $next[] = ['type' => 'strike'];
                    break;
                case 'code':
                    $next[] = ['type' => 'code'];
                    break;
                case 'mark':
                    $next[] = ['type' => 'mark'];
                    break;
                case 'a':
                    $href = $child->getAttribute('href');
                    if ($href !== '' && Content::safeLinkUrl($href, true) !== null) {
                        $next[] = ['type' => 'link', 'attrs' => ['href' => $href, 'title' => $child->getAttribute('title')]];
                    }
                    break;
            }
            foreach (self::inlineNodes($child, $next) as $inline) {
                $out[] = $inline;
            }
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $nodes */
    private static function inlineIsEmpty(array $nodes): bool
    {
        foreach ($nodes as $node) {
            if (($node['type'] ?? '') === 'hardBreak') {
                return false;
            }
            if (trim((string) ($node['text'] ?? '')) !== '') {
                return false;
            }
        }
        return true;
    }

    private static function outerHtml(\DOMElement $element): string
    {
        $document = $element->ownerDocument;
        return $document === null ? '' : (string) $document->saveHTML($element);
    }
}
