<?php

declare(strict_types=1);

namespace Pafish\Services\Blocks;

/** 块文档 → Markdown，用于导出、可移植与 AI 可读端点。 */
final class Exporter
{
    /** @param array<string,mixed> $doc */
    public static function toMarkdown(array $doc): string
    {
        $parts = [];
        foreach ((array) ($doc['blocks'] ?? []) as $block) {
            if (!is_array($block)) {
                continue;
            }
            $markdown = trim(self::block($block));
            if ($markdown !== '') {
                $parts[] = $markdown;
            }
        }
        return $parts === [] ? '' : implode("\n\n", $parts) . "\n";
    }

    /** @param array<string,mixed> $block */
    private static function block(array $block): string
    {
        $type = (string) ($block['type'] ?? '');
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        switch ($type) {
            case 'paragraph':
                return self::inline($block['content'] ?? []);
            case 'heading':
                $level = max(2, min(4, (int) ($props['level'] ?? 2)));
                return str_repeat('#', $level) . ' ' . self::inline($block['content'] ?? []);
            case 'bulletList':
                return self::listLines($block, false);
            case 'orderedList':
                return self::listLines($block, true, (int) ($props['start'] ?? 1));
            case 'group':
            case 'listItem':
                return self::children($block);
            case 'blockquote':
                $inner = trim(self::children($block));
                return $inner === '' ? '' : self::prefixLines($inner, '> ');
            case 'codeBlock':
                $language = (string) ($props['language'] ?? '');
                return '```' . $language . "\n" . (string) ($props['code'] ?? '') . "\n```";
            case 'image':
                $image = '![' . (string) ($props['alt'] ?? '') . '](' . (string) ($props['url'] ?? '') . ')';
                $link = (string) ($props['link'] ?? '');
                if ($link !== '') {
                    $image = '[' . $image . '](' . $link . ')';
                }
                $caption = (string) ($props['caption'] ?? '');
                return $caption !== '' ? $image . "\n\n*" . $caption . '*' : $image;
            case 'gallery':
                $lines = [];
                foreach ((array) ($props['images'] ?? []) as $item) {
                    if (is_array($item) && !empty($item['url'])) {
                        $lines[] = '![' . (string) ($item['alt'] ?? '') . '](' . (string) $item['url'] . ')';
                    }
                }
                return implode("\n\n", $lines);
            case 'embed':
                $src = (string) ($props['src'] ?? '');
                $caption = (string) ($props['caption'] ?? '');
                return $caption !== '' ? '[' . $caption . '](' . $src . ')' : $src;
            case 'table':
                return self::table($props);
            case 'callout':
                $tone = strtoupper((string) ($props['tone'] ?? 'info'));
                $title = (string) ($props['title'] ?? '');
                $inner = trim(self::children($block));
                $head = '[!' . $tone . ']' . ($title !== '' ? ' ' . $title : '');
                return self::prefixLines($head . ($inner !== '' ? "\n" . $inner : ''), '> ');
            case 'card':
                $title = (string) ($props['title'] ?? '');
                $url = (string) ($props['url'] ?? '');
                $description = (string) ($props['description'] ?? '');
                return '[' . ($title !== '' ? $title : $url) . '](' . $url . ')' . ($description !== '' ? "\n\n" . $description : '');
            case 'file':
                $name = (string) ($props['name'] ?? '');
                $url = (string) ($props['url'] ?? '');
                return '[' . ($name !== '' ? $name : $url) . '](' . $url . ')';
            case 'faq':
                $items = [];
                foreach ((array) ($props['items'] ?? []) as $item) {
                    if (is_array($item)) {
                        $items[] = '**' . (string) ($item['question'] ?? '') . "**\n\n" . (string) ($item['answer'] ?? '');
                    }
                }
                return implode("\n\n", $items);
            case 'divider':
                return '---';
            case 'html':
                return (string) ($props['html'] ?? '');
            default:
                return '';
        }
    }

    /** @param array<string,mixed> $block */
    private static function children(array $block): string
    {
        $parts = [];
        foreach ((array) ($block['children'] ?? []) as $child) {
            if (is_array($child)) {
                $part = trim(self::block($child));
                if ($part !== '') {
                    $parts[] = $part;
                }
            }
        }
        return implode("\n\n", $parts);
    }

    /** @param array<string,mixed> $block */
    private static function listLines(array $block, bool $ordered, int $start = 1): string
    {
        $lines = [];
        $index = $ordered ? max(1, $start) : 1;
        foreach ((array) ($block['children'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $marker = $ordered ? ($index++ . '. ') : '- ';
            $inner = trim(self::children($item));
            $indent = str_repeat(' ', strlen($marker));
            $innerLines = $inner === '' ? [''] : explode("\n", $inner);
            $first = true;
            foreach ($innerLines as $line) {
                $lines[] = ($first ? $marker : $indent) . $line;
                $first = false;
            }
        }
        return implode("\n", $lines);
    }

    /** @param array<string,mixed> $props */
    private static function table(array $props): string
    {
        $rows = (array) ($props['rows'] ?? []);
        if ($rows === []) {
            return '';
        }
        $lines = [];
        $header = (bool) ($props['header'] ?? true);
        $first = array_shift($rows);
        $firstCells = array_map(static fn ($cell): string => str_replace('|', '\\|', (string) $cell), (array) $first);
        $lines[] = '| ' . implode(' | ', $firstCells) . ' |';
        if ($header) {
            $lines[] = '| ' . implode(' | ', array_fill(0, max(1, count($firstCells)), '---')) . ' |';
        }
        foreach ($rows as $row) {
            $cells = array_map(static fn ($cell): string => str_replace('|', '\\|', (string) $cell), (array) $row);
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
        }
        $caption = (string) ($props['caption'] ?? '');
        return implode("\n", $lines) . ($caption !== '' ? "\n\n*" . $caption . '*' : '');
    }

    private static function prefixLines(string $text, string $prefix): string
    {
        return $prefix . str_replace("\n", "\n" . $prefix, $text);
    }

    /** @param array<int,mixed> $nodes */
    private static function inline(array $nodes): string
    {
        $out = '';
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $type = $node['type'] ?? '';
            if ($type === 'hardBreak') {
                $out .= "  \n";
                continue;
            }
            if ($type !== 'text') {
                continue;
            }
            $text = (string) ($node['text'] ?? '');
            $link = null;
            $linkTitle = '';
            foreach ((array) ($node['marks'] ?? []) as $mark) {
                if (!is_array($mark)) {
                    continue;
                }
                switch ($mark['type'] ?? '') {
                    case 'bold':
                        $text = '**' . $text . '**';
                        break;
                    case 'italic':
                        $text = '*' . $text . '*';
                        break;
                    case 'underline':
                        $text = '<u>' . $text . '</u>';
                        break;
                    case 'strike':
                        $text = '~~' . $text . '~~';
                        break;
                    case 'code':
                        $text = '`' . $text . '`';
                        break;
                    case 'mark':
                        $text = '<mark>' . $text . '</mark>';
                        break;
                    case 'link':
                        $attrs = is_array($mark['attrs'] ?? null) ? $mark['attrs'] : [];
                        $link = (string) ($attrs['href'] ?? '');
                        $linkTitle = (string) ($attrs['title'] ?? '');
                        break;
                }
            }
            if ($link !== null && $link !== '') {
                $text = '[' . $text . '](' . $link . ($linkTitle !== '' ? ' "' . $linkTitle . '"' : '') . ')';
            }
            $out .= $text;
        }
        return $out;
    }
}
