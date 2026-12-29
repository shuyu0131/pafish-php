<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\{Auth, DB};
use Pafish\Http\Comments;

/** Document grants never confer dashboard, revision, upload or publication capabilities. */
final class CollaborationMembers
{
    public static function role(string $type, int $id, array $row): ?string
    {
        if (!Auth::id()) return null;
        if (Auth::isAdmin() || ($type === 'post' && Auth::can('posts.manage') && (int) $row['author_id'] === (int) Auth::id())) return 'owner';
        $role = DB::value('SELECT access_role FROM content_collab_members WHERE subject_type=? AND subject_id=? AND user_id=?
            AND (expires_at IS NULL OR expires_at>NOW())', [$type, $id, Auth::id()]);
        return in_array($role, ['edit','comment','view'], true) ? $role : null;
    }

    /** Caller holds the document lock, in the same order as sync and save. */
    public static function manage(array $key, array $row, array $body): array
    {
        $action = $body['action'];
        if ($action !== 'members') {
            $username = $body['username'] ?? null;
            if (!is_string($username) || trim($username) === '' || mb_strlen($username) > 50) throw new \InvalidArgumentException();
            $user = DB::fetchOne('SELECT id,role,disabled FROM users WHERE username=? LOCK IN SHARE MODE', [trim($username)]);
            if (!$user) return ['status' => 404, 'error' => '找不到该站内账号'];
            $uid = (int) $user['id'];
            $params = [...$key, $uid];
            if ($action === 'remove') {
                DB::execute('DELETE FROM content_collab_members WHERE subject_type=? AND subject_id=? AND user_id=?', $params);
            } else {
                if ($user['disabled'] || $user['role'] === 'ADMIN' || ($uid === (int) ($row['author_id'] ?? 0) && $user['role'] === 'EDITOR')) {
                    return ['status' => 400, 'error' => '该账号已拥有管理权限或不可用'];
                }
                $role = $body['role'] ?? '';
                if (!in_array($role, ['edit','comment','view'], true)) throw new \InvalidArgumentException();
                if ($action === 'change') {
                    DB::execute('UPDATE content_collab_members SET access_role=?,invited_at=NOW(),read_at=NULL WHERE subject_type=? AND subject_id=? AND user_id=?', [$role, ...$params]);
                } else {
                    $days = $body['days'] ?? '';
                    if (!in_array($days, ['1','7','30','0'], true)) throw new \InvalidArgumentException();
                    DB::execute('INSERT INTO content_collab_members(subject_type,subject_id,user_id,access_role,expires_at)
                        VALUES(?,?,?,?,IF(?=0,NULL,DATE_ADD(NOW(),INTERVAL ? DAY)))
                        ON DUPLICATE KEY UPDATE access_role=VALUES(access_role),expires_at=VALUES(expires_at),invited_at=NOW(),read_at=NULL', [...$params, $role, (int) $days, (int) $days]);
                }
            }
            if ($action === 'remove') {
                $raw = DB::value('SELECT peers FROM content_collab WHERE subject_type=? AND subject_id=? FOR UPDATE', $key);
                if ($raw) {
                    $peers = array_filter(json_decode($raw, true), static fn ($p) => (int) ($p['userId'] ?? 0) !== $uid);
                    DB::execute('UPDATE content_collab SET peers=? WHERE subject_type=? AND subject_id=?', [json_encode($peers, JSON_THROW_ON_ERROR), ...$key]);
                }
            }
        }
        $rows = DB::fetchAll('SELECT u.username,u.nickname,u.avatar_url,m.access_role,m.expires_at,m.expires_at<=NOW() AS expired
            FROM content_collab_members m JOIN users u ON u.id=m.user_id WHERE subject_type=? AND subject_id=? ORDER BY u.username', $key);
        return ['ok' => true, 'members' => array_map(static fn ($u) => [
            'username' => $u['username'], 'name' => $u['nickname'] ?: $u['username'], 'role' => $u['access_role'],
            'avatar' => Comments::avatarUrl($u['avatar_url'], ''), 'expires' => $u['expires_at'], 'expired' => (bool) $u['expired'],
        ], $rows)];
    }
}
