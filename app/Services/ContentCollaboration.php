<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\{Auth, DB};
use Pafish\Http\Comments;
use Pafish\Services\Blocks\{Document, HtmlImporter, MarkdownImporter};

/** A room is a draft against one saved version. Only the normal save path publishes it. */
final class ContentCollaboration
{
    public static function hasRoom(string $type, int $id, int $version): bool
    {
        return DB::value('SELECT 1 FROM content_collab WHERE subject_type=? AND subject_id=? AND base_version=? AND expires_at>NOW()', [$type, $id, $version]) !== null;
    }

    public static function sync(string $type, int $id, array $body): array
    {
        $user = Auth::user();
        if (!$user || !in_array($type, ['post', 'page'], true)) {
            return ['status' => 403, 'error' => '没有协作权限'];
        }
        $client = $body['client'] ?? '';
        $action = $body['action'] ?? 'sync';
        $raw = $body['steps'] ?? '[]';
        $manage = in_array($action, ['members','invite','change','remove'], true);
        if (!is_string($client) || !preg_match('/^[a-f0-9]{24}$/D', $client) || !is_string($raw)
            || (!$manage && !in_array($action, ['join', 'sync', 'leave'], true))) throw new \InvalidArgumentException();
        if (strlen($raw) > 524288) return ['status' => 413, 'error' => '本次修改过大，请先导出正文'];
        $steps = json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        if (!is_array($steps) || count($steps) > 1000 || ($action !== 'sync' && $steps)) throw new \InvalidArgumentException();
        foreach ($steps as $step) {
            if (!in_array($step->stepType ?? '', ['replace', 'replaceAround', 'addMark', 'removeMark', 'addNodeMark', 'removeNodeMark', 'attr', 'docAttr'], true)) {
                throw new \InvalidArgumentException();
            }
        }
        $who = $user['id'] . ':' . $client;
        $join = $action === 'join';
        $base = (int) ($body['base'] ?? 0);
        $since = $join ? 0 : (int) ($body['since'] ?? -1);
        if ($join) DB::execute('DELETE FROM content_collab WHERE expires_at<=NOW() LIMIT 20');
        $stale = ['status' => 409, 'error' => '协作文档已保存、过期或版本已变化，请保留本地修改后重新打开'];
        return DB::transaction(static function () use ($type, $id, $body, $user, $who, $action, $steps, $join, $base, $since, $stale, $manage): array {
            // Use the same lock order as publication. Never acknowledge a step against a replaced version.
            $fields = $join ? 'content, content_format, ' : '';
            $fields .= $type === 'post' ? 'author_id, deleted_at, ' : '';
            $row = DB::fetchOne("SELECT {$fields}content_version FROM {$type}s WHERE id = ? FOR UPDATE", [$id]);
            if (!$row || !empty($row['deleted_at'])) return ['status' => 404, 'error' => '内容不存在'];
            $key = [$type, $id];
            $role = CollaborationMembers::role($type, $id, $row);
            if (!$role || ($manage && $role !== 'owner') || ($steps && !in_array($role, ['owner','edit'], true))) {
                return ['status' => 403, 'error' => '协作权限不足或邀请已失效，请保留本地修改后重新打开'];
            }
            if ($manage) return CollaborationMembers::manage($key, $row, $body);
            $version = (int) $row['content_version'];
            if ($base <= 0 || $base > $version || ($join && $base !== $version)) return $stale;
            $room = DB::fetchOne('SELECT room, revision, seed_revision, peers, LENGTH(changes) AS bytes FROM content_collab
                WHERE subject_type=? AND subject_id=? AND base_version=? AND expires_at>NOW() FOR UPDATE', [...$key, $version]);
            if (!$room && $join) {
                $seed = match ($row['content_format']) {
                    'blocks' => Document::parse($row['content']),
                    'html' => HtmlImporter::fromHtml($row['content']),
                    default => MarkdownImporter::fromMarkdown($row['content']),
                };
                if ($row['content_format'] !== 'blocks') {
                    // Imports normally issue fresh IDs. Rejoining unchanged source must keep note anchors.
                    $prefix = 'b_src_' . substr(hash('sha256', $row['content_format'] . ':' . $row['content']), 0, 16);
                    $serial = 0;
                    self::importIds($seed['blocks'], $prefix, $serial);
                }
                $room = ['room' => bin2hex(random_bytes(12)), 'revision' => 0, 'seed_revision' => 0, 'peers' => '[]', 'bytes' => 0];
                DB::execute('DELETE FROM content_collab WHERE subject_type=? AND subject_id=?', $key);
                DB::execute("INSERT INTO content_collab (subject_type,subject_id,base_version,room,seed,changes,peers,expires_at)
                    VALUES (?,?,?,?,?,'','[]',DATE_ADD(NOW(),INTERVAL 1 DAY))", [...$key, $base, $room['room'], Document::toJson($seed)]);
            }
            if (!$room || (!$join && ($body['room'] ?? '') !== $room['room'])) return $stale;
            $rev = (int) $room['revision'];
            if ($join) $since = (int) $room['seed_revision'];
            if ($since < 0 || $since > $rev) return $stale;
            $peers = array_filter(json_decode($room['peers'], true), static fn ($p) => $p['time'] > time() - 25);
            $incoming = [];
            $append = '';
            if ($since < $rev) {
                // A retry gets the accepted steps back, including its own, instead of inserting twice.
                $log = DB::value('SELECT changes FROM content_collab WHERE subject_type=? AND subject_id=?', $key);
                foreach (explode("\n", rtrim($log)) as $line) {
                    if ($line === '') continue;
                    $batch = json_decode($line, false, 70, JSON_THROW_ON_ERROR);
                    if ($batch->end > $since) $incoming[] = $batch;
                }
                if (!$incoming || $incoming[0]->end - count($incoming[0]->steps) !== $since) return $stale;
            } elseif ($steps) {
                $rev += count($steps);
                $incoming[] = $batch = ['client' => $who, 'end' => $rev, 'steps' => $steps];
                $append = json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
                if ($room['bytes'] + strlen($append) > 4194304) return ['status' => 413, 'error' => '协作记录已满，请保留正文后保存当前协作版本'];
            }
            if ($action === 'leave') {
                unset($peers[$who]);
            } else {
                if (!isset($peers[$who]) && count($peers) >= 32) return ['status' => 409, 'error' => '协作人数已满'];
                $peers[$who] = ['client' => $who, 'name' => mb_substr(trim($user['nickname'] ?? '') ?: $user['username'], 0, 48),
                    'avatar' => Comments::avatarUrl($user['avatar_url'] ?? null, (string) ($user['email'] ?? '')),
                    'userId' => (string) $user['id'], 'role' => $role,
                    'viewPos' => min(4194304, max(-1, (int) ($body['viewPos'] ?? -1))),
                    'viewRatio' => min(1000, max(0, (int) ($body['viewRatio'] ?? 400))),
                    'time' => time(), 'revision' => $since === (int) $room['revision'] ? $rev : -1,
                    'anchor' => (int) ($body['anchor'] ?? -1), 'head' => (int) ($body['head'] ?? -1)];
            }
            $record = $action === 'sync' && isset($body['note']) && $since === (int) $room['revision'];
            if ($record) {
                // A suggestion is a server step, not a local edit: all peers, including the reviewer,
                // must apply it once. The decision event and the batch commit under the same room lock.
                $decision = null;
                $noteError = self::recordNote($key, $user, $body['note'], $peers, $role, $steps ? -1 : $rev,
                    4194304 - (int) $room['bytes'], $decision);
                if ($decision) {
                    $incoming[] = $batch = ['client'=>'suggestion', 'end'=>++$rev, 'steps'=>[$decision]];
                    $append = json_encode($batch, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
                }
            }
            $sql = 'UPDATE content_collab SET peers=?, expires_at=DATE_ADD(NOW(),INTERVAL 1 DAY)';
            $params = [json_encode($peers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
            if ($append !== '') {
                $sql .= ', changes=CONCAT(changes,?), revision=?';
                array_push($params, $append, $rev);
            }
            DB::execute($sql . ' WHERE subject_type=? AND subject_id=?', [...$params, ...$key]);
            $result = ['ok' => true, 'room' => $room['room'], 'client' => $who, 'revision' => $rev,
                'base' => $version, 'seedRevision' => (int) $room['seed_revision'], 'role' => $role,
                'batches' => $incoming, 'peers' => array_values($peers), 'defaultAvatar' => Comments::avatarUrl(null, '')];
            if ($join) {
                $result['seed'] = json_decode(DB::value('SELECT seed FROM content_collab WHERE subject_type=? AND subject_id=?', $key), true);
                DB::execute('UPDATE content_collab_members SET read_at=NOW() WHERE subject_type=? AND subject_id=? AND user_id=? AND read_at IS NULL', [...$key, $user['id']]);
            }
            if ($action !== 'leave') {
                if ($record) $result['noteError'] = $noteError;
                $read = $body['readMention'] ?? '';
                if (!$join && is_string($read) && ctype_digit($read) && strlen($read) <= 20) {
                    DB::execute('UPDATE content_mentions m JOIN content_notes n ON n.id=m.note_id SET m.read_at=NOW()
                        WHERE m.user_id=? AND m.note_id=? AND n.subject_type=? AND n.subject_id=? AND m.read_at IS NULL',
                        [$user['id'], $read, ...$key]);
                    $result['readMention'] = $read;
                }
                $cursor = $join ? 0 : max(0, (int) ($body['noteCursor'] ?? 0));
                $rows = DB::fetchAll('SELECT n.id,n.thread_id,n.payload,n.created_at,u.avatar_url,m.user_id AS mentioned,m.read_at FROM content_notes n
                    LEFT JOIN users u ON u.id=n.author_id
                    LEFT JOIN content_mentions m ON m.note_id=n.id AND m.user_id=?
                    WHERE n.subject_type=? AND n.subject_id=? AND n.id>? ORDER BY n.id LIMIT 100', [$user['id'], ...$key, $cursor]);
                $result['notes'] = array_map(static fn ($r) => [
                    'id' => (string) $r['id'], 'thread' => (string) $r['thread_id'], 'time' => $r['created_at'],
                    'avatar' => Comments::avatarUrl($r['avatar_url'], ''),
                    'mentioned' => $r['mentioned'] !== null, 'unread' => $r['mentioned'] !== null && $r['read_at'] === null,
                ] + json_decode($r['payload'], true, 8, JSON_THROW_ON_ERROR), $rows);
            }
            return $result;
        });
    }

    private static function importIds(array &$blocks, string $prefix, int &$serial): void
    {
        foreach ($blocks as &$block) {
            $block['id'] = $prefix . '_' . ++$serial;
            if (isset($block['children'])) self::importIds($block['children'], $prefix, $serial);
        }
    }

    /** The subject lock serializes notes and retries independently of the draft's lifetime. */
    private static function recordNote(array $key, array $user, mixed $raw, array $peers, string $role, int $revision, int $space, ?array &$decision): ?string
    {
        if (!is_string($raw) || strlen($raw) > 16384) return '批注内容过长';
        $note = json_decode($raw, true, 8);
        $request = $note['request'] ?? null;
        $kind = $note['kind'] ?? null;
        if ($role === 'view' || ($role === 'comment' && !in_array($kind, ['create','reply'], true))) return '没有此批注操作权限';
        if (!is_string($request) || !preg_match('/^[a-f0-9]{24}$/D', $request)
            || !in_array($kind, ['create','reply','resolve','reopen','accept','reject'], true)) return '无效的批注';
        $identity = [...$key, $user['id'], $request];
        if (DB::value('SELECT id FROM content_notes WHERE subject_type=? AND subject_id=? AND author_id=? AND request_id=?', $identity)) return null;
        $data = ['kind' => $kind, 'name' => mb_substr(trim($user['nickname'] ?? '') ?: $user['username'], 0, 48)];
        if ($kind === 'create' || $kind === 'reply') {
            $text = $note['text'] ?? null;
            if (!is_string($text) || trim($text) === '' || mb_strlen($text) > 1000) return '批注须为 1 到 1000 字';
            $data['text'] = trim($text);
            $targets = $note['mentions'] ?? [];
            if (!is_array($targets) || !array_is_list($targets) || count($targets) > 10) return '每条最多提醒 10 位成员';
            $members = [];
            foreach ($peers as $peer) {
                if (isset($peer['userId'])) $members[$peer['userId']] = $peer['name'];
            }
            foreach ($targets as $target) {
                if (!is_string($target) || !ctype_digit($target) || $target === (string) $user['id'] || !isset($members[$target])) {
                    return '提醒对象已离开，请移除后再发送';
                }
                $data['mentions'][$target] = $members[$target];
            }
            if ($targets) {
                $ids = array_keys($data['mentions']);
                $slots = implode(',', array_fill(0, count($ids), '?'));
                if (count(DB::fetchAll("SELECT id FROM users WHERE id IN ($slots) LOCK IN SHARE MODE", $ids)) !== count($ids)) {
                    return '提醒对象已离开，请移除后再发送';
                }
            }
        }
        $thread = 0;
        if ($kind === 'create') {
            $block = $note['block'] ?? null;
            $quote = $note['quote'] ?? null;
            $offset = $note['offset'] ?? null;
            if (!is_string($block) || !preg_match('/^b_[a-z0-9_]{6,31}$/D', $block)
                || !is_string($quote) || trim($quote) === '' || mb_strlen($quote) > 500
                || !is_int($offset) || $offset < 0 || $offset > 2097152) return '批注选区无效';
            $data += compact('block', 'quote', 'offset');
            if (array_key_exists('replacement', $note)) {
                $replacement = $note['replacement'];
                if (!is_string($replacement) || $replacement === $quote || mb_strlen($replacement) > 1000
                    || preg_match('/[\r\n]/', $replacement)) return '建议须为不同的单行文字，最多 1000 字';
                $data['replacement'] = $replacement;
            }
        } else {
            $thread = $note['thread'] ?? null;
            if (!is_string($thread) || !ctype_digit($thread)) return '讨论不存在';
            $payload = DB::value('SELECT payload FROM content_notes WHERE subject_type=? AND subject_id=? AND id=? AND thread_id=0', [...$key, $thread]);
            if (!$payload) return '讨论不存在';
            $root = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
            $suggestion = isset($root['replacement']);
            if ($kind !== 'reply' && $suggestion !== in_array($kind, ['accept','reject'], true)) return '讨论类型不匹配';
            if ($suggestion) {
                $last = DB::value('SELECT payload FROM content_notes WHERE subject_type=? AND subject_id=? AND thread_id=? ORDER BY id DESC LIMIT 1', [...$key,$thread]);
                if ($last && in_array(json_decode($last,true)['kind'], ['accept','reject'], true)) return '建议已处理';
            }
            if ($kind === 'accept') {
                $from = $note['from'] ?? null;
                if ($revision < 0 || ($note['revision'] ?? null) !== $revision) return '正文已更新，请重新核对建议';
                if (!is_int($from) || $from < 1 || $from > 4194304 || ($note['quote'] ?? null) !== $root['quote']
                    || ($note['block'] ?? null) !== $root['block']) return '原文已变动，请重新选择';
                // ProseMirror measures inline offsets in UTF-16 code units, including surrogate pairs.
                $length = intdiv(strlen(mb_convert_encoding($root['quote'], 'UTF-16LE', 'UTF-8')), 2);
                $step = ['stepType'=>'replace','from'=>$from,'to'=>$from + $length];
                if ($root['replacement'] !== '') {
                    $text = ['type'=>'text','text'=>$root['replacement']];
                    $marks = $note['marks'] ?? [];
                    if (!is_array($marks) || !array_is_list($marks)) return '建议格式无效';
                    foreach ($marks as $mark) {
                        if (!in_array($mark['type'] ?? null, ['bold','italic','underline','strike','code','highlight','link'], true)) return '建议格式无效';
                    }
                    if ($marks) $text['marks'] = $marks;
                    $step['slice'] = ['content'=>[$text]];
                }
                if (strlen(json_encode($step, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) + 128 > $space) return '协作记录已满，请先保存';
                $decision = $step;
            }
        }
        DB::execute('INSERT INTO content_notes(subject_type,subject_id,author_id,request_id,thread_id,payload) VALUES(?,?,?,?,?,?)',
            [...$identity, $thread, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        $noteId = DB::lastInsertId();
        foreach (array_keys($data['mentions'] ?? []) as $target) {
            DB::execute('INSERT INTO content_mentions(note_id,user_id) VALUES(?,?)', [$noteId, $target]);
        }
        return null;
    }

    public static function purge(string $type, int $id): void
    {
        DB::execute('DELETE FROM content_collab_members WHERE subject_type=? AND subject_id=?', [$type, $id]);
        DB::execute('DELETE FROM content_notes WHERE subject_type=? AND subject_id=?', [$type, $id]);
        DB::execute('DELETE FROM content_collab WHERE subject_type=? AND subject_id=?', [$type, $id]);
    }

    /** Called with the post/page locked in the save transaction. */
    public static function checkSave(string $type, int $id, int $version, array $body): void
    {
        $room = DB::fetchOne('SELECT room, revision, seed_revision, peers FROM content_collab WHERE subject_type=? AND subject_id=? AND base_version=? AND expires_at>NOW() FOR UPDATE', [$type, $id, $version]);
        if (!$room && !isset($body['collab_room'])) return;
        if ($room && $room['revision'] === $room['seed_revision'] && !isset($body['collab_room'])
            && !array_filter(json_decode($room['peers'], true), static fn ($p) => $p['time'] > time() - 25)) return;
        if (!$room || $room['room'] !== ($body['collab_room'] ?? '') || (int) ($body['collab_revision'] ?? -1) !== (int) $room['revision']) {
            throw new ContentConflictException($version, '有新的协作修改，请加入协作并完成同步后再保存。');
        }
        if (($body['collab_continue'] ?? '') !== '1') {
            DB::execute('DELETE FROM content_collab WHERE subject_type=? AND subject_id=?', [$type, $id]);
        }
    }

    /** Called after validation, under checkSave's locks. Preserve the absolute PM version for existing clients. */
    public static function checkpoint(string $type, int $id, array $body, string $content, string $format): void
    {
        if (($body['collab_continue'] ?? '') !== '1' || !isset($body['collab_room'])) return;
        $key = [$type, $id, $body['collab_room']];
        if ($format === 'blocks' && trim($content) !== '' && ($body['collab_compact'] ?? '') !== '0') {
            // Retain complete recent batches for slow peers, but never replay them onto the new seed.
            $log = (string) DB::value('SELECT changes FROM content_collab WHERE subject_type=? AND subject_id=? AND room=?', $key);
            if (strlen($log) > 1048576) $log = substr($log, strpos($log, "\n", strlen($log) - 1048576) + 1);
            DB::execute('UPDATE content_collab SET seed=?,seed_revision=revision,changes=? WHERE subject_type=? AND subject_id=? AND room=?', [$content, $log, ...$key]);
        }
        DB::execute('UPDATE content_collab SET base_version=base_version+1,expires_at=DATE_ADD(NOW(),INTERVAL 1 DAY)
            WHERE subject_type=? AND subject_id=? AND room=?', $key);
    }
}
