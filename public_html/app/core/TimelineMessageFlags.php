<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Database;
use PDO;

final class TimelineMessageFlags
{
    /** @param list<object> $messages */
    public static function attach(int $chatId, array $messages): void
    {
        $ids = [];
        foreach ($messages as $message) {
            if (empty($message->is_system_event)) {
                $ids[] = (int) $message->id;
            }
        }
        if ($ids === []) {
            return;
        }

        // Quotes can come from any page, but only visible messages need a flag.
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $quotedIds = Database::query(
            "SELECT DISTINCT quoted_message_id FROM messages WHERE chat_id = ? AND quoted_message_id IN ($placeholders)",
            [$chatId, ...$ids],
        )->fetchAll(PDO::FETCH_COLUMN);
        $quoted = array_fill_keys($quotedIds, true);

        foreach ($messages as $message) {
            if (empty($message->is_system_event)) {
                $message->is_quoted = isset($quoted[(int) $message->id]);
                $message->has_attachments = is_array($message->attachments ?? null) && $message->attachments !== [];
            }
        }
    }
}
