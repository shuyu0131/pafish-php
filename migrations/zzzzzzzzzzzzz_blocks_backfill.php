<?php

declare(strict_types=1);

/** 为存量文章与页面回填 content_text（纯文本派生列）。分批执行，可重复运行。 */
return static function (\PDO $pdo): void {
    foreach (['posts', 'pages'] as $table) {
        $lastId = 0;
        $select = $pdo->prepare("SELECT id, content, content_format FROM {$table} WHERE id > ? AND content_text IS NULL ORDER BY id LIMIT 200");
        // 仅补搜索文本，不触发 updated_at 的 ON UPDATE CURRENT_TIMESTAMP。
        $update = $pdo->prepare("UPDATE {$table} SET content_text = ?, updated_at = updated_at WHERE id = ? AND content_text IS NULL");
        do {
            $select->execute([$lastId]);
            $rows = $select->fetchAll(\PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $lastId = (int) $row['id'];
                $format = (string) ($row['content_format'] ?? 'markdown');
                if (!in_array($format, ['markdown', 'html', 'blocks'], true)) {
                    $format = 'markdown';
                }
                $text = \Pafish\Services\Content::plain((string) ($row['content'] ?? ''), $format);
                $update->execute([$text, $lastId]);
            }
        } while (count($rows) === 200);
    }
};
