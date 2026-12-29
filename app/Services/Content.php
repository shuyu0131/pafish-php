<?php

declare(strict_types=1);

namespace Pafish\Services;

/** 持久化的正文格式属于核心；停用编辑器插件不影响阅读。 */
final class Content
{
    private static ?\HTMLPurifier $purifier = null;

    /** 标识与主题文件解耦；导入时可保留暂未安装的主题布局。 */
    public static function templateName(mixed $value): string
    {
        if (!is_string($value)) throw new \RuntimeException('模板名称必须是文本');
        $value = trim($value);
        if ($value === '') return 'default';
        if (preg_match('/^[a-z0-9-]{1,40}$/D', $value) !== 1) {
            throw new \RuntimeException('模板名称只能包含小写字母、数字和连字符，且不超过 40 个字符');
        }
        return $value;
    }

    /** Empty values opt into generated metadata; omitted keys preserve an existing value. */
    public static function seoFields(array $data, array $existing = []): array
    {
        $result = [];
        foreach (['seo_title' => 255, 'meta_description' => 500] as $key => $limit) {
            $value = $data[$key] ?? $existing[$key] ?? '';
            if (!is_string($value)) throw new \RuntimeException('SEO 标题和描述必须是文本');
            $value = trim($value);
            if (mb_strlen($value) > $limit) throw new \RuntimeException('SEO 标题或描述超出长度限制');
            $result[$key] = $value;
        }
        return $result;
    }

