<?php

declare(strict_types=1);

namespace Pafish\Services\Blocks;

use Pafish\Services\Content;

/** 块文档校验与规范化；非法输入抛出 RuntimeException。 */
final class Validator
{
    private const ID_PATTERN = '/^b_[a-z0-9_]{6,31}$/D';
    private const TYPE_PATTERN = '/^[a-z][a-zA-Z0-9_-]{0,31}$/D';
    private const TEXT_TYPES = ['paragraph', 'heading'];
    private const CONTAINER_TYPES = ['bulletList', 'orderedList', 'listItem', 'blockquote', 'callout', 'group'];
    private const MARK_NAMES = ['bold', 'italic', 'underline', 'strike', 'code', 'mark', 'link'];
    private const KNOWN_TYPES = [
        'paragraph', 'heading', 'bulletList', 'orderedList', 'listItem', 'blockquote',
        'codeBlock', 'image', 'gallery', 'embed', 'table', 'callout', 'card', 'file',
        'faq', 'divider', 'html', 'group',
    ];
    private const MAX_CHILDREN = 500;
    private const MAX_INLINE = 5000;
    private const MAX_ROWS = 200;
    private const MAX_CELLS = 20;

    /**
     * @param array<string,mixed> $doc
     * @return array{version:int,blocks:array<int,array<string,mixed>>}
     */
    public static function validate(array $doc): array
    {
        $blocks = $doc['blocks'] ?? null;
        if (!is_array($blocks) || !array_is_list($blocks)) {
            throw new \RuntimeException('块文档缺少 blocks 列表');
        }
        $state = ['ids' => [], 'count' => 0];
        $normalized = [];
        foreach ($blocks as $block) {
            $normalized[] = self::block($block, 1, $state);
        }
        return ['version' => Document::VERSION, 'blocks' => $normalized];
    }

