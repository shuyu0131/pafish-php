<?php

declare(strict_types=1);

namespace Pafish\Services\Abilities;

use Pafish\Services\Abilities;
use Pafish\Services\ContentBlocks;

/** 核心内置能力：文章块文档的读、整体替换、插入、更新与删除。 */
final class CoreAbilities
{
    public static function register(): void
    {
        $idProperty = ['type' => 'integer', 'description' => '文章 id'];
        $blockSchema = ['type' => 'object', 'description' => '块对象（type/props/content/children 等）'];

        Abilities::register('content.get_blocks', [
            'title' => '读取文章块文档',
            'group' => '内容',
            'capability' => 'posts.manage',
            'write' => false,
            'description' => '读取文章的块文档（非块格式自动转换预览，不落库）。',
            'inputSchema' => [
                'type' => 'object',
                'required' => ['id'],
                'properties' => ['id' => $idProperty],
            ],
            'handler' => static fn (array $args): array => ContentBlocks::get(self::needInt($args, 'id')),
            'source' => 'core',
        ]);

        Abilities::register('content.set_blocks', [
            'title' => '替换文章块文档',
            'group' => '内容',
            'capability' => 'posts.manage',
            'write' => true,
            'entity' => 'post',
            'description' => '用块文档整体替换文章正文（转为 blocks 格式）。',
            'inputSchema' => [
                'type' => 'object',
                'required' => ['id', 'blocks'],
                'properties' => [
                    'id' => $idProperty,
                    'blocks' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => '块对象数组，或 {version,blocks} 文档'],
                ],
            ],
            'handler' => static fn (array $args): array => ContentBlocks::set(self::needInt($args, 'id'), $args['blocks'] ?? null),
            'source' => 'core',
        ]);

        Abilities::register('content.insert_block', [
            'title' => '插入块',
            'group' => '内容',
            'capability' => 'posts.manage',
            'write' => true,
            'entity' => 'post',
            'description' => '在文章块文档中插入一个块（after 为块 id，留空追加到末尾）。',
            'inputSchema' => [
                'type' => 'object',
                'required' => ['id', 'block'],
                'properties' => [
                    'id' => $idProperty,
                    'block' => $blockSchema,
                    'after' => ['type' => 'string', 'description' => '在此块 id 之后插入；留空追加到末尾'],
                ],
            ],
            'handler' => static fn (array $args): array => ContentBlocks::insert(
                self::needInt($args, 'id'),
                $args['block'] ?? null,
                $args['after'] ?? ''
            ),
            'source' => 'core',
        ]);

        Abilities::register('content.update_block', [
            'title' => '更新块',
            'group' => '内容',
            'capability' => 'posts.manage',
            'write' => true,
            'entity' => 'post',
            'description' => '按块 id 替换文章中的一个块，保留原块 id。',
            'inputSchema' => [
                'type' => 'object',
                'required' => ['id', 'block_id', 'block'],
                'properties' => [
                    'id' => $idProperty,
                    'block_id' => ['type' => 'string'],
                    'block' => $blockSchema,
                ],
            ],
            'handler' => static fn (array $args): array => ContentBlocks::update(
                self::needInt($args, 'id'),
                is_scalar($args['block_id'] ?? null) ? (string) $args['block_id'] : '',
                $args['block'] ?? null
            ),
            'source' => 'core',
        ]);

        Abilities::register('content.delete_block', [
            'title' => '删除块',
            'group' => '内容',
            'capability' => 'posts.manage',
            'write' => true,
            'entity' => 'post',
            'description' => '按块 id 删除文章中的一个块。',
            'inputSchema' => [
                'type' => 'object',
                'required' => ['id', 'block_id'],
                'properties' => [
                    'id' => $idProperty,
                    'block_id' => ['type' => 'string'],
                ],
            ],
            'handler' => static fn (array $args): array => ContentBlocks::delete(
                self::needInt($args, 'id'),
                is_scalar($args['block_id'] ?? null) ? (string) $args['block_id'] : ''
            ),
            'source' => 'core',
        ]);
    }

    private static function needInt(array $args, string $key): int
    {
        $value = $args[$key] ?? null;
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }
        throw new \InvalidArgumentException($key . ' 必须是正整数');
    }
}
