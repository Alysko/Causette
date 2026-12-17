<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Causette\Localization\Locale;
use Chat;
use Database;
use User;

require_once __DIR__ . '/MessageLinkPreviews.php';

final class ThreadReplies
{
    public const PAGE_SIZE = 40;
    public const MAX_LENGTH = 4096;

    public const MEMBER_ROOTS_SQL = 'FROM messages root
        JOIN chats c ON c.id = root.chat_id AND c.deleted_at IS NULL
        JOIN chat_members cm ON cm.chat_id = root.chat_id AND cm.user_id = ?
        JOIN users root_author ON root_author.id = root.user_id';

    public static function root(int $id, int $accountId, bool $lock = false): ?object
    {
        $preview = MessageLinkPreviews::supported() ? 'root.link_preview_data, root.user_id,' : '';
        $root = Database::query(
            "SELECT root.id, root.chat_id, root.content, root.created_at, root.bot_name, $preview
                    root_author.username, root_author.email, root_author.user_number, root_author.avatar_filename,
                    c.type, c.chat_number, c.created_by, cm.is_muted, cm.role AS member_role "
                . self::MEMBER_ROOTS_SQL . ' WHERE root.id = ?' . ($lock ? ' FOR UPDATE' : ''),
            [$accountId, $id],
        )->fetch();
        return $root ?: null;
    }

    /**
     * @param non-empty-list<int> $rootIds
     * @return list<int>
     */
    public static function readableRootIds(int $accountId, array $rootIds): array
    {
        $placeholders = implode(', ', array_fill(0, count($rootIds), '?'));
        return array_map('intval', Database::query(
            'SELECT root.id ' . self::MEMBER_ROOTS_SQL . " WHERE root.id IN ($placeholders)",
            [$accountId, ...$rootIds],
        )->fetchAll(\PDO::FETCH_COLUMN));
    }

    public static function page(int $rootId, ?int $before, ?int $after, ?int $reply = null, ?callable $project = null): ?array
    {
        $cutoff = match (true) {
            $reply !== null => ' AND r.id <= ?',
            $after !== null => ' AND r.id > ?',
            $before !== null => ' AND r.id < ?',
            default => '',
        };
        $direction = $after !== null ? 'ASC' : 'DESC';
        $cursor = $reply ?? $after ?? $before;
        $limit = self::PAGE_SIZE + 1;
        $rows = Database::query(
            self::replySelect() . " WHERE r.root_id = ? AND r.deleted_at IS NULL$cutoff ORDER BY r.id $direction LIMIT $limit",
            $cursor === null ? [$rootId] : [$rootId, $cursor],
        )->fetchAll();
        if ($reply !== null && (int)($rows[0]->id ?? 0) !== $reply) {
            return null;
        }
        $hasExtra = count($rows) > self::PAGE_SIZE;
        if ($hasExtra) {
            array_pop($rows);
        }
        return ['replies' => array_map($project ?? self::project(...), $after !== null ? $rows : array_reverse($rows)),
            'has_older' => $after === null && $hasExtra];
    }

    /** @param list<int> $ids */
    public static function refresh(int $rootId, array $ids, callable $project): array
    {
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $rows = Database::query(
            self::replySelect() . " WHERE r.root_id = ? AND r.deleted_at IS NULL AND r.id IN ($placeholders)",
            [$rootId, ...$ids],
        )->fetchAll();
        return array_map($project, $rows);
    }

    public static function find(int $rootId, int $replyId): ?object
    {
        $row = Database::query(self::replySelect() . ' WHERE r.root_id = ? AND r.id = ?', [$rootId, $replyId])->fetch();
        return $row ?: null;
    }

    public static function lockReply(int $rootId, int $replyId): ?object
    {
        return Database::query('SELECT deleted_at FROM thread_replies WHERE root_id = ? AND id = ? FOR UPDATE',
            [$rootId, $replyId])->fetch() ?: null;
    }

    public static function pinned(int $rootId): ?object
    {
        return Database::query(self::replySelect() . '
            JOIN thread_reply_pins pin ON pin.root_id = r.root_id AND pin.reply_id = r.id
            WHERE pin.root_id = ? AND r.deleted_at IS NULL', [$rootId])->fetch() ?: null;
    }

    public static function pin(int $rootId, int $replyId): void
    {
        Database::query('INSERT INTO thread_reply_pins (root_id, reply_id) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE reply_id = ?', [$rootId, $replyId, $replyId]);
    }

    public static function unpin(int $rootId, int $replyId): void
    {
        Database::query('DELETE FROM thread_reply_pins WHERE root_id = ? AND reply_id = ?', [$rootId, $replyId]);
    }

    public static function hasAttachments(int $replyId): bool
    {
        return Database::query(
            "SELECT 1 FROM attachments WHERE thread_reply_id = ? AND status = 'submitted' AND deleted_at IS NULL
             AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP) LIMIT 1",
            [$replyId],
        )->fetchColumn() !== false;
    }

