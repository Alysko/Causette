<?php

declare(strict_types=1);

require_once __DIR__ . '/../public_html/app/core/Controller.php';
require_once __DIR__ . '/../public_html/app/core/Model.php';
require_once __DIR__ . '/../public_html/app/models/Message.php';
require_once __DIR__ . '/../public_html/app/models/User.php';
require_once __DIR__ . '/../public_html/app/controllers/ApiController.php';

define('CAUSETTE_LINK_PREVIEWS_SCHEMA', true);

if (!function_exists('mb_strlen')) {
    // The fixture uses ASCII search text. The installer requires mbstring on the host.
    function mb_strlen(string $text): int
    {
        if (preg_match('/[^\x00-\x7f]/', $text)) {
            throw new LogicException('Install mbstring to test non-ASCII search text');
        }

        return strlen($text);
    }
}

final class Auth
{
    public static int $viewer = 2;

    public static function requireAuth(): void {}

    public static function csrfValidate(): void {}

    public static function user(): object
    {
        return (object) ['id' => self::$viewer, 'role' => 'user'];
    }
}

final class Chat
{
    public static function supportsSoftDelete(): bool { return false; }

    public static function supportsPolls(): bool { return false; }

    public static function isGroupType(?string $type): bool { return $type === 'group'; }

    public static function normalizeType(?string $type): string { return $type ?? 'personal'; }
}

final class Setting
{
    public static function get(string $key): ?string
    {
        return $key === 'pinned_message_chat_8' ? '50' : null;
    }

    public static function set(string $key, string $value): void
    {
        if ($key !== 'pinned_message_chat_8' || $value !== '50') {
            throw new LogicException('Unexpected change to fixture settings');
        }
    }
}

final class Attachment
{
    public static function cleanupExpiredForChat(int $chatId): void {}

    public static function attachSubmittedToMessages(array &$messages): void
    {
        if ($messages !== []) {
            $messages[0]->attachments = [(object) ['id' => 7, 'url' => '/attachment/fixture.png']];
        }
    }
}

final class FixtureRows
{
    public function __construct(private readonly mixed $data) {}

    public function fetch(): mixed { return $this->data; }

    public function fetchAll(?int $mode = null): array { return $this->data; }

    public function fetchColumn(): mixed { return $this->data; }
}

final class Database
{
    public static string $messageContent = 'Fixture text';
    public static ?string $previewData = null;
    public static string $visibility = 'public';
    public static array $typing = [];
    public static bool $threadUnread = true;
    public static bool $ordinaryTimelineRows = true;
    public static int $timelineRowCount = 1;
    public static ?PDO $quoteHistory = null;
    public static int $quoteRowsRead = 0;
    public static int $quoteQueries = 0;

