<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Chat;
use Database;
use PDO;
use Setting;
use Throwable;

require_once __DIR__ . '/ThreadReplies.php';

final class SavedMessages
{
    public const LIMIT = 100;

    /** @return list<int> */
    public static function ids(int $accountId): array
    {
        return self::bookmarks($accountId)['messages'];
    }

    /** @return list<int> */
    public static function replyIds(int $accountId): array
    {
        return self::bookmarks($accountId)['replies'];
    }

    /** @return array{messages: list<int>, replies: list<int>} */
    public static function bookmarks(int $accountId): array
    {
        return self::splitIds(self::storedIds($accountId));
    }

    /** @return list<int> */
    private static function storedIds(int $accountId): array
    {
        $stored = json_decode((string)Setting::get(self::key($accountId)), true);
        if (!is_array($stored) || !array_is_list($stored)) {
            return [];
        }
        // Keep legacy message IDs positive and use negative IDs for replies in the same list.
        $ids = array_filter($stored, static fn(mixed $id): bool => is_int($id) && $id !== 0 && $id !== PHP_INT_MIN);
        return array_slice(array_values(array_unique($ids)), 0, self::LIMIT);
    }

    /** @param list<int> $ids @return array{messages: list<int>, replies: list<int>} */
    private static function splitIds(array $ids): array
    {
        $messages = [];
        $replies = [];
        foreach ($ids as $id) {
            if ($id > 0) {
                $messages[] = $id;
            } else {
                $replies[] = -$id;
            }
        }
        return ['messages' => $messages, 'replies' => $replies];
    }

    /** @return 'updated'|'unavailable'|'full' */
    public static function update(int $accountId, int $messageId, bool $save): string
    {
        return $messageId > 0 ? self::updateBookmark($accountId, $messageId, $save) : 'unavailable';
    }

    /** @return 'updated'|'unavailable'|'full' */
    public static function updateReply(int $accountId, int $replyId, bool $save): string
    {
        return $replyId > 0 ? self::updateBookmark($accountId, -$replyId, $save) : 'unavailable';
    }

    /** @return 'updated'|'unavailable'|'full' */
    private static function updateBookmark(int $accountId, int $bookmarkId, bool $save): string
    {
        $db = Database::getInstance();
        $db->beginTransaction();
        try {
            $key = self::key($accountId);
            // The duplicate-key update locks this account's list until commit.
            Database::query('INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = `value`', [$key, '[]']);
            $ids = array_values(array_diff(self::storedIds($accountId), [$bookmarkId]));
            if (($save || $bookmarkId < 0) && self::accessibleIds($accountId, [$bookmarkId]) === []) {
                $db->rollBack();
                return 'unavailable';
            }
            if ($save) {
                if (count($ids) >= self::LIMIT) {
                    $ids = self::accessibleIds($accountId, $ids);
                }
                if (count($ids) >= self::LIMIT) {
                    $db->rollBack();
                    return 'full';
                }
                $ids[] = $bookmarkId;
            }
            Setting::set($key, json_encode($ids, JSON_THROW_ON_ERROR));
            $db->commit();
            return 'updated';
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }

    /** @param list<int> $ids @return list<int> */
    private static function accessibleIds(int $accountId, array $ids): array
    {
        ['messages' => $messages, 'replies' => $replies] = self::splitIds($ids);
        $visible = [];
        if ($messages !== []) {
            $archive = Chat::supportsSoftDelete() ? ' AND c.deleted_at IS NULL' : '';
            $visible = self::lockedIds($accountId, $messages, 'm.id',
                'FROM messages m JOIN chats c ON c.id = m.chat_id '
                . 'JOIN chat_members cm ON cm.chat_id = c.id AND cm.user_id = ?',
                $archive);
        }
        if ($replies !== []) {
            $replyIds = self::lockedIds($accountId, $replies, 'r.id',
                ThreadReplies::MEMBER_ROOTS_SQL . ' JOIN thread_replies r ON r.root_id = root.id',
                ' AND r.deleted_at IS NULL');
            $visible = [...$visible, ...array_map(static fn(int $id): int => -$id, $replyIds)];
        }
        return array_values(array_intersect($ids, $visible));
    }

    /** @param non-empty-list<int> $ids @return list<int> */
    private static function lockedIds(int $accountId, array $ids, string $column, string $scope, string $condition): array
    {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        return array_map('intval', Database::query(
            "SELECT $column $scope WHERE $column IN ($placeholders)$condition FOR UPDATE",
            [$accountId, ...$ids],
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    private static function key(int $accountId): string
    {
        return 'saved_messages_' . $accountId;
    }
}