    public static function edit(object $reply, string $content): void
    {
        if ($content === $reply->content) {
            return;
        }
        Database::query(
            'UPDATE thread_replies SET content = ?, edited_at = NOW(), original_content_digest = ? WHERE id = ?',
            [$content, $reply->original_content_digest ?? hash('sha256', $reply->content), (int)$reply->id],
        );
    }

    public static function delete(int $replyId): void
    {
        // Keep the send key so a delayed retry cannot recreate a deleted reply.
        $clearPreview = MessageLinkPreviews::supported() ? ', link_preview_data = NULL' : '';
        Database::query(
            "UPDATE thread_replies SET content = '', deleted_at = NOW(), original_content_digest = NULL$clearPreview WHERE id = ?",
            [$replyId],
        );
        Database::query('DELETE FROM thread_reply_pins WHERE reply_id = ?', [$replyId]);
    }

    /** @param list<object> $messages */
    public static function attachCounts(array $messages): void
    {
        if ($messages === []) {
            return;
        }
        $ids = array_column($messages, 'id');
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $counts = Database::query("SELECT root_id, COUNT(*) FROM thread_replies WHERE root_id IN ($placeholders) AND deleted_at IS NULL GROUP BY root_id", $ids)
            ->fetchAll(\PDO::FETCH_KEY_PAIR);
        foreach ($messages as $message) {
            $message->thread_replies = (int)($counts[$message->id] ?? 0);
        }
    }

    /** @param list<object> $messages */
    public static function attachSummaries(array $messages, int $viewerId): void
    {
        if ($messages === []) {
            return;
        }
        $ids = array_column($messages, 'id');
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $rows = Database::query(
            "SELECT root.id, COUNT(CASE WHEN r.deleted_at IS NULL THEN r.id END) AS reply_count,
                c.type = 'group' AND (root.user_id = cm.user_id OR MAX(r.user_id = cm.user_id) = 1)
                AND COALESCE(MAX(CASE WHEN r.deleted_at IS NULL AND r.user_id <> cm.user_id THEN r.id END), 0)
                    > COALESCE(rs.last_read_reply_id, 0) AS has_unread " . self::MEMBER_ROOTS_SQL . "
                LEFT JOIN thread_replies r ON r.root_id = root.id
                LEFT JOIN thread_read_states rs ON rs.root_id = root.id AND rs.user_id = cm.user_id
                WHERE root.id IN ($placeholders)
                GROUP BY root.id, root.user_id, c.type, cm.user_id, rs.last_read_reply_id",
            [$viewerId, ...$ids],
        )->fetchAll(\PDO::FETCH_OBJ | \PDO::FETCH_UNIQUE);
        foreach ($messages as $message) {
            $summary = $rows[$message->id] ?? null;
            $message->thread_replies = (int)($summary->reply_count ?? 0);
            $message->thread_unread = (bool)($summary->has_unread ?? false);
        }
    }

    public static function markRead(int $rootId, int $viewerId, int $through): void
    {
        // Keep the cursor if an acknowledged reply is later removed, and accept only IDs from this thread.
        Database::query(
            'INSERT INTO thread_read_states (root_id, user_id, last_read_reply_id)
             SELECT root.id, cm.user_id, r.id ' . self::MEMBER_ROOTS_SQL . "
             JOIN thread_replies r ON r.root_id = root.id AND r.id = ? AND r.deleted_at IS NULL
             WHERE root.id = ? AND c.type = 'group'
             ON DUPLICATE KEY UPDATE last_read_reply_id = GREATEST(last_read_reply_id, ?)",
            [$viewerId, $through, $rootId, $through],
        );
    }

    /** @return array|null|false A stored reply, null for a conflicting key, or false for an unavailable quote. */
    public static function reply(int $rootId, int $accountId, string $key, string $content, ?int $quotedReplyId = null): array|null|false
    {
        $select = self::replySelect() . ' WHERE r.root_id = ? AND r.user_id = ? AND r.client_key = ?';
        $parameters = [$rootId, $accountId, $key];
        $row = Database::query($select, $parameters)->fetch();
        if ($row) {
            $matches = $row->original_content_digest !== null
                ? hash_equals($row->original_content_digest, hash('sha256', $content))
                : $row->content === $content;
            $storedQuote = $row->quoted_reply_id === null ? null : (int)$row->quoted_reply_id;
            return $row->deleted_at === null && $matches && $storedQuote === $quotedReplyId
                ? ['reply' => self::project($row), 'created' => false] : null;
        }
        if ($quotedReplyId !== null) {
            $quote = self::lockReply($rootId, $quotedReplyId);
            if ($quote === null || $quote->deleted_at !== null) {
                return false;
            }
        }
        Database::query('INSERT INTO thread_replies (root_id, user_id, client_key, content, quoted_reply_id) VALUES (?, ?, ?, ?, ?)',
            [...$parameters, $content, $quotedReplyId]);
        return ['reply' => self::project(Database::query($select, $parameters)->fetch()), 'created' => true];
    }

    public static function following(int $rootId, int $accountId): bool
    {
        return Database::query('SELECT 1 FROM thread_followers WHERE root_id = ? AND user_id = ?', [$rootId, $accountId])->fetchColumn() !== false;
    }

