<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\DB;

/** 文章与页面正文的历史修订：保存前快照、列表、查找与保留清理。 */
final class ContentHistory
{
    public const KEEP = 50;
    private const SUBJECTS = ['post', 'page'];
    private const SOURCES = ['save', 'import', 'restore', 'ai', 'collab'];

    /**
     * 记录一份修订快照并清理超出保留份数的旧记录。
     *
     * @param array{title?:string,content?:string,content_format?:string,content_text?:?string} $snapshot
     */
    public static function record(
        string $subjectType,
        int $subjectId,
        array $snapshot,
        int $authorId = 0,
        string $source = 'save',
        string $summary = ''
    ): ?int {
        self::assertSubject($subjectType, $subjectId);
        if (!in_array($source, self::SOURCES, true)) {
            $source = 'save';
        }
        $title = (string) ($snapshot['title'] ?? '');
        if (mb_strlen($title) > 255) {
            $title = mb_substr($title, 0, 255);
        }
        $content = (string) ($snapshot['content'] ?? '');
        $format = (string) ($snapshot['content_format'] ?? 'markdown');
        if (!in_array($format, ['markdown', 'html', 'blocks'], true)) {
            $format = 'markdown';
        }
        $text = $snapshot['content_text'] ?? null;
        if ($text !== null && !is_string($text)) {
            $text = null;
        }
        DB::execute(
            'INSERT INTO content_revisions (subject_type, subject_id, title, content, content_format, content_text, author_id, source, summary) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$subjectType, $subjectId, $title, $content, $format, $text, max(0, $authorId), $source, mb_substr($summary, 0, 255)]
        );
        $id = DB::lastInsertId();
        self::prune($subjectType, $subjectId);
        return $id;
    }

    /** @return list<array<string,mixed>> 按时间倒序，不含完整正文 */
    public static function list(string $subjectType, int $subjectId, int $limit = 30): array
    {
        self::assertSubject($subjectType, $subjectId);
        $limit = max(1, min(100, $limit));
        return DB::fetchAll(
            "SELECT r.id, r.subject_type, r.subject_id, r.title, r.content_format, r.author_id, r.source, r.summary, r.created_at,
                LENGTH(r.content) AS size, LEFT(COALESCE(r.content_text, ''), 240) AS preview, COALESCE(NULLIF(u.nickname,''),u.username) AS saved_by
             FROM content_revisions r LEFT JOIN users u ON u.id=r.author_id WHERE r.subject_type = ? AND r.subject_id = ? ORDER BY r.id DESC LIMIT {$limit}",
            [$subjectType, $subjectId]
        );
    }

    /** @return array<string,mixed>|null 含完整正文 */
    public static function find(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        return DB::fetchOne('SELECT * FROM content_revisions WHERE id = ?', [$id]);
    }

    /** 删除超出保留份数的旧记录，返回删除条数。 */
    public static function prune(string $subjectType, int $subjectId): int
    {
        self::assertSubject($subjectType, $subjectId);
        $cutoff = DB::value(
            'SELECT id FROM content_revisions WHERE subject_type = ? AND subject_id = ? ORDER BY id DESC LIMIT 1 OFFSET ' . self::KEEP,
            [$subjectType, $subjectId]
        );
        if ($cutoff === null || $cutoff === false || $cutoff === '') {
            return 0;
        }
        return DB::execute(
            'DELETE FROM content_revisions WHERE subject_type = ? AND subject_id = ? AND id <= ?',
            [$subjectType, $subjectId, (int) $cutoff]
        );
    }

    private static function assertSubject(string $subjectType, int $subjectId): void
    {
        if (!in_array($subjectType, self::SUBJECTS, true) || $subjectId <= 0) {
            throw new \InvalidArgumentException('修订记录归属无效');
        }
    }
}
