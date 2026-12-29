<?php

declare(strict_types=1);

namespace Pafish\Services\Blocks;

use Pafish\Core\Hooks;
use Pafish\Services\Content;

/** 块文档 → 语义化 HTML。输出经 Content::sanitize() 净化，嵌入 iframe 在净化后还原。 */
final class Renderer
{
    /** @var array<string,string> 净化前占位 token → 净化后还原的 iframe HTML */
    private static array $embeds = [];

    /** @param array<string,mixed> $doc */
    public static function render(array $doc): string
    {
        $blocks = $doc['blocks'] ?? [];
        if (!is_array($blocks) || $blocks === []) {
            return '';
        }
        self::$embeds = [];
        try {
            $raw = '';
            foreach (\Pafish\Services\ContentPatterns::resolve($blocks) as $block) {
                if (is_array($block)) {
                    $raw .= self::block($block);
                }
            }
            $filtered = Hooks::applyFilters('blocks_html', $raw, ['document' => $doc]);
            $html = Content::sanitize(is_string($filtered) ? $filtered : $raw);
            foreach (self::$embeds as $token => $iframe) {
                $html = str_replace($token, $iframe, $html);
            }
            return $html;
        } finally {
            self::$embeds = [];
        }
    }

    private static function style(array $attrs): string
    {
        $css = [];
        if (isset($attrs['align'])) $css[] = 'text-align:' . $attrs['align'];
        if (isset($attrs['size'])) $css[] = 'font-size:' . $attrs['size'] . 'px';
        if (isset($attrs['color'])) $css[] = 'color:' . $attrs['color'];
        if (isset($attrs['background'])) $css[] = 'background-color:' . $attrs['background'];
        return $css ? ' style="' . implode(';', $css) . '"' : '';
    }

    /** @param array<string,mixed> $block */
    private static function block(array $block): string
    {
        $type = (string) ($block['type'] ?? '');
        $props = is_array($block['props'] ?? null) ? $block['props'] : [];
        switch ($type) {
            case 'paragraph':
                return '<p' . self::style(Validator::styles($props)) . '>' . self::inline($block['content'] ?? []) . '</p>';
            case 'group':
                $attrs = Validator::styles($props, true);
                $class = 'pf-group' . (isset($attrs['layout']) ? ' pf-columns' : '')
                    . (isset($attrs['gap']) ? ' pf-gap-' . $attrs['gap'] : '')
                    . (isset($attrs['background']) ? ' pf-padded' : '');
                return '<div class="' . $class . '"' . self::style($attrs) . '>' . self::children($block) . '</div>';
            case 'heading':
                $level = (int) ($props['level'] ?? 2);
                if ($level < 2 || $level > 4) {
                    $level = 2;
                }
                return '<h' . $level . self::style(Validator::styles($props)) . '>' . self::inline($block['content'] ?? []) . '</h' . $level . '>';
            case 'bulletList':
                return '<ul>' . self::children($block) . '</ul>';
            case 'orderedList':
                $start = isset($props['start']) && is_int($props['start']) ? ' start="' . $props['start'] . '"' : '';
                return '<ol' . $start . '>' . self::children($block) . '</ol>';
            case 'listItem':
                return '<li>' . self::children($block) . '</li>';
            case 'blockquote':
                return '<blockquote>' . self::children($block) . '</blockquote>';
            case 'codeBlock':
                $language = (string) ($props['language'] ?? '');
                $class = $language !== '' ? ' class="language-' . self::esc($language) . '"' : '';
                return '<pre><code' . $class . '>' . self::esc((string) ($props['code'] ?? '')) . '</code></pre>';
            case 'image':
                return self::image($props);
            case 'gallery':
                return self::gallery($props);
            case 'embed':
                return self::embed($props);
            case 'table':
                return self::table($props);
            case 'callout':
                $tone = (string) ($props['tone'] ?? 'info');
                $title = (string) ($props['title'] ?? '');
                $head = $title !== '' ? '<div class="pf-callout__title"><strong>' . self::esc($title) . '</strong></div>' : '';
                return '<div class="pf-block pf-callout pf-callout--' . self::esc($tone) . '">' . $head . self::children($block) . '</div>';
            case 'card':
                return self::card($props);
            case 'file':
                $name = (string) ($props['name'] ?? '');
                $url = (string) ($props['url'] ?? '');
                if ($name === '') {
                    $name = $url;
                }
                return '<div class="pf-block pf-file"><a class="pf-file__link" href="' . self::esc($url) . '" target="_blank" rel="noopener noreferrer">' . self::esc($name) . '</a></div>';
            case 'faq':
                $html = '';
                foreach ((array) ($props['items'] ?? []) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $html .= '<details class="pf-block pf-faq"><summary>' . self::esc((string) ($item['question'] ?? '')) . '</summary><p>'
                        . nl2br(self::esc((string) ($item['answer'] ?? '')), false) . '</p></details>';
                }
                return $html;
            case 'divider':
                return '<hr>';
            case 'html':
                return (string) ($props['html'] ?? '');
            default:
                // 未知块类型在渲染时忽略，存储时保留。
                return '';
        }
    }

