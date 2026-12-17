<?php

declare(strict_types=1);

namespace Causette\Calls;

use Chat;
use Database;

final class CallConversation
{
    public static function liveFilter(): string
    {
        return Chat::supportsSoftDelete() ? ' AND ch.deleted_at IS NULL' : '';
    }

    public static function lock(int $chatId, bool $nowait = false): ?object
    {
        $columns = Chat::supportsSoftDelete() ? ', deleted_at' : '';
        $wait = $nowait ? ' NOWAIT' : '';

        return Database::query(
            "SELECT id, type, created_by, chat_number$columns FROM chats WHERE id = ? FOR UPDATE$wait",
            [$chatId],
        )->fetch() ?: null;
    }

    public static function isLive(?object $chat): bool
    {
        return $chat !== null && ($chat->deleted_at ?? null) === null;
    }

    public static function activeCall(int $callId): ?object
    {
        return Database::query(
            "SELECT c.id, c.chat_id FROM calls c JOIN chats ch ON ch.id = c.chat_id
             WHERE c.id = ? AND c.status = 'active'" . self::liveFilter(),
            [$callId],
        )->fetch() ?: null;
    }

    public static function retireActiveCalls(int $chatId): void
    {
        // The archive transaction owns the chat row before changing its calls or participants.
        Database::query(
            "UPDATE call_participants SET left_at = CURRENT_TIMESTAMP
             WHERE left_at IS NULL AND call_id IN (SELECT id FROM calls WHERE chat_id = ? AND status = 'active')",
            [$chatId],
        );
        Database::query(
            "UPDATE calls SET status = 'ended', ended_at = COALESCE(ended_at, CURRENT_TIMESTAMP)
             WHERE chat_id = ? AND status = 'active'",
            [$chatId],
        );
    }
}
