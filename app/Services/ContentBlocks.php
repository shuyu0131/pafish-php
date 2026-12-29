<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Admin\PostsController;
use Pafish\Core\Auth;
use Pafish\Core\DB;
use Pafish\Services\Blocks\{Document, HtmlImporter, MarkdownImporter, PlainText};

/**
 * 文章块文档的读写服务。
 *
 * 核心 Abilities（content.get_blocks 等）与 MCP 工具共用这一套实现：
 * 权限校验、格式转换预览、写回走后台同一保存流程（修订、版本号、检索文本）。
 */
final class ContentBlocks
{
    /** @return array<string,mixed> */
    public static function get(int $postId): array
    {
        [$id, $row] = self::target($postId);
        $resolved = self::document($row);
        return [
            'id' => $id,
            'title' => (string) $row['title'],
            'status' => (string) $row['status'],
            'contentFormat' => (string) ($row['content_format'] ?? 'markdown'),
            'contentVersion' => (int) ($row['content_version'] ?? 1),
            'converted' => $resolved['converted'],
            'blocks' => $resolved['document']['blocks'],
            'plainText' => PlainText::fromDocument($resolved['document']),
        ];
    }

    /** 用块文档整体替换文章正文（转为 blocks 格式）。 */
    public static function set(int $postId, mixed $blocks): array
    {
        [, $row] = self::target($postId);
        $document = self::normalizeBlocksArg($blocks);
        return self::save($row, $document);
    }

    /** 在文章块文档中插入一个块；$after 为块 id，留空追加到末尾。 */
    public static function insert(int $postId, mixed $block, mixed $after = ''): array
    {
        [, $row] = self::target($postId);
        if (!is_array($block)) {
            throw new \InvalidArgumentException('block 必须是块对象');
        }
        $after = is_scalar($after) ? trim((string) $after) : '';
        $blocks = self::document($row)['document']['blocks'];
        $normalized = Document::parse(Document::toJson(['version' => 1, 'blocks' => [$block]]))['blocks'][0];
        if ($after === '') {
            $blocks[] = $normalized;
        } elseif (!self::insertAfter($blocks, $after, $normalized)) {
            throw new \RuntimeException('未找到块：' . $after);
        }
        return self::save($row, ['version' => 1, 'blocks' => $blocks]);
    }

    /** 按块 id 替换文章中的一个块，保留原块 id。 */
    public static function update(int $postId, string $blockId, mixed $block): array
    {
        [, $row] = self::target($postId);
        $blockId = trim($blockId);
        if ($blockId === '' || !is_array($block)) {
            throw new \InvalidArgumentException('block_id 与 block 必填');
        }
        $block['id'] = $blockId;
        $normalized = Document::parse(Document::toJson(['version' => 1, 'blocks' => [$block]]))['blocks'][0];
        $blocks = self::document($row)['document']['blocks'];
        if (!self::replace($blocks, $blockId, $normalized)) {
            throw new \RuntimeException('未找到块：' . $blockId);
        }
        return self::save($row, ['version' => 1, 'blocks' => $blocks]);
    }