    /** @param array<string,mixed> $block */
    private static function children(array $block): string
    {
        $html = '';
        foreach ((array) ($block['children'] ?? []) as $child) {
            if (is_array($child)) {
                $html .= self::block($child);
            }
        }
        return $html;
    }

    /** @param array<string,mixed> $props */
    private static function image(array $props): string
    {
        $url = (string) ($props['url'] ?? '');
        if ($url === '') {
            return '';
        }
        $img = '<img src="' . self::esc($url) . '" alt="' . self::esc((string) ($props['alt'] ?? '')) . '"';
        if (!empty($props['title'])) {
            $img .= ' title="' . self::esc((string) $props['title']) . '"';
        }
        foreach (['width', 'height'] as $dimension) {
            if (isset($props[$dimension]) && is_int($props[$dimension])) {
                $img .= ' ' . $dimension . '="' . $props[$dimension] . '"';
            }
        }
        $img .= '>';
        $link = (string) ($props['link'] ?? '');
        if ($link !== '') {
            $img = '<a href="' . self::esc($link) . '" target="_blank" rel="noopener noreferrer">' . $img . '</a>';
        }
        $caption = (string) ($props['caption'] ?? '');
        $figcaption = $caption !== '' ? '<figcaption>' . self::esc($caption) . '</figcaption>' : '';
        $frame = Validator::framing($props);
        $class = isset($frame['ratio']) ? ' pf-ratio-' . str_replace(':', '-', $frame['ratio']) : '';
        if (isset($frame['position'])) $class .= ' pf-pos-' . $frame['position'];
        return '<figure class="pf-block pf-block--image' . $class . '">' . $img . $figcaption . '</figure>';
    }

    /** @param array<string,mixed> $props */
    private static function gallery(array $props): string
    {
        $images = (array) ($props['images'] ?? []);
        if ($images === []) {
            return '';
        }
        $columns = (int) ($props['columns'] ?? 3);
        if ($columns < 2 || $columns > 4) {
            $columns = 3;
        }
        $carousel = ($props['layout'] ?? null) === 'carousel' && count($images) > 1;
        $class = $carousel ? ' pf-gallery--carousel' : '';
        $ratio = $props['ratio'] ?? null;
        if (Validator::validRatio($ratio)) $class .= ' pf-ratio-' . str_replace(':', '-', $ratio);
        $html = '<figure class="pf-block pf-block--gallery pf-gallery--cols-' . $columns . $class . '">';
        foreach ($images as $image) {
            if (!is_array($image) || empty($image['url'])) {
                continue;
            }
            $alt = (string) ($image['alt'] ?? '');
            $caption = (string) ($image['caption'] ?? '');
            $frame = Validator::framing($image, true);
            $position = isset($frame['position']) ? ' pf-pos-' . $frame['position'] : '';
            $html .= '<div class="pf-gallery__item' . $position . '"><img src="' . self::esc((string) $image['url']) . '" alt="' . self::esc($alt) . '">';
            if ($caption !== '') {
                $html .= '<div class="pf-gallery__caption">' . self::esc($caption) . '</div>';
            }
            $html .= '</div>';
        }
        return $html . '</figure>';
    }

