<?php

declare(strict_types=1);

namespace Causette\Accounts;

use Database;
use RuntimeException;
use Throwable;

final class FriendshipScope
{
    public static function mode(int $userId): string
    {
        return Database::query('SELECT mode FROM friendship_modes WHERE user_id = ?', [$userId])->fetchColumn() ?: 'off';
    }

    public static function save(int $userId, string $mode): bool
    {
        if (!in_array($mode, ['off', 'current', 'future'], true)) {
            return false;
        }

        return self::atomic(static function () use ($userId, $mode): bool {
            if (self::mode($userId) === $mode) {
                return true;
            }
            if ($mode === 'off') {
                self::removeGrants($userId);
                Database::query('DELETE FROM friendship_modes WHERE user_id = ?', [$userId]);
                return true;
            }
            if (!Database::query(
                'SELECT id FROM users WHERE id = ? AND is_banned = 0 AND email_verified_at IS NOT NULL FOR UPDATE',
                [$userId],
            )->fetchColumn()) {
                return false;
            }

            Database::query('DELETE FROM friendship_modes WHERE user_id = ?', [$userId]);
            Database::query('INSERT INTO friendship_modes (user_id, mode) VALUES (?, ?)', [$userId, $mode]);
            self::includeCurrentMembers($userId);
            return true;
        });
    }

    private static function includeCurrentMembers(int $userId): void
    {
        // Keep manual relationships and record a second grant only for existing automatic friendships.
        Database::query(
            "UPDATE friends SET
                auto_by_user = CASE WHEN user_id = ? THEN 1 ELSE auto_by_user END,
                auto_by_friend = CASE WHEN friend_id = ? THEN 1 ELSE auto_by_friend END
             WHERE status = 'accepted' AND (auto_by_user = 1 OR auto_by_friend = 1)
               AND (user_id = ? OR friend_id = ?)
               AND EXISTS (SELECT 1 FROM users peer
                   WHERE peer.id = CASE WHEN friends.user_id = ? THEN friends.friend_id ELSE friends.user_id END
                     AND peer.is_banned = 0 AND peer.email_verified_at IS NOT NULL)",
            array_fill(0, 5, $userId),
        );
        Database::query(
            "INSERT INTO friends (user_id, friend_id, status, auto_by_user)
             SELECT ?, peer.id, 'accepted', 1 FROM users peer
             LEFT JOIN friends outgoing ON outgoing.user_id = ? AND outgoing.friend_id = peer.id
             LEFT JOIN friends incoming ON incoming.user_id = peer.id AND incoming.friend_id = ?
             WHERE peer.id <> ? AND peer.is_banned = 0 AND peer.email_verified_at IS NOT NULL
               AND outgoing.id IS NULL AND incoming.id IS NULL",
            array_fill(0, 4, $userId),
        );
    }

    // Called in the same locked transaction as registration or email verification.
    public static function includeNewMember(int $userId): void
    {
        $version = Database::query("SELECT value FROM settings WHERE `key` = 'database_version'")->fetchColumn();
        if (version_compare((string)$version, '1.0.15', '<')) {
            return;
        }
        Database::query(
            "INSERT INTO friends (user_id, friend_id, status, auto_by_user)
             SELECT owner.id, newcomer.id, 'accepted', 1
             FROM friendship_modes scope
             JOIN users owner ON owner.id = scope.user_id
             JOIN users newcomer ON newcomer.id = ? AND newcomer.id <> owner.id
             LEFT JOIN friends outgoing ON outgoing.user_id = owner.id AND outgoing.friend_id = newcomer.id
             LEFT JOIN friends incoming ON incoming.user_id = newcomer.id AND incoming.friend_id = owner.id
             WHERE scope.mode = 'future'
               AND owner.is_banned = 0 AND owner.email_verified_at IS NOT NULL
               AND newcomer.is_banned = 0 AND newcomer.email_verified_at IS NOT NULL
               AND outgoing.id IS NULL AND incoming.id IS NULL",
            [$userId],
        );
    }