    /** 按块 id 删除文章中的一个块。 */
    public static function delete(int $postId, string $blockId): array
    {
        [, $row] = self::target($postId);
        $blockId = trim($blockId);
        if ($blockId === '') {
            throw new \InvalidArgumentException('block_id 必填');
        }
        $blocks = self::document($row)['document']['blocks'];
        if (!self::remove($blocks, $blockId)) {
            throw new \RuntimeException('未找到块：' . $blockId);
        }
        return self::save($row, ['version' => 1, 'blocks' => $blocks]);
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function target(int $id): array
    {
        if (!Auth::can('posts.manage')) {
            throw new \DomainException('无权访问此实体', 403);
        }
        $row = DB::fetchOne('SELECT * FROM posts WHERE id = ?', [$id]);
        if ($row === null) {
            throw new \RuntimeException('文章不存在：' . $id);
        }
        if (!Auth::isAdmin() && (int) ($row['author_id'] ?? 0) !== (int) Auth::id()) {
            throw new \DomainException('无权访问他人内容', 403);
        }
        if ($row['deleted_at'] !== null) {
            throw new \RuntimeException('文章在回收站中，无法操作块文档');
        }
        return [$id, $row];
    }

    /** @return array{document:array<string,mixed>,converted:bool} */
    private static function document(array $row): array
    {
        $format = (string) ($row['content_format'] ?? 'markdown');
        $content = (string) ($row['content'] ?? '');
        if ($format === 'blocks') {
            return ['document' => Document::parse($content), 'converted' => false];
        }
        if ($format === 'html') {
            return ['document' => HtmlImporter::fromHtml($content), 'converted' => true];
        }
        return ['document' => MarkdownImporter::fromMarkdown($content), 'converted' => true];
    }

    /** @return array{version:int,blocks:array<int,mixed>} */
    private static function normalizeBlocksArg(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('blocks 不是合法的 JSON');
            }
            $value = $decoded;
        }
        if (!is_array($value)) {
            throw new \InvalidArgumentException('blocks 必须是块对象数组或 {version,blocks} 文档');
        }
        if (!array_is_list($value)) {
            if (!isset($value['blocks']) || !is_array($value['blocks'])) {
                throw new \InvalidArgumentException('blocks 文档缺少 blocks 列表');
            }
            $value = $value['blocks'];
        }
        return ['version' => 1, 'blocks' => array_values($value)];
    }

    /** @param array{version:int,blocks:array<int,mixed>} $document */
    private static function save(array $stored, array $document): array
    {
        $normalized = Document::parse(Document::toJson($document));
        $id = (int) $stored['id'];
        $result = (new PostsController())->savePost(self::saveBody($stored, Document::toJson($normalized)), $id);
        return [
            'id' => $id,
            'contentVersion' => (int) ($result['contentVersion'] ?? 0),
            'blockCount' => count($normalized['blocks']),
        ];
    }

    /** @return array<string,mixed> 保留原文章字段，仅替换正文为块文档（action=auto 保留状态与发布时间）。 */
    private static function saveBody(array $stored, string $contentJson): array
    {
        $id = (int) $stored['id'];
        $tagIds = array_map('intval', array_column(DB::fetchAll('SELECT tag_id FROM post_tags WHERE post_id = ?', [$id]), 'tag_id'));
        $body = [
            'action' => 'auto',
            'title' => (string) $stored['title'],
            'slug' => (string) $stored['slug'],
            'excerpt' => (string) ($stored['excerpt'] ?? ''),
            'content' => $contentJson,
            'content_format' => 'blocks',
            'external_url' => (string) ($stored['external_url'] ?? ''),
            'allow_comments' => (int) ($stored['allow_comments'] ?? 1),
            'category_id' => $stored['category_id'] !== null ? (int) $stored['category_id'] : null,
            'tag_ids' => $tagIds,
            'is_pinned' => (int) ($stored['is_pinned'] ?? 0),
            'category_pinned' => (int) ($stored['category_pinned'] ?? 0),
            'seo_title' => (string) ($stored['seo_title'] ?? ''),
            'meta_description' => (string) ($stored['meta_description'] ?? ''),
            'template' => (string) ($stored['template'] ?? 'default'),
            'custom_fields' => (string) ($stored['custom_fields'] ?? ''),
            'content_version' => (int) ($stored['content_version'] ?? 1),
        ];
        if ($stored['cover_url'] !== null) {
            $body['cover_url'] = (string) $stored['cover_url'];
        }
        return $body;
    }

    private static function insertAfter(array &$blocks, string $afterId, array $newBlock): bool
    {
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            if ((string) ($block['id'] ?? '') === $afterId) {
                array_splice($blocks, $index + 1, 0, [$newBlock]);
                return true;
            }
            if (!empty($block['children']) && is_array($block['children'])) {
                $children = $block['children'];
                if (self::insertAfter($children, $afterId, $newBlock)) {
                    $blocks[$index]['children'] = $children;
                    return true;
                }
            }
        }
        return false;
    }

    private static function replace(array &$blocks, string $blockId, array $newBlock): bool
    {
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            if ((string) ($block['id'] ?? '') === $blockId) {
                $blocks[$index] = $newBlock;
                return true;
            }
            if (!empty($block['children']) && is_array($block['children'])) {
                $children = $block['children'];
                if (self::replace($children, $blockId, $newBlock)) {
                    $blocks[$index]['children'] = $children;
                    return true;
                }
            }
        }
        return false;
    }

    private static function remove(array &$blocks, string $blockId): bool
    {
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                continue;
            }
            if ((string) ($block['id'] ?? '') === $blockId) {
                array_splice($blocks, $index, 1);
                return true;
            }
            if (!empty($block['children']) && is_array($block['children'])) {
                $children = $block['children'];
                if (self::remove($children, $blockId)) {
                    $blocks[$index]['children'] = $children;
                    return true;
                }
            }
        }
        return false;
    }
}
