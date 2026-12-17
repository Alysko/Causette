<?php

declare(strict_types=1);

namespace Causette\Installation;

use PDO;
use RuntimeException;
use Throwable;

final class PollTimelineUpgrade
{
    private const PROGRESS_KEY = 'poll_timeline_upgrade_1016';

    public static function apply(PDO $connection): void
    {
        self::ensureSchema($connection);

        $progress = $connection->prepare('SELECT `value` FROM settings WHERE `key` = ?');
        $progress->execute([self::PROGRESS_KEY]);
        if ($progress->fetchColumn() === 'complete') {
            return;
        }

        $connection->beginTransaction();
        try {
            // Recording completion with the insert makes it safe to retry after the DDL has committed.
            $connection->exec("INSERT INTO messages (chat_id, user_id, content, created_at, poll_id, poll_backfilled)
                SELECT p.chat_id, p.creator_user_id, p.question, p.created_at, p.id, 1
                FROM polls p JOIN chats c ON c.id = p.chat_id AND c.type = 'group'
                WHERE NOT EXISTS (SELECT 1 FROM messages m WHERE m.poll_id = p.id)
                ORDER BY p.created_at, p.id");
            $done = $connection->prepare("INSERT INTO settings (`key`, `value`) VALUES (?, 'complete')");
            $done->execute([self::PROGRESS_KEY]);
            $connection->commit();
        } catch (Throwable $failure) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $failure;
        }
    }

    private static function ensureSchema(PDO $connection): void
    {
        $columns = $connection->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages'
            AND COLUMN_NAME IN ('poll_id', 'poll_backfilled')")->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        $changes = [];
        if (!isset($columns['poll_id'])) {
            $changes[] = 'ADD COLUMN poll_id BIGINT NULL DEFAULT NULL';
        } elseif (!preg_match('/^bigint(?:\(\d+\))?$/', $columns['poll_id']['COLUMN_TYPE'])
            || $columns['poll_id']['IS_NULLABLE'] !== 'YES'
            || !in_array($columns['poll_id']['COLUMN_DEFAULT'], [null, 'NULL'], true)) {
            throw new RuntimeException('Unexpected messages.poll_id definition.');
        }
        if (!isset($columns['poll_backfilled'])) {
            $changes[] = 'ADD COLUMN poll_backfilled TINYINT(1) NOT NULL DEFAULT 0';
        } elseif ($columns['poll_backfilled']['COLUMN_TYPE'] !== 'tinyint(1)'
            || $columns['poll_backfilled']['IS_NULLABLE'] !== 'NO' || (string)$columns['poll_backfilled']['COLUMN_DEFAULT'] !== '0') {
            throw new RuntimeException('Unexpected messages.poll_backfilled definition.');
        }

        $index = $connection->query("SELECT COLUMN_NAME, NON_UNIQUE, SUB_PART FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND INDEX_NAME = 'uniq_messages_poll'")
            ->fetchAll(PDO::FETCH_ASSOC);
        if ($index === []) {
            $changes[] = 'ADD UNIQUE KEY uniq_messages_poll (poll_id)';
        } elseif (count($index) !== 1 || $index[0]['COLUMN_NAME'] !== 'poll_id'
            || (int)$index[0]['NON_UNIQUE'] !== 0 || $index[0]['SUB_PART'] !== null) {
            throw new RuntimeException('Unexpected uniq_messages_poll definition.');
        }

        $reference = $connection->query("SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
                k.REFERENCED_TABLE_SCHEMA = DATABASE() AS local_reference, r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME
              AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = 'messages' AND k.CONSTRAINT_NAME = 'fk_messages_poll'")
            ->fetchAll(PDO::FETCH_ASSOC);
        if ($reference === []) {
            $changes[] = 'ADD CONSTRAINT fk_messages_poll FOREIGN KEY (poll_id) REFERENCES polls(id) ON DELETE SET NULL';
        } elseif (count($reference) !== 1 || $reference[0]['COLUMN_NAME'] !== 'poll_id'
            || $reference[0]['REFERENCED_TABLE_NAME'] !== 'polls' || $reference[0]['REFERENCED_COLUMN_NAME'] !== 'id'
            || !(bool)$reference[0]['local_reference'] || $reference[0]['DELETE_RULE'] !== 'SET NULL') {
            throw new RuntimeException('Unexpected fk_messages_poll definition.');
        }

        if ($changes !== []) {
            $connection->exec('ALTER TABLE messages ' . implode(', ', $changes));
        }
    }
}