    public static function query(string $sql, array $bindings = []): FixtureRows
    {
        if (str_starts_with($sql, 'SELECT DISTINCT quoted_message_id') && self::$quoteHistory !== null) {
            self::$quoteQueries++;
            $statement = self::$quoteHistory->prepare($sql);
            $statement->execute($bindings);
            $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
            self::$quoteRowsRead += count($ids);
            return new FixtureRows($ids);
        }
        $row = (object) [
            'id' => 50, 'chat_id' => 8, 'user_id' => 9, 'content' => self::$messageContent,
            'created_at' => '2026-01-01 00:00:00', 'quoted_content' => 'Earlier message',
            'quoted_username' => 'earlier', 'username' => 'formeruser', 'user_number' => '1111222233334444',
            'user_email' => 'deleted-retained-9@prologue.local.invalid',
            'internal_fixture_note' => 'Internal fixture value',
        ];
        if (str_contains($sql, 'm.link_preview_data')) {
            $row->link_preview_data = self::$previewData;
        }
        return new FixtureRows(match (true) {
            str_contains($sql, 'INFORMATION_SCHEMA') => (int)(str_contains($sql, "'non_member_visibility'") || str_contains($sql, "'chat_system_events'")),
            str_starts_with($sql, 'SELECT id, type, non_member_visibility') =>
                (object) ['id' => 8, 'type' => 'group', 'non_member_visibility' => self::$visibility],
            str_starts_with($sql, 'SELECT id, type, created_by') =>
                (object) ['id' => 8, 'type' => 'group', 'created_by' => 2],
            str_starts_with($sql, 'SELECT id FROM chat_members') => Auth::$viewer === 2 ? (object) ['id' => 1] : false,
            str_starts_with($sql, 'SELECT id FROM messages WHERE') => (object) ['id' => (int)$bindings[0]],
            str_contains($sql, 'WHERE m.id = ? AND m.chat_id = ?') => $row,
            str_contains($sql, 'FROM messages m') && str_contains($sql, 'AS sender_username') => [(object) [
                'message_id' => 50, 'content' => 'Fixture text', 'sender_username' => 'formeruser',
                'sender_email' => 'deleted-retained-9@prologue.local.invalid', 'sender_user_number' => '1111222233334444',
                'chat_number' => '0000111122223333', 'chat_type' => 'group', 'chat_custom_title' => 'Fixture group',
                'internal_fixture_note' => 'Internal fixture value',
            ]],
            str_starts_with($sql, 'SELECT SUM(total)') && str_contains($sql, 'FROM messages m') => 1,
            str_starts_with($sql, 'SELECT c.id,') => [(object) [
                'id' => 8, 'type' => 'group', 'chat_number' => '0000111122223333', 'custom_title' => 'Fixture group',
                'last_message' => 'Fixture text', 'last_message_sender_username' => 'formeruser',
                'created_at' => '2026-01-01 09:00:00', 'last_message_at' => '2026-01-02 09:00:00',
                'last_thread_reply_at' => '2026-01-03 09:00:00',
                'last_message_sender_email' => 'deleted-retained-9@prologue.local.invalid',
                'internal_fixture_note' => 'Internal fixture value',
            ]],
            str_contains($sql, 'ORDER BY m.created_at DESC, m.id DESC') => self::timelineRows($row),
            str_contains($sql, 'FROM chat_system_events') => [(object) [
                'id' => 99, 'chat_id' => 8, 'content' => 'Fixture system event', 'event_type' => 'renamed',
                'created_at' => '2026-01-02 00:00:00', 'is_system_event' => 1, 'internal_fixture_note' => 'Internal fixture value',
            ]],
            str_contains($sql, 'FROM chat_typing_status') => self::$typing,
            str_contains($sql, 'AS has_unread') => [50 => (object) ['reply_count' => 3, 'has_unread' => (int) self::$threadUnread]],
            str_contains($sql, 'FROM message_reactions') || str_contains($sql, 'FROM thread_replies') || str_contains($sql, 'SELECT DISTINCT quoted_message_id')
                || str_contains($sql, 'FROM friend_favorites') => [],
            str_starts_with($sql, 'SELECT cp.id') => ($bindings[0] ?? null) === 9,
            str_starts_with($sql, 'SELECT DISTINCT cp.user_id') => in_array(9, $bindings, true) ? [9] : [],
            str_contains($sql, 'JOIN call_participants') || str_contains($sql, 'FROM call_participants') => false,
            default => throw new LogicException('Unexpected fixture database query'),
        });
    }

    private static function timelineRows(object $row): array
    {
        if (!self::$ordinaryTimelineRows) {
            return [];
        }
        $rows = [];
        for ($offset = self::$timelineRowCount - 1; $offset >= 0; $offset--) {
            $message = clone $row;
            $message->id += $offset;
            $rows[] = $message;
        }
        return $rows;
    }
}

final class CapturedMessageResponse extends RuntimeException
{
    public function __construct(public readonly array $data, int $status)
    {
        parent::__construct('', $status);
    }
}

final class FixtureApiController extends ApiController
{
    protected function json($data, $status = 200): never
    {
        throw new CapturedMessageResponse($data, $status);
    }
}

function expectMessageResponse(bool $condition, string $message): void
{
    if (!$condition) {
        throw new LogicException($message);
    }
}

$controller = new FixtureApiController();
$_GET = ['q' => 'Fixture'];
$cases = [
    'member history' => [2, static fn() => $controller->getMessages(['chat_id' => 8]), 'messages', 'content'],
    'public reader history' => [3, static fn() => $controller->getMessages(['chat_id' => 8]), 'messages', 'content'],
    'pin response' => [2, static fn() => $controller->pinMessage(), 'pinned_message', 'content'],
    'pin replacement confirmation' => [2, static fn() => $controller->pinMessage(), 'pinned_message', 'content', 409, '51'],
    'message search' => [2, static fn() => $controller->searchMessages(), 'messages', 'content'],
    'conversation preview' => [2, static fn() => $controller->getChats(), 'chats', 'last_message'],
    'French conversation preview' => [2, static fn() => $controller->getChats(), 'chats', 'last_message', 200, '50', 'fr'],
];

