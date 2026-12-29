<?php

declare(strict_types=1);

namespace Pafish\Services\Blocks;

/** 从块文档提取纯文本，供摘要、搜索、AI 使用。 */
final class PlainText
{
    /** @param array<string,mixed> $doc */
    public static function fromDocument(array $doc): string
    {
        $parts = [];
        foreach ((array) ($doc['blocks'] ?? []) as $block) {
            if (is_array($block)) {
                self::collect($block, $parts);
            }
        }
        $text = implode(' ', $parts);
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        return trim($text);
    }

    /**
     * @param array<string,mixed> $block
     * @param list<string> $parts
     */
    private static function collect(array $block, array &$parts): void
    {
        $type = (string) ($block['type'] ?? '');
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        switch ($type) {
            case 'paragraph':
            case 'heading':
                $parts[] = self::inline($block['content'] ?? []);
                break;
            case 'codeBlock':
                $parts[] = (string) ($props['code'] ?? '');
                break;
            case 'image':
                if (!empty($props['alt'])) {
                    $parts[] = (string) $props['alt'];
                }
                if (!empty($props['caption'])) {
                    $parts[] = (string) $props['caption'];
                }
                break;
            case 'gallery':
                foreach ((array) ($props['images'] ?? []) as $image) {
                    if (!is_array($image)) {
                        continue;
                    }
                    if (!empty($image['alt'])) {
                        $parts[] = (string) $image['alt'];
                    }
                    if (!empty($image['caption'])) {
                        $parts[] = (string) $image['caption'];
                    }
                }
                break;
            case 'table':
                foreach ((array) ($props['rows'] ?? []) as $row) {
                    foreach ((array) $row as $cell) {
                        $parts[] = (string) $cell;
                    }
                }
                if (!empty($props['caption'])) {
                    $parts[] = (string) $props['caption'];
                }
                break;
            case 'callout':
                if (!empty($props['title'])) {
                    $parts[] = (string) $props['title'];
                }
                break;
            case 'card':
                if (!empty($props['title'])) {
                    $parts[] = (string) $props['title'];
                }
                if (!empty($props['description'])) {
                    $parts[] = (string) $props['description'];
                }
                break;
            case 'file':
                if (!empty($props['name'])) {
                    $parts[] = (string) $props['name'];
                }
                break;
            case 'faq':
                foreach ((array) ($props['items'] ?? []) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $parts[] = (string) ($item['question'] ?? '');
                    $parts[] = (string) ($item['answer'] ?? '');
                }
                break;
            case 'embed':
                if (!empty($props['caption'])) {
                    $parts[] = (string) $props['caption'];
                }
                break;
            case 'html':
                $parts[] = trim((string) strip_tags((string) ($props['html'] ?? '')));
                break;
        }
        foreach ((array) ($block['children'] ?? []) as $child) {
            if (is_array($child)) {
                self::collect($child, $parts);
            }
        }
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
                $out .= ' ';
                continue;
            }
            if ($type === 'text') {
                $out .= (string) ($node['text'] ?? '');
            }
        }
        return $out;
    }
}