    public static function followedPage(int $accountId, ?int $before): array
    {
        $pageSize = 20;
        $limit = $pageSize + 1;
        $cursor = $before === null ? '' : ' WHERE tf.root_id < ?';
        $parameters = [$accountId];
        if ($before !== null) {
            $parameters[] = $before;
        }

        $rows = Database::query(
            'SELECT root.id, root.content, root.created_at, root.bot_name, root_author.username, root_author.email,
                    c.chat_number, c.title, c.type,
                    CASE WHEN c.type = \'group\' THEN NULL ELSE (
                        SELECT peer.username
                        FROM chat_members other_member JOIN users peer ON peer.id = other_member.user_id
                        WHERE other_member.chat_id = c.id AND other_member.user_id <> cm.user_id
                        ORDER BY other_member.joined_at, other_member.user_id LIMIT 1
                    ) END AS peer_name '
                . self::MEMBER_ROOTS_SQL
                . " JOIN thread_followers tf ON tf.root_id = root.id AND tf.user_id = cm.user_id
                    $cursor ORDER BY tf.root_id DESC LIMIT $limit",
            $parameters,
        )->fetchAll();

        $hasOlder = count($rows) > $pageSize;
        if ($hasOlder) {
            array_pop($rows);
        }
        $locale = Locale::current();
        $threads = [];
        foreach ($rows as $row) {
            $root = self::project($row);
            $number = User::formatUserNumber($row->chat_number);
            $chat = Chat::isGroupType($row->type)
                ? (trim((string)$row->title) ?: $locale->text('ui.group_unnamed'))
                : (trim((string)$row->peer_name) ?: $locale->text('ui.personal_chat_number', ['number' => $number]));
            $preview = preg_replace('/@\[(\d{16})\|([a-z][a-z0-9]{3,31})\]/i', '@$2', $root['content']);
            $threads[] = [
                'id' => $root['id'],
                'author' => $root['author'],
                'preview' => mb_strimwidth(trim($preview), 0, 200, '…', 'UTF-8'),
                'createdAt' => $root['created_at'],
                'chat' => $chat,
                'path' => '/c/' . rawurlencode($number) . '?thread=' . $root['id'],
            ];
        }
        return [
            'threads' => $threads,
            'olderCursor' => $hasOlder ? $threads[array_key_last($threads)]['id'] : null,
        ];
    }

    public static function follow(int $rootId, int $accountId, bool $following): void
    {
        $sql = $following
            ? 'INSERT INTO thread_followers (root_id, user_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE user_id = user_id'
            : 'DELETE FROM thread_followers WHERE root_id = ? AND user_id = ?';
        Database::query($sql, [$rootId, $accountId]);
    }

    /** @return list<int> */
    public static function followers(int $rootId, int $author): array
    {
        return array_map('intval', Database::query('SELECT tf.user_id FROM thread_followers tf
            JOIN messages m ON m.id = tf.root_id JOIN chats c ON c.id = m.chat_id
            JOIN chat_members cm ON cm.chat_id = m.chat_id AND cm.user_id = tf.user_id
            JOIN users follower ON follower.id = tf.user_id AND follower.is_banned = 0
            WHERE tf.root_id = ? AND tf.user_id <> ? AND c.deleted_at IS NULL', [$rootId, $author])->fetchAll(\PDO::FETCH_COLUMN));
    }

    public static function project(object $row): array
    {
        return [
            'id' => (int)$row->id,
            'author' => !empty($row->bot_name) ? (string)$row->bot_name : User::decorateDeletedRetainedUsername($row->username, $row->email),
            'content' => (string)$row->content,
            'created_at' => (string)$row->created_at,
        ];
    }

    public static function authorProfile(object $row): array
    {
        $number = (string)($row->user_number ?? '');
        $hasProfile = empty($row->bot_name) && !User::isDeletedRetainedEmail($row->email)
            && preg_match('/\A[0-9]{16}\z/', $number) === 1;
        return [
            'user_number' => $hasProfile ? $number : null,
            'avatar_url' => $hasProfile ? User::avatarUrl($row) : null,
        ];
    }

    public static function quote(object $row): ?array
    {
        if ($row->quote_id === null) {
            return null;
        }
        return [
            'id' => (int)$row->quote_id,
            'author' => User::decorateDeletedRetainedUsername($row->quote_username, $row->quote_email),
            'content' => (string)$row->quote_content,
        ];
    }

    private static function replySelect(): string
    {
        $preview = MessageLinkPreviews::supported() ? 'r.link_preview_data,' : '';
        return "SELECT r.id, r.user_id, r.content, r.created_at, r.edited_at, r.deleted_at, r.original_content_digest, $preview
                       r.quoted_reply_id, u.username, u.email, u.user_number, u.avatar_filename,
                       q.id AS quote_id, q.content AS quote_content, qu.username AS quote_username, qu.email AS quote_email
                FROM thread_replies r JOIN users u ON u.id = r.user_id
                LEFT JOIN thread_replies q ON q.id = r.quoted_reply_id AND q.root_id = r.root_id AND q.deleted_at IS NULL
                LEFT JOIN users qu ON qu.id = q.user_id";
    }
}