$failures = 0;
foreach ($cases as $name => $case) {
    [$viewer, $request, $responseKey, $contentKey] = $case;
    $expectedStatus = $case[4] ?? 200;
    $language = $case[6] ?? 'en';
    \Causette\Localization\Locale::initializeForAccount($language, 'en');
    $_POST = ['chat_id' => '8', 'message_id' => $case[5] ?? '50'];
    Auth::$viewer = $viewer;
    try {
        try {
            $request();
            throw new LogicException('No response captured');
        } catch (CapturedMessageResponse $response) {
            $data = $response->data[$responseKey] ?? null;
            $row = is_array($data) ? $data[0] ?? null : $data;
            expectMessageResponse($response->getCode() === $expectedStatus && ($row->$contentKey ?? null) === 'Fixture text', 'Expected the authorized content');
            $displayName = $row->username ?? $row->sender_username ?? $row->last_message_sender_username ?? null;
            $expectedName = $language === 'fr' ? 'formeruser (compte supprimé)' : 'formeruser (deleted user)';
            expectMessageResponse($displayName === $expectedName, 'Retained identities must be labeled in the viewer language');
            if (str_ends_with($name, 'history')) {
                expectMessageResponse($row->quoted_content === 'Earlier message' && $row->attachments[0]->url === '/attachment/fixture.png'
                    && ($data[1]->is_system_event ?? 0) === 1, 'Quotes, attachments and system events must still render');
                expectMessageResponse(($response->data['can_send_message'] ?? null) === ($viewer === 2), 'A public reader must remain read-only');
                expectMessageResponse($row->effective_status === 'busy', 'Message presence must be read for the author, not the message ID');
                expectMessageResponse($viewer === 2 ? $row->thread_unread === true && $row->thread_replies === 3
                    : !property_exists($row, 'thread_unread') && !property_exists($row, 'thread_replies'),
                    'Thread metadata is part of the member timeline only.');
            }
            if ($expectedStatus === 409) {
                expectMessageResponse(($response->data['requires_confirm'] ?? false) === true, 'Replacing a pin must still require confirmation');
            }
            if ($responseKey === 'chats') {
                expectMessageResponse(($row->last_activity_at ?? null) === '2026-01-03 09:00:00'
                    && $row->last_message_at === '2026-01-02 09:00:00',
                    'A newer reply in a thread moves the conversation without replacing its message preview.');
            }
            $json = json_encode($response->data, JSON_THROW_ON_ERROR);
            expectMessageResponse(!str_contains($json, 'internal_fixture_note'), 'The response must select its own public fields');
            expectMessageResponse(!str_contains($json, 'user_email') && !str_contains($json, 'sender_email')
                && !str_contains($json, 'deleted-retained-9@'), 'The response must omit private author fields');
        }
        echo $name . ": passed\n";
    } catch (Throwable $failure) {
        $failures++;
        fwrite(STDERR, $name . ': ' . $failure->getMessage() . "\n");
    }
}

try {
    $summary = \Causette\Http\ChatResponse::messages([
        (object) ['id' => 50, 'thread_replies' => 3, 'thread_unread' => true],
        (object) ['id' => 51, 'thread_replies' => 2, 'thread_unread' => false],
    ]);
    expectMessageResponse($summary[0]->thread_replies === 3 && ($summary[0]->thread_unread ?? null) === true
        && ($summary[1]->thread_unread ?? null) === false, 'The browser timeline carries each viewer’s thread unread state.');
    $history = static function () use ($controller): CapturedMessageResponse {
        try {
            $controller->getMessages(['chat_id' => 8]);
            throw new LogicException('No conversation response captured');
        } catch (CapturedMessageResponse $response) {
            return $response;
        }
    };
    Auth::$viewer = 2;
    Database::$messageContent = 'https://news.example.org/article';
    Database::$previewData = json_encode([
        'url' => Database::$messageContent, 'title' => 'Article', 'description' => 'Summary',
        'image' => null, 'youtube' => null,
    ], JSON_THROW_ON_ERROR);
    $withPreview = $history()->data;
    expectMessageResponse(($withPreview['messages'][0]->link_preview['title'] ?? null) === 'Article'
        && !property_exists($withPreview['messages'][0], 'link_preview_data'),
        'The live timeline must project the link preview.');
    Database::$previewData = '';
    $withoutPreview = $history()->data;
    expectMessageResponse(!isset($withoutPreview['messages'][0]->link_preview)
        && $withPreview['timeline_revision'] !== $withoutPreview['timeline_revision'],
        'Removing a link preview must invalidate the live conversation timeline.');
    Database::$messageContent = 'Fixture text';
    Database::$previewData = null;
    $original = $history()->data;
    $revision = $original['timeline_revision'] ?? '';
    expectMessageResponse(is_string($revision) && preg_match('/\A[a-f0-9]{64}\z/', $revision) === 1,
        'A full message response must provide a timeline revision.');
    $_SERVER['HTTP_X_CAUSETTE_TIMELINE'] = $revision;
    Database::$typing = [(object) ['id' => 3, 'username' => 'Lina', 'avatar_filename' => null]];
    $unchanged = $history()->data;
    expectMessageResponse(!array_key_exists('messages', $unchanged) && $unchanged['timeline_revision'] === $revision
        && $unchanged['typing_users'][0]->username === 'Lina' && $unchanged['can_send_message'] === true,
        'An unchanged timeline must omit message bytes while keeping live metadata.');

    Database::$threadUnread = false;
    $read = $history()->data;
    expectMessageResponse(($read['messages'][0]->thread_unread ?? null) === false && $read['timeline_revision'] !== $revision,
        'Reading a thread must invalidate the timeline revision without editing the root message.');

    Database::$messageContent = 'Changed text';
    $updated = $history()->data;
    expectMessageResponse(($updated['messages'][0]->content ?? '') === 'Changed text' && $updated['timeline_revision'] !== $revision,
        'A replaced message must invalidate the timeline revision even when its ID and date match.');
    Database::$visibility = 'private';
    Auth::$viewer = 3;
    expectMessageResponse($history()->getCode() === 403, 'A timeline revision must not give access to a private conversation.');
    echo "Conditional message history: passed\n";
} catch (Throwable $failure) {
    $failures++;
    fwrite(STDERR, 'Conditional message history: ' . $failure->getMessage() . "\n");
}

