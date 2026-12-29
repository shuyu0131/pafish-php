<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\{Auth, DB};

/** Invitations and mentions share their read state with the document, not a second event log. */
final class CollaborationInbox
{
    public static function load(string $action, int $offset = 0): array
    {
        $uid = Auth::id();
        if (!$uid) throw new \LogicException('Login required');
        if ($action === 'read') {
            DB::transaction(static function () use ($uid): void {
                DB::execute('UPDATE content_collab_members SET read_at=NOW() WHERE user_id=? AND read_at IS NULL', [$uid]);
                DB::execute('UPDATE content_mentions SET read_at=NOW() WHERE user_id=? AND read_at IS NULL', [$uid]);
            });
        }
        $owner = Auth::isAdmin() ? '1' : (Auth::can('posts.manage') ? 'p.author_id=m.user_id' : '0');
        $invites = " FROM content_collab_members m
            LEFT JOIN posts p ON m.subject_type='post' AND p.id=m.subject_id AND p.deleted_at IS NULL
            LEFT JOIN pages g ON m.subject_type='page' AND g.id=m.subject_id AND g.deleted_at IS NULL
            WHERE m.user_id=? AND (m.expires_at IS NULL OR m.expires_at>NOW()) AND (p.id IS NOT NULL OR g.id IS NOT NULL)";
        $mentions = " FROM content_mentions m JOIN content_notes n ON n.id=m.note_id
            LEFT JOIN posts p ON n.subject_type='post' AND p.id=n.subject_id AND p.deleted_at IS NULL
            LEFT JOIN pages g ON n.subject_type='page' AND g.id=n.subject_id AND g.deleted_at IS NULL
            LEFT JOIN content_collab_members a ON a.subject_type=n.subject_type AND a.subject_id=n.subject_id AND a.user_id=m.user_id
            WHERE m.user_id=? AND (p.id IS NOT NULL OR g.id IS NOT NULL)
            AND ($owner OR (a.user_id IS NOT NULL AND (a.expires_at IS NULL OR a.expires_at>NOW())))";
        $unread = (int) DB::value("SELECT (SELECT COUNT(*) $invites AND m.read_at IS NULL) + (SELECT COUNT(*) $mentions AND m.read_at IS NULL)", [$uid, $uid]);
        $result = ['ok'=>true, 'unread'=>$unread];
        if ($action === 'count') return $result;
        $where = $action === 'unread' ? ' AND m.read_at IS NULL' : '';
        $offset = max(0, $offset);
        $rows = DB::fetchAll("SELECT m.subject_type,m.subject_id,COALESCE(p.title,g.title) AS title,m.invited_at AS stamp,
                m.read_at,m.access_role,NULL AS payload,0 AS note_id,0 AS manager $invites $where
            UNION ALL SELECT n.subject_type,n.subject_id,COALESCE(p.title,g.title),n.created_at,m.read_at,NULL,n.payload,n.id,$owner $mentions $where
            ORDER BY stamp DESC,note_id DESC,subject_type,subject_id DESC LIMIT 13 OFFSET $offset", [$uid, $uid]);
        $result['more'] = count($rows) > 12;
        $result['items'] = [];
        foreach (array_slice($rows, 0, 12) as $row) {
            $type = $row['subject_type'];
            $id = (int) $row['subject_id'];
            $note = json_decode($row['payload'] ?? '{}', true);
            $path = $row['manager'] ? "/admin/{$type}s/{$id}/edit" : "/admin/content/{$type}/{$id}/shared";
            $result['items'][] = [
                'title'=>$row['title'], 'time'=>substr($row['stamp'], 0, 16), 'unread'=>$row['read_at'] === null,
                'role'=>$row['access_role'], 'name'=>$note['name'] ?? '', 'text'=>mb_substr($note['text'] ?? '', 0, 120),
                'url'=>url_to($path) . ($row['note_id'] ? '#collaborate-note-' . $row['note_id'] : '#collaborate'),
            ];
        }
        return $result;
    }
}
