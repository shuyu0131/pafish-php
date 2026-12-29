<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\Hooks;
use Pafish\Core\Url;

/** 编辑器扩展替换编辑界面；核心负责持久化与渲染正文格式。 */
final class Editor
{
    /**
     * 返回当前全站生效的编辑器。
     * 编辑器插件在激活时互斥，编辑页不再让用户逐篇切换；没有可用插件时回退核心编辑器。
     */
    public static function configured(string $type): array
    {
        $providers = self::providers($type);
        if ($providers !== []) return $providers[0];
        return ['id' => 'default', 'label' => \Pafish\Core\I18n::translate('admin.default_markdown_editor'), 'format' => 'markdown', 'scripts' => [], 'styles' => []];
    }

    public static function providers(string $type): array
    {
        $providers = Hooks::applyFilters('admin_editors', [], ['type' => $type]);
        $result = [];
        foreach (is_array($providers) ? $providers : [] as $id => $provider) {
            if (!is_string($id) || preg_match('/^[a-z0-9_-]{1,50}$/', $id) !== 1
                || $id === 'default' || !is_array($provider)) {
                continue;
            }
            $plugin = (string) ($provider['plugin'] ?? '');
            $label = trim((string) ($provider['label'] ?? ''));
            if ($label === '' || !in_array($plugin, Plugin::activeNames(), true)) {
                continue;
            }
            $manifest = Plugin::manifest($plugin);
            if (!is_array($manifest) || ($manifest['category'] ?? '') !== 'editor'
                || !in_array($type, (array) ($manifest['editorScopes'] ?? []), true)) {
                continue;
            }
            $assets = ['scripts' => [], 'styles' => []];
            foreach ($assets as $kind => $_) {
                foreach ((array) ($provider[$kind] ?? []) as $path) {
                    if (!is_string($path) || self::assetFile($plugin, $path) === null) {
                        continue 3;
                    }
                    $assets[$kind][] = self::assetUrl($plugin, $path);
                }
            }
            if ($assets['scripts'] !== []) {
                $format = $provider['format'] ?? 'markdown';
                if (!in_array($format, ['markdown', 'html', 'blocks'], true)) {
                    continue;
                }
                $result[] = ['id' => $id, 'label' => $label, 'format' => $format] + $assets;
            }
        }
        return $result;
    }

    public static function assetUrl(string $plugin, string $path): string
    {
        $file = self::assetFile($plugin, $path);
        if ($file === null) {
            throw new \InvalidArgumentException('编辑器资源不存在');
        }
        // Virtual assets must reach PHP even when a hosting panel intercepts *.js/*.css.
        $url = Url::base() . '/index.php?p=editor-assets/' . $plugin . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
        return $url . '&v=' . rawurlencode(\Pafish\Core\Version::current() . '-' . (string) filemtime($file));
    }

    /** Resolve CSS dependencies against the plugin file, not index.php's directory. */
    public static function assetContent(string $plugin, string $path, string $file): string
    {
        $body = (string) file_get_contents($file);
        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'css') return $body;
        $resolve = static function (string $reference) use ($plugin, $path): ?string {
            if ($reference === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:|/|\#)~i', $reference) === 1) return null;
            [$reference, $fragment] = array_pad(explode('#', $reference, 2), 2, null);
            [$reference, $query] = array_pad(explode('?', $reference, 2), 2, null);
            $parts = [];
            foreach (explode('/', dirname($path) . '/' . rawurldecode($reference)) as $part) {
                if ($part === '' || $part === '.') continue;
                if ($part === '..') { if ($parts === []) return null; array_pop($parts); }
                else $parts[] = $part;
            }
            $resolved = implode('/', $parts);
            if (self::assetFile($plugin, $resolved) === null) return null;
            return self::assetUrl($plugin, $resolved)
                . ($query !== null && $query !== '' ? '&' . $query : '')
                . ($fragment !== null ? '#' . $fragment : '');
        };
        $pattern = <<<'REGEX'
~url\(\s*(?:(["'])(.*?)\1|([^\s"'()]+))\s*\)~is
REGEX;
        $body = preg_replace_callback($pattern, static function (array $match) use ($resolve): string {
            $url = $resolve($match[2] !== '' ? $match[2] : ($match[3] ?? ''));
            return $url === null ? $match[0] : 'url(' . json_encode($url, JSON_UNESCAPED_SLASHES) . ')';
        }, $body) ?? $body;
        $imports = <<<'REGEX'
~(@import\s+)(["'])(.*?)\2~is
REGEX;
        return preg_replace_callback($imports, static function (array $match) use ($resolve): string {
            $url = $resolve($match[3]);
            return $url === null ? $match[0] : $match[1] . 'url(' . json_encode($url, JSON_UNESCAPED_SLASHES) . ')';
        }, $body) ?? $body;
    }

    /** 公开启用插件 assets/ 下的静态文件。 */
    public static function assetFile(string $plugin, string $path): ?string
    {
        if (preg_match('/^[a-z0-9_-]{1,50}$/', $plugin) !== 1
            || !in_array($plugin, Plugin::activeNames(), true)
            || !str_starts_with($path, 'assets/')
            || preg_match('#^[a-zA-Z0-9_./-]+$#D', $path) !== 1
            || str_contains($path, '..') || str_contains($path, '//')
            || !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['js', 'css', 'woff', 'woff2', 'ttf', 'eot', 'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico'], true)) {
            return null;
        }
        $root = realpath(Plugin::root() . '/' . $plugin . '/assets');
        $file = realpath(Plugin::root() . '/' . $plugin . '/' . $path);
        if ($root === false || $file === false || !is_file($file)) {
            return null;
        }
        $prefix = $root . DIRECTORY_SEPARATOR;
        $inside = DIRECTORY_SEPARATOR === '\\'
            ? strncasecmp($file, $prefix, strlen($prefix)) === 0
            : str_starts_with($file, $prefix);
        return $inside ? $file : null;
    }
}