    private static function removeGrants(int $userId): void
    {
        $soleGrant = '((friends.user_id = ? AND friends.auto_by_user = 1 AND friends.auto_by_friend = 0)
                    OR (friends.friend_id = ? AND friends.auto_by_friend = 1 AND friends.auto_by_user = 0))';
        Database::query(
            "DELETE FROM friend_favorites WHERE EXISTS (
                SELECT 1 FROM friends WHERE $soleGrant AND (
                    (friends.user_id = friend_favorites.user_id AND friends.friend_id = friend_favorites.favorite_user_id)
                    OR (friends.friend_id = friend_favorites.user_id AND friends.user_id = friend_favorites.favorite_user_id)
                )
            )",
            [$userId, $userId],
        );
        Database::query("DELETE FROM friends WHERE $soleGrant", [$userId, $userId]);
        Database::query('UPDATE friends SET auto_by_user = 0 WHERE user_id = ? AND auto_by_user = 1', [$userId]);
        Database::query('UPDATE friends SET auto_by_friend = 0 WHERE friend_id = ? AND auto_by_friend = 1', [$userId]);
    }

    public static function unfriend(int $userId, int $peerId): bool
    {
        return self::atomic(static function () use ($userId, $peerId): bool {
            $pair = [$userId, $peerId, $peerId, $userId];
            // An explicit removal takes precedence over either member's automatic mode.
            if (Database::query(
                "UPDATE friends SET status = 'rejected', auto_by_user = 0, auto_by_friend = 0, auto_excluded = 1
                 WHERE ((user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)) AND status = 'accepted'",
                $pair,
            )->rowCount() === 0) {
                return false;
            }
            Database::query(
                'DELETE FROM friend_favorites WHERE (user_id = ? AND favorite_user_id = ?) OR (user_id = ? AND favorite_user_id = ?)',
                $pair,
            );
            return true;
        });
    }

    public static function request(int $userId, int $peerId): bool
    {
        return self::atomic(static function () use ($userId, $peerId): bool {
            $pair = [$userId, $peerId, $peerId, $userId];
            $predicate = '((user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?))';
            if (Database::query("SELECT id FROM friends WHERE $predicate AND (status <> 'rejected' OR auto_excluded = 0)", $pair)->fetch()) {
                return false;
            }
            Database::query("DELETE FROM friends WHERE $predicate AND status = 'rejected' AND auto_excluded = 1", $pair);
            return Database::query(
                "INSERT INTO friends (user_id, friend_id, status) VALUES (?, ?, 'pending')",
                [$userId, $peerId],
            )->rowCount() === 1;
        });
    }

    public static function atomic(callable $operation): mixed
    {
        return self::synchronized(static function () use ($operation): mixed {
            $connection = Database::getInstance();
            $connection->beginTransaction();
            try {
                $result = $operation();
                $connection->commit();
                return $result;
            } finally {
                if ($connection->inTransaction()) {
                    $connection->rollBack();
                }
            }
        });
    }

    public static function synchronized(callable $operation): mixed
    {
        $database = (string)Database::query('SELECT DATABASE()')->fetchColumn();
        $lock = 'causette:friends:' . substr(hash('sha256', strtolower($database)), 0, 32);
        // Manual requests, scope changes and registration share one lock to serialize undirected pairs.
        if ($database === '' || (string)Database::query('SELECT GET_LOCK(?, 5)', [$lock])->fetchColumn() !== '1') {
            throw new RuntimeException('Could not acquire the friendship lock.');
        }
        try {
            return $operation();
        } finally {
            try {
                Database::query('SELECT RELEASE_LOCK(?)', [$lock]);
            } catch (Throwable) {
                // The server releases the advisory lock when the connection closes.
            }
        }
    }
}