    /** Image addresses are stored verbatim; no remote fetching is performed here. */
    public static function imageUrl(mixed $value): ?string
    {
        if (!is_string($value)) throw new \RuntimeException('图片地址必须是文本');
        $value = trim($value);
        if ($value === '') return null;
        if (mb_strlen($value) > 500 || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            throw new \RuntimeException('图片地址无效');
        }
        if (\Pafish\Core\Url::isLocalPath($value)) return $value;
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http','https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('图片地址仅支持站内路径或 HTTP/HTTPS 地址');
        }
        return $value;
    }

    /** 过滤无效的封面地址。 */
    public static function safeImageUrl(mixed $value): ?string
    {
        try {
            return self::imageUrl($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Validate clickable external links; local paths are allowed for internal links. */
    public static function linkUrl(mixed $value, bool $allowLocal = true): ?string
    {
        if (!is_string($value)) throw new \RuntimeException('链接地址必须是文本');
        $value = trim($value);
        if ($value === '') return null;
        if (mb_strlen($value) > 500 || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            throw new \RuntimeException('链接地址无效');
        }
        if ($allowLocal && \Pafish\Core\Url::isLocalPath($value)) return $value;
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('链接地址仅支持站内路径或 HTTP/HTTPS 地址');
        }
        return $value;
    }

    public static function safeLinkUrl(mixed $value, bool $allowLocal = true): ?string
    {
        try {
            return self::linkUrl($value, $allowLocal);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function safeExternalUrl(mixed $value): ?string
    {
        return self::safeLinkUrl($value, false);
    }

    /** Audio/video sources accept only HTTP(S) URLs or valid site-relative paths. */
    public static function mediaUrl(mixed $value): ?string
    {
        if (!is_string($value)) throw new \RuntimeException('媒体地址必须是文本');
        $value = trim($value);
        if ($value === '') return null;
        if (mb_strlen($value) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $value)) {
            throw new \RuntimeException('媒体地址无效');
        }
        if (\Pafish\Core\Url::isLocalPath($value)) return $value;
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new \RuntimeException('媒体地址仅支持站内路径或 HTTP/HTTPS 地址');
        }
        return $value;
    }

    public static function format(mixed $format): string
    {
        if (!is_string($format) || !in_array($format, ['markdown', 'html', 'blocks'], true)) {
            throw new \RuntimeException('正文格式无效');
        }
        return $format;
    }

    /** 保存前规范化正文：HTML 走净化，块文档走校验与序列化，Markdown 原样。 */
    public static function normalize(string $content, string $format): string
    {
        if ($format === 'blocks') {
            return \Pafish\Services\Blocks\Document::toJson(\Pafish\Services\Blocks\Document::parse($content));
        }
        if ($format === 'html') {
            return self::sanitize($content);
        }
        return $content;
    }

    public static function sanitize(string $html): string
    {
        if (self::$purifier === null) {
            $config = \HTMLPurifier_Config::createDefault();
            $config->set('Core.Encoding', 'UTF-8');
            $config->set('Cache.DefinitionImpl', null);
            $config->set('HTML.Allowed', 'p[style],br,h1[style],h2[style],h3[style],h4[style],h5,h6,strong,b,em,i,u,s,del,sub,sup,span[style],mark,kbd,abbr[title],blockquote,div[class|id|style],section[class|id|style],figure[class|id|style],figcaption[class|id|style],details[class|id|style],summary,ul,ol[start],li,dl,dt,dd,pre,code[class],a[href|title|target|rel|class],img[src|alt|title|width|height],audio[src|controls|loop|muted|preload],video[src|poster|controls|loop|muted|playsinline|preload],source[src|type],input[type|checked|disabled],table,thead,tbody,tfoot,tr,th[colspan|rowspan|scope|style],td[colspan|rowspan|style],hr');
            $config->set('CSS.AllowedProperties', ['color', 'background-color', 'text-align', 'text-decoration', 'font-size', 'font-weight', 'font-family', 'text-indent', 'padding-left']);
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            $config->set('HTML.TargetBlank', true);
            $config->set('HTML.DefinitionID', 'pafish-media-elements');
            $config->set('HTML.DefinitionRev', 3);
            if ($definition = $config->maybeGetRawHTMLDefinition()) {
                // HTMLPurifier only accepts elements known to its definition set.
                // Rich editors commonly emit these semantic containers, so add
                // them explicitly before the HTML.Allowed list is evaluated.
                $definition->addElement('mark', 'Inline', 'Inline', 'Common');
                $definition->addElement('section', 'Block', 'Flow', 'Common');
                $definition->addElement('figure', 'Block', 'Flow', 'Common');
                $definition->addElement('figcaption', 'Block', 'Inline', 'Common');
                $definition->addElement('details', 'Block', 'Flow', 'Common');
                $definition->addElement('summary', 'Block', 'Inline', 'Common');

                // Task-list controls are display-only. Keep only the checkbox
                // state and disabled flag; form submission attributes are not
                // accepted, so HTML content cannot smuggle a live control.
                $definition->addElement('input', 'Inline', 'Empty', 'Common', [
                    'type' => 'Enum#checkbox',
                    'checked' => 'Bool#checked',
                    'disabled' => 'Bool#disabled',
                ]);
                $definition->addElement('audio', 'Block', 'Flow', 'Common', [
                    'src' => 'URI', 'controls' => 'Bool', 'loop' => 'Bool',
                    'muted' => 'Bool', 'preload' => 'Enum#none,metadata,auto',
                ]);
                $definition->addElement('video', 'Block', 'Flow', 'Common', [
                    'src' => 'URI', 'poster' => 'URI', 'controls' => 'Bool', 'loop' => 'Bool',
                    'muted' => 'Bool', 'playsinline' => 'Bool', 'preload' => 'Enum#none,metadata,auto',
                ]);
                $definition->addElement('source', 'Inline', 'Empty', 'Common', [
                    'src' => 'URI', 'type' => 'Text',
                ]);
            }
            self::$purifier = new \HTMLPurifier($config);
        }
        return self::$purifier->purify($html);
    }

    public static function render(string $content, string $format = 'markdown'): string
    {
        if ($format === 'blocks') {
            try {
                $document = \Pafish\Services\Blocks\Document::parse($content);
            } catch (\Throwable $e) {
                \Pafish\Core\Logger::error('块文档解析失败：' . $e->getMessage());
                return '';
            }
            return \Pafish\Services\Blocks\Renderer::render($document);
        }
        if ($format !== 'html') {
            return Markdown::render($content);
        }
        $html = self::sanitize($content);
        $html = preg_replace('/<table\b/i', '<div class="md-table-wrap"><table', $html);
        return (string) str_replace('</table>', '</table></div>', (string) $html);
    }

    public static function plain(string $content, string $format = 'markdown'): string
    {
        if ($format === 'blocks') {
            try {
                return \Pafish\Services\Blocks\PlainText::fromDocument(\Pafish\Services\Blocks\Document::parse($content));
            } catch (\Throwable) {
                return '';
            }
        }
        $html = self::render($content, $format);
        $html = (string) preg_replace('#</(?:p|h[1-6]|li|tr|blockquote|pre)>|<br\s*/?>#i', ' ', $html);
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }
}
