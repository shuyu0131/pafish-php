<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\{Auth, DB};
use Pafish\Services\Blocks\Document;

final class ContentPatterns
{
    public static function handle(int $uid, array $body): array
    {
        $action = $body['action'] ?? 'list';
        if (!in_array($action, ['list','create','rename','delete','share','update','resolve'], true)) throw new \InvalidArgumentException('样板操作无效');
        if ($action === 'resolve') {
            $keys = explode(',', (string) ($body['keys'] ?? ''));
            return ['ok'=>true,'items'=>self::lookup($keys)];
        }
        // Publishing a live source changes already published pages, even outside the current document.
        $revision = (int) ($body['revision'] ?? 0);
        if (in_array($action, ['share','update'], true) && !Auth::isAdmin()) throw new \InvalidArgumentException('仅管理员可发布同步样板');
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        $id = (int) ($body['id'] ?? 0);
        if ($action === 'create' || $action === 'rename') {
            if (!$name || mb_strlen($name) > 60) throw new \InvalidArgumentException('样板名称须为 1 至 60 字');
        }
        $json = null;
        if ($action === 'create' || $action === 'update') {
            $raw = $body['document'] ?? '';
            if (!is_string($raw) || strlen($raw) > 131072) throw new \InvalidArgumentException('单份样板不能超过 128 KiB');
            try { $doc = Document::parse($raw); }
            catch (\RuntimeException $e) { throw new \InvalidArgumentException($e->getMessage()); }
            if (count($doc['blocks']) !== 1 || $doc['blocks'][0]['type'] === 'listItem') throw new \InvalidArgumentException('请选择一个区块或组合');
            foreach (Document::walk($doc['blocks']) as $part) {
                if (isset($part['meta']['pattern'])) throw new \InvalidArgumentException('请先解除同步，再保存为样板');
            }
            $json = Document::toJson($doc);
            if (strlen($json) > 131072) throw new \InvalidArgumentException('单份样板不能超过 128 KiB');
        }
        if ($action !== 'list') {
            DB::transaction(static function () use ($uid, $action, $id, $name, $json, $revision): void {
                DB::value('SELECT id FROM users WHERE id=? FOR UPDATE', [$uid]);
                if ($action !== 'create') {
                    $row = DB::fetchOne('SELECT sync_key,revision FROM content_patterns WHERE user_id=? AND id=? FOR UPDATE', [$uid,$id]);
                    if (!$row) throw new \InvalidArgumentException('找不到该样板，请重新打开样板库');
                    if ($row['sync_key'] && !Auth::isAdmin()) throw new \InvalidArgumentException('仅管理员可修改同步样板');
                    if (($row['sync_key'] || $action === 'share') && (int) $row['revision'] !== $revision) {
                        throw new \InvalidArgumentException('样板已更新，请重新打开样板库');
                    }
                }
                if (in_array($action, ['create','rename'], true) && DB::value('SELECT id FROM content_patterns WHERE user_id=? AND name=? AND id<>?', [$uid,$name,$action === 'create' ? 0 : $id])) {
                    throw new \InvalidArgumentException('已有同名样板');
                }
                if ($action === 'create') {
                    if ((int) DB::value('SELECT COUNT(*) FROM content_patterns WHERE user_id=?', [$uid]) >= 40) throw new \InvalidArgumentException('最多保存 40 份个人样板');
                    DB::execute('INSERT INTO content_patterns(user_id,name,document) VALUES(?,?,?)', [$uid,$name,$json]);
                } elseif ($action === 'rename') {
                    DB::execute('UPDATE content_patterns SET name=? WHERE user_id=? AND id=?', [$name,$uid,$id]);
                } elseif ($action === 'share') {
                    if ($row['sync_key']) throw new \InvalidArgumentException('样板已启用同步');
                    DB::execute('UPDATE content_patterns SET sync_key=? WHERE user_id=? AND id=?', [bin2hex(random_bytes(16)),$uid,$id]);
                } elseif ($action === 'update') {
                    if (!$row['sync_key']) throw new \InvalidArgumentException('请先启用同步');
                    DB::execute('UPDATE content_patterns SET document=?,revision=revision+1 WHERE user_id=? AND id=?', [$json,$uid,$id]);
                } else {
                    DB::execute('DELETE FROM content_patterns WHERE user_id=? AND id=?', [$uid,$id]);
                }
            });
        }
        $rows = DB::fetchAll('SELECT id,name,document,sync_key,revision FROM content_patterns WHERE user_id=? ORDER BY id DESC', [$uid]);
        return ['ok'=>true,'canSync'=>Auth::isAdmin(),'items'=>array_map(static fn ($r) => ['id'=>(string) $r['id'], 'name'=>$r['name'],
            'key'=>$r['sync_key'], 'revision'=>(int) $r['revision'],
            'block'=>json_decode($r['document'], true, 64, JSON_THROW_ON_ERROR)['blocks'][0]], $rows)];
    }

    private static function lookup(array $keys): array
    {
        $keys = array_values(array_unique(array_filter($keys, static fn ($k) => is_string($k) && preg_match('/^[a-f0-9]{32}$/D', $k))));
        if (!$keys) return [];
        $keys = array_slice($keys, 0, 40);
        $slots = implode(',', array_fill(0, count($keys), '?'));
        $items = [];
        foreach (DB::fetchAll("SELECT sync_key,revision,document FROM content_patterns WHERE sync_key IN ($slots)", $keys) as $row) {
            $items[$row['sync_key']] = ['revision'=>(int) $row['revision'], 'bytes'=>strlen($row['document']),
                'block'=>Document::parse($row['document'])['blocks'][0]];
        }
        return $items;
    }

    /** Resolve once per render. Never recurse into a source, or expand an unbounded number of copies. */
    public static function resolve(array $blocks): array
    {
        $keys = [];
        foreach (Document::walk($blocks) as $block) {
            if (($block['type'] ?? '') === 'group' && isset($block['meta']['pattern'])) $keys[] = $block['meta']['pattern'];
        }
        if (!$keys) return $blocks;
        $sources = self::lookup($keys);
        $budget = Document::MAX_BYTES;
        $visit = static function (array &$list) use (&$visit, $sources, &$budget): void {
            foreach ($list as &$block) {
                $key = $block['meta']['pattern'] ?? null;
                $source = is_string($key) && ($block['type'] ?? '') === 'group' ? ($sources[$key] ?? null) : null;
                if ($source && $source['bytes'] <= $budget) {
                    $budget -= $source['bytes'];
                    $block = $source['block'];
                } elseif (is_array($block['children'] ?? null)) {
                    $visit($block['children']);
                }
            }
        };
        $visit($blocks);
        return $blocks;
    }
}
