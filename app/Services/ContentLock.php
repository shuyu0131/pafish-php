<?php

declare(strict_types=1);

namespace Pafish\Services;

use Pafish\Core\DB;

/** 文章与页面编辑占用租约（90 秒心跳续期，过期视为空闲）。时间比较统一用 PHP 时区，避免与数据库时区不一致。 */
final class ContentLock
{
    public const DEFAULT_TTL = 90;
    private const SUBJECTS = ['post', 'page'];

    /**
     * 申请或续租编辑占用。他人持有未过期租约时返回 acquired=false 与持有人信息。
     *
     * @return array{acquired:bool,token:?string,expires_at:?string,holder:?array{user_id:int,user_name:string,expires_at:string}}
     */
    public static function acquire(
        string $subjectType,
        int $subjectId,
        int $userId,
        string $userName = '',
        int $ttl = self::DEFAULT_TTL
    ): array {
        self::assertSubject($subjectType, $subjectId, $userId);
        $ttl = max(30, min(600, $ttl));
        $token = bin2hex(random_bytes(32));
        $name = mb_substr(trim($userName), 0, 100);
        $now = time();
        $expires = date('Y-m-d H:i:s', $now + $ttl);
        return DB::transaction(static function () use ($subjectType, $subjectId, $userId, $name, $token, $expires, $now): array {
            $row = DB::fetchOne(
                'SELECT * FROM content_locks WHERE subject_type = ? AND subject_id = ? FOR UPDATE',
                [$subjectType, $subjectId]
            );
            $expired = $row !== null && strtotime((string) $row['expires_at']) <= $now;
            if ($row !== null && !$expired && (int) $row['user_id'] !== $userId) {
                return [
                    'acquired' => false,
                    'token' => null,
                    'expires_at' => null,
                    'holder' => [
                        'user_id' => (int) $row['user_id'],
                        'user_name' => (string) $row['user_name'],
                        'expires_at' => (string) $row['expires_at'],
                    ],
                ];
            }
            if ($row === null) {
                DB::execute(
                    'INSERT INTO content_locks (subject_type, subject_id, user_id, user_name, token, expires_at) VALUES (?, ?, ?, ?, ?, ?)',
                    [$subjectType, $subjectId, $userId, $name, $token, $expires]
                );
            } else {
                DB::execute(
                    'UPDATE content_locks SET user_id = ?, user_name = ?, token = ?, expires_at = ?, updated_at = NOW() WHERE subject_type = ? AND subject_id = ?',
                    [$userId, $name, $token, $expires, $subjectType, $subjectId]
                );
            }
            return ['acquired' => true, 'token' => $token, 'expires_at' => $expires, 'holder' => null];
        });
    }

    /** 心跳续期；令牌不匹配、已过期或租约已被他人接管时返回 false。 */
    public static function heartbeat(string $subjectType, int $subjectId, int $userId, string $token, int $ttl = self::DEFAULT_TTL): bool
    {
        self::assertSubject($subjectType, $subjectId, $userId);
        if ($token === '') {
            return false;
        }
        $ttl = max(30, min(600, $ttl));
        $now = time();
        $row = DB::fetchOne(
            'SELECT user_id, token, expires_at FROM content_locks WHERE subject_type = ? AND subject_id = ?',
            [$subjectType, $subjectId]
        );
        if ($row === null || (int) $row['user_id'] !== $userId || !hash_equals((string) $row['token'], $token)
            || strtotime((string) $row['expires_at']) <= $now) {
            return false;
        }
        $expires = date('Y-m-d H:i:s', $now + $ttl);
        DB::execute(
            'UPDATE content_locks SET expires_at = ?, updated_at = NOW() WHERE subject_type = ? AND subject_id = ? AND user_id = ? AND token = ?',
            [$expires, $subjectType, $subjectId, $userId, $token]
        );
        return true;
    }

    /** 释放自己持有的租约；令牌不匹配时不影响他人。 */
    public static function release(string $subjectType, int $subjectId, int $userId, string $token): bool
    {
        self::assertSubject($subjectType, $subjectId, $userId);
        if ($token === '') {
            return false;
        }
        return DB::execute(
            'DELETE FROM content_locks WHERE subject_type = ? AND subject_id = ? AND user_id = ? AND token = ?',
            [$subjectType, $subjectId, $userId, $token]
        ) > 0;
    }

    /**
     * @return array{locked:bool,mine:bool,holder:?array{user_id:int,user_name:string,expires_at:string},expires_at:?string}
     */
    public static function status(string $subjectType, int $subjectId, int $userId): array
    {
        self::assertSubject($subjectType, $subjectId, $userId);
        $row = DB::fetchOne(
            'SELECT * FROM content_locks WHERE subject_type = ? AND subject_id = ?',
            [$subjectType, $subjectId]
        );
        if ($row === null) {
            return ['locked' => false, 'mine' => false, 'holder' => null, 'expires_at' => null];
        }
        if (strtotime((string) $row['expires_at']) <= time()) {
            DB::execute(
                'DELETE FROM content_locks WHERE subject_type = ? AND subject_id = ? AND expires_at = ?',
                [$subjectType, $subjectId, (string) $row['expires_at']]
            );
            return ['locked' => false, 'mine' => false, 'holder' => null, 'expires_at' => null];
        }
        $mine = (int) $row['user_id'] === $userId;
        return [
            'locked' => true,
            'mine' => $mine,
            'holder' => $mine ? null : [
                'user_id' => (int) $row['user_id'],
                'user_name' => (string) $row['user_name'],
                'expires_at' => (string) $row['expires_at'],
            ],
            'expires_at' => (string) $row['expires_at'],
        ];
    }

    private static function assertSubject(string $subjectType, int $subjectId, int $userId): void
    {
        if (!in_array($subjectType, self::SUBJECTS, true) || $subjectId <= 0 || $userId <= 0) {
            throw new \InvalidArgumentException('编辑占用归属无效');
        }
    }
}