    /**
     * @param array{ids:array<string,bool>,count:int} $state
     * @return array<string,mixed>
     */
    private static function block(mixed $block, int $depth, array &$state): array
    {
        if ($depth > Document::MAX_DEPTH) {
            throw new \RuntimeException('块嵌套超过深度限制');
        }
        if (!is_array($block)) {
            throw new \RuntimeException('块必须是对象');
        }
        $type = $block['type'] ?? null;
        if (!is_string($type) || preg_match(self::TYPE_PATTERN, $type) !== 1) {
            throw new \RuntimeException('块类型无效');
        }
        if (++$state['count'] > Document::MAX_BLOCKS) {
            throw new \RuntimeException('块数量超过限制');
        }

        $id = $block['id'] ?? null;
        if (!is_string($id) || preg_match(self::ID_PATTERN, $id) !== 1 || isset($state['ids'][$id])) {
            $id = self::newId($state);
        }
        $state['ids'][$id] = true;

        $props = $block['props'] ?? [];
        if ($props === null) {
            $props = [];
        }
        if (!is_array($props) || ($props !== [] && array_is_list($props))) {
            throw new \RuntimeException('块属性无效');
        }

        $out = ['id' => $id, 'type' => $type];

        if (!in_array($type, self::KNOWN_TYPES, true)) {
            // 未知块类型保留原始数据，渲染时忽略，便于向前兼容。
            $out['props'] = $props;
            foreach (['content', 'children'] as $key) {
                if (isset($block[$key]) && is_array($block[$key])) {
                    $out[$key] = $block[$key];
                }
            }
            if (isset($block['meta']) && is_array($block['meta']) && count($block['meta']) <= 20) {
                $out['meta'] = $block['meta'];
            }
            return $out;
        }

        $out['props'] = self::props($type, $props);
        if (in_array($type, self::TEXT_TYPES, true)) {
            $out['content'] = self::inline($block['content'] ?? []);
        }
        if (in_array($type, self::CONTAINER_TYPES, true)) {
            $children = $block['children'] ?? [];
            if (!is_array($children) || !array_is_list($children)) {
                throw new \RuntimeException('子块列表无效');
            }
            if (count($children) > self::MAX_CHILDREN) {
                throw new \RuntimeException('子块数量超过限制');
            }
            $out['children'] = [];
            foreach ($children as $child) {
                $out['children'][] = self::block($child, $depth + 1, $state);
            }
        }
        if (isset($block['meta']) && is_array($block['meta']) && count($block['meta']) <= 20) {
            $out['meta'] = $block['meta'];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $props
     * @return array<string,mixed>
     */
    public static function styles(array $props, bool $group = false): array
    {
        $out = [];
        $options = $group ? ['layout' => ['columns'], 'gap' => ['compact', 'wide']]
            : ['align' => ['center', 'right', 'justify'], 'size' => ['14', '18', '22', '28', '36']];
        foreach ($options as $key => $allowed) {
            if (in_array($props[$key] ?? null, $allowed, true)) $out[$key] = $props[$key];
        }
        foreach ($group ? ['background'] : ['color', 'background'] as $key) {
            if (is_string($props[$key] ?? null) && preg_match('/^#[0-9a-f]{6}$/iD', $props[$key])) {
                $out[$key] = strtolower($props[$key]);
            }
        }
        return $out;
    }

    private static function props(string $type, array $props): array
    {
        switch ($type) {
            case 'paragraph':
                return self::styles($props);
            case 'group':
                return self::styles($props, true);
            case 'listItem':
            case 'blockquote':
            case 'bulletList':
            case 'divider':
                return [];
            case 'heading':
                $level = $props['level'] ?? 2;
                return ['level' => is_int($level) && $level >= 2 && $level <= 4 ? $level : 2] + self::styles($props);
            case 'orderedList':
                if (!array_key_exists('start', $props) || $props['start'] === null) {
                    return [];
                }
                return ['start' => self::int($props['start'], 1, 99999, '有序列表起始值无效')];
            case 'codeBlock':
                $language = $props['language'] ?? '';
                if (!is_string($language) || preg_match('/^[a-z0-9+#._-]{0,32}$/D', $language) !== 1) {
                    $language = '';
                }
                $code = $props['code'] ?? '';
                if (!is_string($code)) {
                    throw new \RuntimeException('代码块内容无效');
                }
                self::length($code, Document::MAX_TEXT, '代码内容');
                return ['language' => $language, 'code' => $code];
            case 'image':
                return self::image($props);
            case 'gallery':
                $images = $props['images'] ?? null;
                if (!is_array($images) || !array_is_list($images) || count($images) < 1 || count($images) > 30) {
                    throw new \RuntimeException('图集图片数量无效');
                }
                $list = [];
                foreach ($images as $image) {
                    if (!is_array($image)) {
                        throw new \RuntimeException('图集图片无效');
                    }
                    $list[] = [
                        'url' => self::url($image['url'] ?? null, 'image'),
                        'alt' => self::text($image['alt'] ?? '', 500, '图片说明'),
                        'caption' => self::text($image['caption'] ?? '', 1000, '图片图注'),
                    ] + self::framing($image, true);
                }
                $columns = $props['columns'] ?? 3;
                if (!is_int($columns) || $columns < 2 || $columns > 4) {
                    $columns = 3;
                }
                $gallery = ['images' => $list, 'columns' => $columns];
                if (($props['layout'] ?? null) === 'carousel') $gallery['layout'] = 'carousel';
                if (self::validRatio($props['ratio'] ?? null)) $gallery['ratio'] = $props['ratio'];
                return $gallery;
            case 'embed':
                $provider = $props['provider'] ?? 'url';
                if (!is_string($provider) || !in_array($provider, ['bilibili', 'youtube', 'vimeo', 'url'], true)) {
                    $provider = 'url';
                }
                return [
                    'provider' => $provider,
                    'src' => self::url($props['src'] ?? null, 'link-external'),
                    'caption' => self::text($props['caption'] ?? '', 1000, '嵌入说明'),
                ];
            case 'table':
                $rows = $props['rows'] ?? [];
                if (!is_array($rows) || !array_is_list($rows) || count($rows) > self::MAX_ROWS) {
                    throw new \RuntimeException('表格行数无效');
                }
                $clean = [];
                foreach ($rows as $row) {
                    if (!is_array($row) || !array_is_list($row) || count($row) > self::MAX_CELLS) {
                        throw new \RuntimeException('表格单元格无效');
                    }
                    $cells = [];
                    foreach ($row as $cell) {
                        if (!is_string($cell)) {
                            throw new \RuntimeException('表格单元格必须是文本');
                        }
                        self::length($cell, 5000, '表格单元格');
                        $cells[] = $cell;
                    }
                    $clean[] = $cells;
                }
                return [
                    'header' => (bool) ($props['header'] ?? true),
                    'rows' => $clean,
                    'caption' => self::text($props['caption'] ?? '', 1000, '表格标题'),
                ];
            case 'callout':
                $tone = $props['tone'] ?? 'info';
                if (!is_string($tone) || !in_array($tone, ['info', 'tip', 'warn', 'danger'], true)) {
                    $tone = 'info';
                }
                return ['tone' => $tone, 'title' => self::text($props['title'] ?? '', 200, '提示标题')];
            case 'card':
                return [
                    'url' => self::url($props['url'] ?? null, 'link'),
                    'title' => self::text($props['title'] ?? '', 300, '卡片标题'),
                    'description' => self::text($props['description'] ?? '', 1000, '卡片描述'),
                    'image' => self::optionalUrl($props['image'] ?? '', 'image'),
                ];
            case 'file':
                return [
                    'url' => self::url($props['url'] ?? null, 'media'),
                    'name' => self::text($props['name'] ?? '', 255, '文件名'),
                    'size' => isset($props['size']) ? self::int($props['size'], 0, PHP_INT_MAX, '文件大小无效') : 0,
                    'mime' => self::mime($props['mime'] ?? ''),
                ];
            case 'faq':
                $items = $props['items'] ?? null;
                if (!is_array($items) || !array_is_list($items) || count($items) < 1 || count($items) > 50) {
                    throw new \RuntimeException('FAQ 条目数量无效');
                }
                $clean = [];
                foreach ($items as $item) {
                    if (!is_array($item)) {
                        throw new \RuntimeException('FAQ 条目无效');
                    }
                    $question = trim(self::text($item['question'] ?? '', 500, 'FAQ 问题'));
                    if ($question === '') {
                        throw new \RuntimeException('FAQ 问题不能为空');
                    }
                    $clean[] = [
                        'question' => $question,
                        'answer' => self::text($item['answer'] ?? '', 5000, 'FAQ 答案'),
                    ];
                }
                return ['items' => $clean];
            case 'html':
                $html = $props['html'] ?? '';
                if (!is_string($html)) {
                    throw new \RuntimeException('HTML 块内容无效');
                }
                self::length($html, Document::MAX_TEXT, 'HTML 块');
                return ['html' => Content::sanitize($html)];
        }
        return [];
    }

    /**
     * @param array<string,mixed> $props
     * @return array<string,mixed>
     */
    private static function image(array $props): array
    {
        $out = [
            'url' => self::url($props['url'] ?? null, 'image'),
            'alt' => self::text($props['alt'] ?? '', 500, '图片说明'),
            'title' => self::text($props['title'] ?? '', 200, '图片标题'),
            'caption' => self::text($props['caption'] ?? '', 1000, '图片图注'),
            'link' => self::optionalUrl($props['link'] ?? '', 'link'),
        ];
        if (isset($props['mediaId']) && $props['mediaId'] !== '' && $props['mediaId'] !== null) {
            $out['mediaId'] = self::int($props['mediaId'], 1, PHP_INT_MAX, '媒体 ID 无效');
        }
        foreach (['width', 'height'] as $dimension) {
            if (isset($props[$dimension]) && $props[$dimension] !== '' && $props[$dimension] !== null) {
                $out[$dimension] = self::int($props[$dimension], 1, 10000, '图片尺寸无效');
            }
        }
        return $out + self::framing($props);
    }

    public static function validRatio(mixed $ratio): bool
    {
        return in_array($ratio, ['original', '1:1', '4:3', '3:2', '16:9', '3:4', '4:5'], true);
    }

    /** Only one axis overflows when fitting an image into a fixed aspect ratio. */
    public static function framing(array $props, bool $galleryItem = false): array
    {
        $out = [];
        $ratio = $props['ratio'] ?? null;
        if (!$galleryItem) {
            if (!self::validRatio($ratio) || $ratio === 'original') return [];
            $out['ratio'] = $ratio;
        }
        $position = $props['position'] ?? null;
        if (is_int($position) && $position >= 0 && $position <= 100 && $position % 5 === 0 && $position !== 50) {
            $out['position'] = $position;
        }
        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function inline(mixed $nodes): array
    {
        if ($nodes === null) {
            return [];
        }
        if (!is_array($nodes) || !array_is_list($nodes)) {
            throw new \RuntimeException('行内内容无效');
        }
        if (count($nodes) > self::MAX_INLINE) {
            throw new \RuntimeException('行内节点过多');
        }
        $out = [];
        $total = 0;
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                throw new \RuntimeException('行内节点无效');
            }
            $type = $node['type'] ?? '';
            if ($type === 'hardBreak') {
                $out[] = ['type' => 'hardBreak'];
                continue;
            }
            if ($type !== 'text') {
                throw new \RuntimeException('行内节点类型无效');
            }
            $text = $node['text'] ?? '';
            if (!is_string($text)) {
                throw new \RuntimeException('行内文本无效');
            }
            $total += mb_strlen($text);
            if ($total > Document::MAX_TEXT) {
                throw new \RuntimeException('文本超过长度限制');
            }
            $rawMarks = $node['marks'] ?? [];
            if (!is_array($rawMarks) || !array_is_list($rawMarks)) {
                throw new \RuntimeException('文本样式无效');
            }
            $marks = [];
            $seen = [];
            foreach ($rawMarks as $mark) {
                if (!is_array($mark)) {
                    throw new \RuntimeException('文本样式无效');
                }
                $name = $mark['type'] ?? '';
                if (!is_string($name) || !in_array($name, self::MARK_NAMES, true) || isset($seen[$name])) {
                    continue;
                }
                if ($name === 'link') {
                    $attrs = is_array($mark['attrs'] ?? null) ? $mark['attrs'] : [];
                    $marks[] = [
                        'type' => 'link',
                        'attrs' => [
                            'href' => self::url($attrs['href'] ?? null, 'link'),
                            'title' => self::text($attrs['title'] ?? '', 200, '链接标题'),
                        ],
                    ];
                } else {
                    $marks[] = ['type' => $name];
                }
                $seen[$name] = true;
            }
            $out[] = ['type' => 'text', 'text' => $text, 'marks' => $marks];
        }
        return $out;
    }

    private static function url(mixed $value, string $kind): string
    {
        if (!is_string($value)) {
            throw new \RuntimeException('链接地址必须是文本');
        }
        try {
            $url = match ($kind) {
                'image' => Content::safeImageUrl($value),
                'media' => Content::mediaUrl($value),
                'link-external' => Content::safeLinkUrl($value, false),
                default => Content::safeLinkUrl($value, true),
            };
        } catch (\Throwable) {
            $url = null;
        }
        if (!is_string($url) || $url === '') {
            throw new \RuntimeException('链接地址无效');
        }
        return $url;
    }

    private static function optionalUrl(mixed $value, string $kind): string
    {
        if ($value === '' || $value === null) {
            return '';
        }
        return self::url($value, $kind);
    }

    private static function text(mixed $value, int $max, string $label): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            throw new \RuntimeException($label . '必须是文本');
        }
        self::length($value, $max, $label);
        return $value;
    }

    private static function length(string $value, int $max, string $label): void
    {
        if (mb_strlen($value) > $max) {
            throw new \RuntimeException($label . '超过长度限制');
        }
    }

    private static function int(mixed $value, int $min, int $max, string $message): int
    {
        if (is_string($value) && preg_match('/^\d+$/D', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw new \RuntimeException($message);
        }
        return $value;
    }

    private static function mime(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (!is_string($value) || strlen($value) > 100 || preg_match('/^[a-z0-9.+-]+\/[a-z0-9.+-]+$/iD', $value) !== 1) {
            throw new \RuntimeException('文件类型无效');
        }
        return $value;
    }

    /** @param array{ids:array<string,bool>,count:int} $state */
    private static function newId(array &$state): string
    {
        do {
            $id = 'b_' . bin2hex(random_bytes(6));
        } while (isset($state['ids'][$id]));
        return $id;
    }
}
