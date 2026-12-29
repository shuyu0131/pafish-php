<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('PAFISH_ROOT', dirname(__DIR__));
require PAFISH_ROOT . '/vendor/autoload.php';
require __DIR__ . '/Fixtures/MySql.php';
use Pafish\Core\Config;
use Pafish\Core\SqlScript;
use Pafish\Tests\MySql;
use Pafish\Services\Migrator;
Config::load(Config::resolveFile(PAFISH_ROOT));
$fixture = new MySql('qa_core_' . bin2hex(random_bytes(6)) . '_');
$schema = file_get_contents(__DIR__ . '/Fixtures/legacy-v1.2.3/schema.sql');
try {
    foreach (SqlScript::split($schema) as $sql) {
        try { $fixture->query($sql); } catch (PDOException $e) {
            if (!str_contains($sql, 'WITH PARSER ngram')) throw $e;
            $fixture->query(str_replace(' WITH PARSER ngram', '', $sql));
        }
    }
    $fixture->query("INSERT INTO users (id,username,email,password_hash,role) VALUES (1,'fixture','fixture@invalid.test','fixture','ADMIN')");
    $fixture->query("INSERT INTO posts (id,title,slug,content,status,author_id,updated_at) VALUES (1,'Fixture','fixture','body','PUBLISHED',1,'2023-01-02 03:04:05')");
    $fixture->query("INSERT INTO pages (id,title,slug,content,content_format,updated_at) VALUES (1,'Page','page','<p>Page</p>','html','2023-01-02 03:04:05')");
    $fixture->query("INSERT INTO comments (post_id,author_name,author_email,content) VALUES (1,'Visitor','visitor@invalid.test','legacy comment')");
    $result = Migrator::run($fixture, PAFISH_ROOT . '/migrations');
    if ($fixture->query('SELECT COUNT(*) FROM comments')->fetchColumn() != 1) throw new RuntimeException('Lost legacy comment');
    foreach (['posts' => 'body', 'pages' => 'Page'] as $table => $text) {
        $row = $fixture->query("SELECT content_text, content_version, updated_at FROM {$table} WHERE id = 1")->fetch();
        if ($row['content_text'] !== $text || (int) $row['content_version'] !== 1 || $row['updated_at'] !== '2023-01-02 03:04:05') {
            throw new RuntimeException("Unexpected backfill result for {$table}");
        }
    }
    echo 'PASS Search text backfill preserves article and page modification dates' . PHP_EOL;
    // Simulate a previous run that created only the first column in each migration.
    $fixture->query('ALTER TABLE content_collab_members DROP COLUMN read_at');
    $fixture->query('ALTER TABLE content_patterns DROP INDEX uq_pattern_sync, DROP COLUMN revision');
    $fixture->query("DELETE FROM schema_migrations WHERE version IN ('zzzzzzzzzzzzzzzzzz_collab_inbox','zzzzzzzzzzzzzzzzzzz_synced_patterns')");
    Migrator::run($fixture, PAFISH_ROOT . '/migrations');
    $fixture->query('SELECT invited_at,read_at FROM content_collab_members LIMIT 0');
    $fixture->query('SELECT sync_key,revision FROM content_patterns LIMIT 0');
    if (!$fixture->query("SHOW INDEX FROM content_patterns WHERE Key_name='uq_pattern_sync' AND Non_unique=0")->fetch()
        || Migrator::run($fixture, PAFISH_ROOT . '/migrations')['applied'] !== []) {
        throw new RuntimeException('Incomplete collaboration or pattern migration retry');
    }
    echo 'PASS Partial collaboration and pattern upgrades resume and repeated upgrades are idle' . PHP_EOL;
    $fixture->query('ALTER TABLE content_patterns DROP INDEX uq_pattern_sync, ADD INDEX uq_pattern_sync (sync_key)');
    $fixture->query("DELETE FROM schema_migrations WHERE version='zzzzzzzzzzzzzzzzzzz_synced_patterns'");
    try {
        Migrator::run($fixture, PAFISH_ROOT . '/migrations');
        throw new RuntimeException('Incorrect pattern index was accepted');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(), 'uq_pattern_sync')) throw $e;
    }
    if (in_array('zzzzzzzzzzzzzzzzzzz_synced_patterns', Migrator::appliedVersions($fixture), true)) {
        throw new RuntimeException('Incorrect pattern index was marked as applied');
    }
    $fixture->query('ALTER TABLE content_patterns DROP INDEX uq_pattern_sync');
    Migrator::run($fixture, PAFISH_ROOT . '/migrations');
    echo 'PASS A conflicting non-unique pattern index prevents migration registration' . PHP_EOL;
    $migration = require PAFISH_ROOT . '/migrations/zzzzzz_page_comments.php';
    $migration($fixture);
    echo 'PASS v1.2.3 schema and existing comment upgrade successfully; migration retry succeeds' . PHP_EOL;
    echo json_encode($result) . PHP_EOL;
} finally { $fixture->cleanup(); }
