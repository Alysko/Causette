<?php

declare(strict_types=1);

namespace Causette\Messaging;

use Database;
use Setting;
use Throwable;

require_once __DIR__ . '/LinkPreview.php';

final class MessageLinkPreviews
{
    public static function supported(): bool
    {
        return defined('CAUSETTE_LINK_PREVIEWS_SCHEMA') && CAUSETTE_LINK_PREVIEWS_SCHEMA;
    }

    public static function show(object $row): ?array
    {
        $stored = $row->link_preview_data ?? null;
        if (!is_string($stored) || $stored === '' || !empty($row->deleted_at)) {
            return null;
        }
        $preview = json_decode($stored, true);
        if (!is_array($preview) || !is_string($preview['url'] ?? null) || !is_string($preview['title'] ?? null)
            || !is_string($preview['description'] ?? null) || $preview['url'] !== LinkPreview::target((string)$row->content)) {
            return null;
        }
        $youtube = is_string($preview['youtube'] ?? null) && preg_match('/\A[A-Za-z0-9_-]{11}\z/', $preview['youtube'])
            ? $preview['youtube'] : null;
        $title = $preview['title'];
        $description = $preview['description'];
        if ($youtube !== null && in_array(strtolower(trim($title)), [
            'youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be', 'before you continue to youtube',
        ], true)) {
            $title = $description = '';
        }
        return [
            'url' => $preview['url'],
            'title' => $title,
            'description' => $description,
            'image' => is_string($preview['image'] ?? null) ? $preview['image'] : null,
            'youtube' => $youtube,
        ];
    }

    public static function attach(array $messages): void
    {
        foreach ($messages as $message) {
            $preview = self::show($message);
            if ($preview !== null) {
                $message->link_preview = $preview;
            }
            unset($message->link_preview_data);
        }
    }

    public static function populate(int $id, int $authorId, string $content, bool $reply = false): void
    {
        if (!self::supported()) {
            return;
        }
        $table = $reply ? 'thread_replies' : 'messages';
        $live = $reply ? ' AND deleted_at IS NULL' : '';
        $where = "WHERE id = ? AND user_id = ? AND BINARY content = ?$live";
        $parameters = [$id, $authorId, $content];
        try {
            $row = Database::query("SELECT content, link_preview_data FROM $table $where", $parameters)->fetch();
            if (!$row || $row->link_preview_data === '') {
                return;
            }
            $current = self::show($row);
            $refreshVideo = $current !== null && $current['youtube'] !== null && $current['title'] === '';
            if ($current !== null && !$refreshVideo) {
                return;
            }
            if ($current === null && $row->link_preview_data !== null) {
                Database::query("UPDATE $table SET link_preview_data = NULL $where AND BINARY link_preview_data = ?",
                    [...$parameters, $row->link_preview_data]);
            }
            $url = LinkPreview::target($content);
            if ($url === null || Setting::get('link_previews_enabled') === '0' || !self::takeBudget($authorId)) {
                return;
            }
            $preview = LinkPreview::generate($url);
            if ($preview !== null && (!$refreshVideo || $preview['title'] !== '')) {
                // Publication, later edits and removal can each finish while the fetch is in progress.
                $encoded = json_encode($preview, JSON_THROW_ON_ERROR);
                if ($refreshVideo) {
                    Database::query("UPDATE $table SET link_preview_data = ? $where AND BINARY link_preview_data = ?",
                        [$encoded, ...$parameters, $row->link_preview_data]);
                } else {
                    Database::query("UPDATE $table SET link_preview_data = ? $where AND link_preview_data IS NULL",
                        [$encoded, ...$parameters]);
                }
            }
        } catch (Throwable) {
            // External content is optional once the message has been stored.
        }
    }

    public static function dismiss(int $messageId, ?int $replyId, int $authorId): bool
    {
        if (!self::supported()) {
            return false;
        }
        if ($replyId === null) {
            $table = 'messages';
            $chat = 'c.id = p.chat_id';
            $scope = 'p.id = ?';
            $ids = [$messageId];
        } else {
            $table = 'thread_replies';
            $chat = 'c.id = (SELECT m.chat_id FROM messages m WHERE m.id = p.root_id)';
            $scope = 'p.root_id = ? AND p.id = ? AND p.deleted_at IS NULL';
            $ids = [$messageId, $replyId];
        }
        $where = "WHERE $scope AND p.user_id = ? AND EXISTS (
            SELECT 1 FROM chats c JOIN chat_members cm ON cm.chat_id = c.id
            WHERE $chat AND cm.user_id = p.user_id AND c.deleted_at IS NULL
        )";
        $parameters = [...$ids, $authorId];
        // The empty value survives a later edit or an in-flight metadata fetch.
        return Database::query("UPDATE $table AS p SET link_preview_data = '' $where", $parameters)->rowCount() > 0
            || Database::query("SELECT 1 FROM $table AS p $where AND p.link_preview_data = ''", $parameters)->fetchColumn() !== false;
    }

    private static function takeBudget(int $authorId): bool
    {
        $minute = gmdate('Y-m-d H:i:00');
        $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
        $global = gmdate('Y-m-d H:i:s', intdiv(time(), 10) * 10);
        foreach ([[$minute, '', $authorId, 6], [$minute, $ip, 0, 12], [$global, '', 0, 6]] as [$bucket, $address, $account, $limit]) {
            $keys = [$bucket, $address, $account];
            Database::query(
                "INSERT INTO api_rate_limits (bucket_start, ip_address, user_id, route_key, method, request_count)
                 VALUES (?, ?, ?, '/internal/link-preview', 'GET', 1)
                 ON DUPLICATE KEY UPDATE request_count = LEAST(request_count + 1, ?)",
                [...$keys, $limit + 1],
            );
            $count = (int)Database::query(
                "SELECT request_count FROM api_rate_limits WHERE bucket_start = ? AND ip_address = ? AND user_id = ?
                 AND route_key = '/internal/link-preview' AND method = 'GET'",
                $keys,
            )->fetchColumn();
            if ($count < 1 || $count > $limit) {
                return false;
            }
        }
        return true;
    }
}