    /** @param array<string,mixed> $props */
    private static function embed(array $props): string
    {
        $src = (string) ($props['src'] ?? '');
        if ($src === '') {
            return '';
        }
        $provider = (string) ($props['provider'] ?? 'url');
        $caption = (string) ($props['caption'] ?? '');
        $allowedHosts = [
            'bilibili' => ['player.bilibili.com'],
            'youtube' => ['www.youtube.com', 'www.youtube-nocookie.com'],
            'vimeo' => ['player.vimeo.com'],
        ];
        $host = strtolower((string) parse_url($src, PHP_URL_HOST));
        $hosts = $allowedHosts[$provider] ?? [];
        $captionHtml = $caption !== '' ? '<figcaption>' . self::esc($caption) . '</figcaption>' : '';
        if ($hosts !== [] && in_array($host, $hosts, true)) {
            $token = 'PFEMBED' . bin2hex(random_bytes(8)) . count(self::$embeds) . 'X';
            $title = $caption !== '' ? $caption : '嵌入内容';
            self::$embeds[$token] = '<iframe src="' . self::esc($src) . '" width="560" height="315" loading="lazy" allowfullscreen referrerpolicy="no-referrer" title="' . self::esc($title) . '"></iframe>';
            return '<figure class="pf-block pf-block--embed">' . $token . $captionHtml . '</figure>';
        }
        // 普通 URL 或域名与 provider 不匹配时，降级为链接卡片。
        $label = $caption !== '' ? $caption : $src;
        return '<div class="pf-block pf-card pf-block--embed"><a href="' . self::esc($src) . '" target="_blank" rel="noopener noreferrer">' . self::esc($label) . '</a></div>';
    }

    /** @param array<string,mixed> $props */
    private static function table(array $props): string
    {
        $rows = (array) ($props['rows'] ?? []);
        if ($rows === []) {
            return '';
        }
        $header = (bool) ($props['header'] ?? true);
        $html = '<div class="md-table-wrap"><table>';
        $bodyRows = $rows;
        if ($header) {
            $first = array_shift($bodyRows);
            $html .= '<thead><tr>';
            foreach ((array) $first as $cell) {
                $html .= '<th>' . self::esc((string) $cell) . '</th>';
            }
            $html .= '</tr></thead>';
        }
        if ($bodyRows !== []) {
            $html .= '<tbody>';
            foreach ($bodyRows as $row) {
                $html .= '<tr>';
                foreach ((array) $row as $cell) {
                    $html .= '<td>' . self::esc((string) $cell) . '</td>';
                }
                $html .= '</tr>';
            }
            $html .= '</tbody>';
        }
        $html .= '</table></div>';
        $caption = (string) ($props['caption'] ?? '');
        if ($caption !== '') {
            $html .= '<div class="pf-table-caption">' . self::esc($caption) . '</div>';
        }
        return $html;
    }

    /** @param array<string,mixed> $props */
    private static function card(array $props): string
    {
        $url = (string) ($props['url'] ?? '');
        if ($url === '') {
            return '';
        }
        $title = (string) ($props['title'] ?? '');
        $description = (string) ($props['description'] ?? '');
        $image = (string) ($props['image'] ?? '');
        $html = '<div class="pf-block pf-card">';
        if ($image !== '') {
            $html .= '<img src="' . self::esc($image) . '" alt="' . self::esc($title) . '">';
        }
        $html .= '<a href="' . self::esc($url) . '" target="_blank" rel="noopener noreferrer">' . self::esc($title !== '' ? $title : $url) . '</a>';
        if ($description !== '') {
            $html .= '<div class="pf-card__desc">' . self::esc($description) . '</div>';
        }
        return $html . '</div>';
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
                $out .= '<br>';
                continue;
            }
            if ($type !== 'text') {
                continue;
            }
            $text = self::esc((string) ($node['text'] ?? ''));
            $href = null;
            $title = '';
            foreach ((array) ($node['marks'] ?? []) as $mark) {
                if (!is_array($mark)) {
                    continue;
                }
                switch ($mark['type'] ?? '') {
                    case 'bold':
                        $text = '<strong>' . $text . '</strong>';
                        break;
                    case 'italic':
                        $text = '<em>' . $text . '</em>';
                        break;
                    case 'underline':
                        $text = '<u>' . $text . '</u>';
                        break;
                    case 'strike':
                        $text = '<s>' . $text . '</s>';
                        break;
                    case 'code':
                        $text = '<code>' . $text . '</code>';
                        break;
                    case 'mark':
                        $text = '<mark>' . $text . '</mark>';
                        break;
                    case 'link':
                        $attrs = is_array($mark['attrs'] ?? null) ? $mark['attrs'] : [];
                        $candidate = Content::safeLinkUrl($attrs['href'] ?? '', true);
                        if (is_string($candidate) && $candidate !== '') {
                            $href = $candidate;
                            $title = (string) ($attrs['title'] ?? '');
                        }
                        break;
                }
            }
            if ($href !== null) {
                $text = '<a href="' . self::esc($href) . '"'
                    . ($title !== '' ? ' title="' . self::esc($title) . '"' : '')
                    . ' target="_blank" rel="noopener noreferrer">' . $text . '</a>';
            }
            $out .= $text;
        }
        return $out;
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
