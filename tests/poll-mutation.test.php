<?php

declare(strict_types=1);

$app = __DIR__ . '/../public_html/app';
require_once "$app/core/Controller.php";
require_once "$app/controllers/ChatController.php";

final class Database
{
    public static PDO $connection;

    public static function getInstance(): PDO
    {
        return self::$connection;
    }

    public static function query(string $sql, array $parameters = []): PDOStatement
    {
        if (str_contains($sql, 'INFORMATION_SCHEMA')) {
            return self::$connection->query('SELECT 1');
        }
        // The in-memory fixture verifies the transaction outcome, independently of InnoDB locking.
        $statement = self::$connection->prepare(str_replace(' FOR UPDATE', '', $sql));
        $statement->execute($parameters);
        return $statement;
    }
}

final class Auth
{
    public static function user(): object
    {
        return (object) ['id' => 1, 'username' => 'moderator', 'role' => 'admin'];
    }

    public static function requireAuth(): object
    {
        return self::user();
    }

    public static function csrfValidate(): void {}
}

final class Chat
{
    public static function supportsPolls(): bool { return true; }
    public static function supportsSoftDelete(): bool { return true; }
    public static function isSoftDeleted(object $chat): bool { return !empty($chat->deleted_at); }
    public static function isGroupType(string $type): bool { return $type === 'group'; }
    public static function cleanupExpiredPollsForChat(int $chatId): void {}
    public static function getActivePollForChat(int $chatId, int $userId): ?object { return null; }
}

final class PollMutationResponse extends RuntimeException {}

final class PollMutationController extends ChatController
{
    protected function json($data, $status = 200): never
    {
        throw new PollMutationResponse('', $status);
    }
}

function expectPollMutation(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function pollMutationResponse(callable $action): int
{
    try {
        $action();
    } catch (PollMutationResponse $response) {
        return $response->getCode();
    }
    throw new RuntimeException('The action did not respond.');
}

$db = Pdo\Sqlite::connect('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
Database::$connection = $db;
$db->createFunction('NOW', static fn(): string => '2026-01-01 10:00:00', 0);
$db->createFunction('LEAST', min(...), 2);
$db->exec(<<<'SQL'
    CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT, is_banned INTEGER);
    INSERT INTO users VALUES (1, 'admin', 0);
    CREATE TABLE chats (id INTEGER PRIMARY KEY, type TEXT, created_by INTEGER, deleted_at TEXT);
    INSERT INTO chats VALUES (1, 'group', 1, NULL);
    CREATE TABLE chat_members (id INTEGER PRIMARY KEY, chat_id INTEGER, user_id INTEGER);
    INSERT INTO chat_members VALUES (1, 1, 1);
    CREATE TABLE polls (id INTEGER PRIMARY KEY, chat_id INTEGER, creator_user_id INTEGER,
        question TEXT, status TEXT, expires_at TEXT, expired_at TEXT);
    INSERT INTO polls VALUES (1, 1, 1, 'Lunch?', 'active', '2026-01-01 11:00:00', NULL);
    CREATE TABLE poll_options (id INTEGER PRIMARY KEY, poll_id INTEGER, option_text TEXT, sort_order INTEGER);
    INSERT INTO poll_options VALUES (1, 1, 'Pasta', 1);
    CREATE TABLE poll_votes (id INTEGER PRIMARY KEY, poll_id INTEGER, poll_option_id INTEGER, user_id INTEGER);
    CREATE TABLE chat_system_events (id INTEGER PRIMARY KEY, chat_id INTEGER, event_type TEXT, content TEXT,
        CONSTRAINT fixture_outage CHECK (0));
    SQL);

$_POST = ['chat_id' => '1', 'poll_id' => '1', 'option_id' => '1'];
$route = new PollMutationController();
expectPollMutation(pollMutationResponse($route->voteGroupPoll(...)) === 200, 'A member can vote in an open poll.');
expectPollMutation(pollMutationResponse($route->expireGroupPoll(...)) === 500, 'An event write failure must report an error.');
expectPollMutation(!$db->inTransaction(), 'A failed closure must release the transaction.');
expectPollMutation($db->query('SELECT status FROM polls')->fetchColumn() === 'active',
    'An event write failure must leave the poll open for retry.');

$db->exec('DROP TABLE chat_system_events');
$db->exec('CREATE TABLE chat_system_events (chat_id INTEGER, event_type TEXT, content TEXT)');
expectPollMutation(pollMutationResponse($route->expireGroupPoll(...)) === 200, 'The moderator can retry the closure.');
expectPollMutation(pollMutationResponse($route->expireGroupPoll(...)) === 200, 'Closing a poll twice is idempotent.');
expectPollMutation($db->query('SELECT status FROM polls')->fetchColumn() === 'expired', 'Closure must update the poll.');
$events = $db->query('SELECT content FROM chat_system_events')->fetchAll(PDO::FETCH_COLUMN);
expectPollMutation(count($events) === 1 && str_contains($events[0], 'Pasta') && str_contains($events[0], '1 vote'),
    'Closure must store one notice with the final vote count.');
echo "Poll mutation transaction checks passed.\n";
