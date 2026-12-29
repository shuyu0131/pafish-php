<?php

declare(strict_types=1);

namespace Pafish\Services\Blocks;

use Pafish\Services\Content;

/** Markdown → 块文档：复用核心 Markdown 渲染（ParsedownExtra + 净化），再走 HTML 导入映射。 */
final class MarkdownImporter
{
    /** @return array{version:int,blocks:array<int,array<string,mixed>>} */
    public static function fromMarkdown(string $markdown): array
    {
        return HtmlImporter::fromHtml(Content::render($markdown, 'markdown'));
    }
}
