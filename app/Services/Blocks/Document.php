<?php

declare(strict_types=1);

namespace Pafish\Services\Blocks;

/** 块文档的解析、规范化与遍历。存储格式见 docs/block-editor-design.md。 */
final class Document
{
    public const FORMAT = 'blocks';
    public const VERSION = 1;
    public const MAX_BYTES = 2097152;
    public const MAX_BLOCKS = 5000;
    public const MAX_TEXT = 200000;
    public const MAX_DEPTH = 8;

    /** @return array{version:int,blocks:array<int,array<string,mixed>>} */
    public static function empty(): array
    {
        return ['version' => self::VERSION, 'blocks' => []];
    }

    /**
     * 解析并校验 JSON 字符串；非法时抛出 RuntimeException。
     *
     * @return array{version:int,blocks:array<int,array<string,mixed>>}
     */
    public static function parse(string $json): array
    {
        $json = trim($json);
        if ($json === '') {
            return self::empty();
        }
        if (strlen($json) > self::MAX_BYTES) {
            throw new \RuntimeException('块文档超过大小限制');
        }
        try {
            $decoded = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('块文档不是合法的 JSON');
        }
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new \RuntimeException('块文档结构无效');
        }
        return Validator::validate($decoded);
    }

    /** @param array<string,mixed> $doc */
    public static function toJson(array $doc): string
    {
        return (string) json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 深度优先遍历所有块（含子块）。
     *
     * @param array<int,array<string,mixed>> $blocks
     * @return \Generator<int,array<string,mixed>>
     */
    public static function walk(array $blocks): \Generator
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            yield $block;
            if (!empty($block['children']) && is_array($block['children'])) {
                yield from self::walk($block['children']);
            }
        }
    }
}