try {
    $connection = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connection->exec('CREATE TABLE messages (chat_id INTEGER NOT NULL, quoted_message_id INTEGER NOT NULL)');
    $connection->exec('CREATE INDEX quote_history ON messages (chat_id, quoted_message_id)');
    $connection->exec('WITH RECURSIVE history(id) AS (SELECT 1 UNION ALL SELECT id + 1 FROM history WHERE id < 50000)
        INSERT INTO messages SELECT 8, id FROM history');
    $connection->exec('INSERT INTO messages VALUES (8, 50), (9, 50)');
    Database::$quoteHistory = $connection;
    Database::$visibility = 'public';
    Auth::$viewer = 2;
    unset($_SERVER['HTTP_X_CAUSETTE_TIMELINE']);

    memory_reset_peak_usage();
    $before = memory_get_usage();
    $page = $history()->data;
    $peakDelta = memory_get_peak_usage() - $before;
    expectMessageResponse($page['messages'][0]->is_quoted === true && $page['messages'][0]->has_attachments === true,
        'Quotes from outside the visible page and its attachments must still be flagged.');
    echo "Timeline quote lookup rows: " . Database::$quoteRowsRead . "; peak PHP allocation: +$peakDelta bytes\n";
    expectMessageResponse(Database::$quoteRowsRead === 1, 'The timeline must only retrieve quote IDs for visible messages.');

    $connection->exec('DELETE FROM messages WHERE chat_id = 8 AND quoted_message_id = 50');
    $page = $history()->data;
    expectMessageResponse($page['messages'][0]->is_quoted === false,
        'References from a different conversation must leave the message unquoted here.');

    Database::$ordinaryTimelineRows = false;
    $queriesBefore = Database::$quoteQueries;
    $eventsOnly = $history()->data['messages'];
    expectMessageResponse(count($eventsOnly) === 1 && (int) $eventsOnly[0]->is_system_event === 1
        && !property_exists($eventsOnly[0], 'is_quoted') && Database::$quoteQueries === $queriesBefore,
        'An event-only timeline must retain its event and skip the quote lookup.');
    echo "Timeline quote lookup: passed\n";
} catch (Throwable $failure) {
    $failures++;
    fwrite(STDERR, 'Timeline quote lookup: ' . $failure->getMessage() . "\n");
}

try {
    Database::$quoteHistory = null;
    Database::$ordinaryTimelineRows = true;
    foreach ([40 => 20, 200 => 640] as $rowCount => $repeats) {
        Database::$timelineRowCount = $rowCount;
        Database::$messageContent = str_repeat("Causette ☕ /\n", $repeats) . "\xC3";
        $times = [];
        for ($run = 0; $run < 7; $run++) {
            unset($page);
            memory_reset_peak_usage();
            $baseline = memory_get_usage();
            $started = hrtime(true);
            $page = $history()->data;
            $times[] = (hrtime(true) - $started) / 1e6;
            $peakDelta = memory_get_peak_usage() - $baseline;
        }
        sort($times);
        $serialized = json_encode($page['messages'], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        expectMessageResponse($page['timeline_revision'] === hash('sha256', $serialized),
            'The timeline revision must match the complete JSON digest, including Unicode and malformed inputs.');
        printf("Timeline revision (%d rows): %d serialized bytes, peak PHP allocation +%d bytes, median %.3f ms\n",
            $rowCount, strlen($serialized), $peakDelta, $times[3]);
        if ($rowCount === 200) {
            expectMessageResponse($peakDelta < strlen($serialized), 'Timeline revision allocates a complete JSON copy.');
        }
    }
} catch (Throwable $failure) {
    $failures++;
    fwrite(STDERR, 'Timeline revision memory: ' . $failure->getMessage() . "\n");
}

exit($failures === 0 ? 0 : 1);
