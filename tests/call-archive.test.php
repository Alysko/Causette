<?php

declare(strict_types=1);

final class Database
{
    private static PDO $connection;

    public static function getInstance(): PDO
    {
        return self::$connection ??= Pdo\Sqlite::connect('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
    }

    public static function query(string $sql, array $parameters = []): PDOStatement
    {
        $sql = preg_replace('/\s+FOR UPDATE(?: NOWAIT)?$/i', '', $sql);
        if (str_contains($sql, 'INFORMATION_SCHEMA.TABLES') && str_contains($sql, "'chat_system_events'")) {
            $sql = 'SELECT 1';
        }
        $statement = self::getInstance()->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}

final class Auth
{
    public static int $userId = 1;

    public static function requireAuth(): void {}
    public static function csrfValidate(): void {}

    public static function user(): object
    {
        return (object) ['id' => self::$userId, 'role' => 'user'];
    }
}

final class Chat
{
    public static bool $hasArchive = true;

    public static function supportsSoftDelete(): bool
    {
        return self::$hasArchive;
    }

    public static function supportsDeletedBy(): bool
    {
        return true;
    }

    public static function isSoftDeleted(object $chat): bool
    {
        return $chat->deleted_at !== null;
    }

    public static function isGroupType(string $type): bool
    {
        return $type === 'group';
    }
}

require_once __DIR__ . '/../public_html/app/core/Controller.php';
require_once __DIR__ . '/../public_html/app/controllers/ChatController.php';
require_once __DIR__ . '/../public_html/app/controllers/CallController.php';

final class ArchiveResponse extends RuntimeException
{
    public function __construct(public readonly array $body, public readonly int $status) {}
}

final class ArchiveControllerFixture extends ChatController
{
    protected function json($data, $status = 200): never
    {
        throw new ArchiveResponse($data, $status);
    }
}

final class CallControllerFixture extends CallController
{
    protected function json($data, $status = 200): never
    {
        throw new ArchiveResponse($data, $status);
    }
}

function archiveConversation(int $chatId): ArchiveResponse
{
    return callArchiveRequest((new ArchiveControllerFixture())->deleteGroup(...), ['chat_id' => (string) $chatId]);
}

function callArchiveRequest(callable $action, array $post): ArchiveResponse
{
    $_POST = $post;
    try {
        $action();
    } catch (ArchiveResponse $response) {
        return $response;
    }
    throw new RuntimeException('Expected an archive response.');
}

function expectArchive(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = Database::getInstance();
$db->createFunction('NOW', static fn(): string => '2026-01-02 12:00:00');
$db->exec("CREATE TABLE chats (id INTEGER PRIMARY KEY, type TEXT, created_by INTEGER, deleted_at TEXT, deleted_by INTEGER, chat_number TEXT);
    CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, is_banned INTEGER);
    CREATE TABLE chat_members (id INTEGER PRIMARY KEY, chat_id INTEGER, user_id INTEGER);
    CREATE TABLE calls (id INTEGER PRIMARY KEY, chat_id INTEGER, status TEXT, ended_at TEXT, started_by INTEGER);
    CREATE TABLE call_participants (id INTEGER PRIMARY KEY, call_id INTEGER, user_id INTEGER, left_at TEXT,
        joined_at TEXT DEFAULT CURRENT_TIMESTAMP, video INTEGER DEFAULT 0);
    CREATE TABLE chat_system_events (id INTEGER PRIMARY KEY, chat_id INTEGER, event_type TEXT, content TEXT);
    INSERT INTO users VALUES (1, 'fixtureowner', 0), (2, 'fixturemember', 0);
    INSERT INTO chats VALUES (1, 'group', 1, NULL, NULL, '101'), (2, 'group', 1, NULL, NULL, '102'),
        (3, 'group', 1, NULL, NULL, '103'), (4, 'group', 1, '2026-01-01 09:00:00', 1, '104');
    INSERT INTO chat_members VALUES (1, 1, 1), (2, 1, 2), (3, 2, 1), (4, 3, 1), (5, 2, 2);
    INSERT INTO calls VALUES (10, 1, 'active', NULL, 1), (11, 1, 'ended', '2026-01-01 09:00:00', 1),
        (20, 2, 'active', NULL, 1), (30, 3, 'active', NULL, 1), (40, 4, 'active', NULL, 1);
    INSERT INTO call_participants (id, call_id, user_id, left_at) VALUES (1, 10, 1, NULL),
        (2, 10, 2, '2026-01-01 09:00:00'), (3, 11, 2, '2026-01-01 09:00:00'),
        (4, 20, 1, NULL), (5, 30, 1, NULL);");

$response = archiveConversation(1);
expectArchive($response->status === 200 && $response->body['success'], 'The owner can archive the group.');
expectArchive((int) $db->query('SELECT deleted_by FROM chats WHERE id = 1')->fetchColumn() === 1,
    'Archiving should retain the actor.');
expectArchive($db->query('SELECT status FROM calls WHERE id = 10')->fetchColumn() === 'ended',
    'Archiving should end the active call.');
expectArchive($db->query('SELECT left_at FROM call_participants WHERE id = 1')->fetchColumn() !== null,
    'Archiving should close active participation.');
expectArchive($db->query('SELECT left_at FROM call_participants WHERE id = 2')->fetchColumn() === '2026-01-01 09:00:00',
    'An earlier departure should retain its original timestamp.');
expectArchive($db->query('SELECT ended_at FROM calls WHERE id = 11')->fetchColumn() === '2026-01-01 09:00:00',
    'A historical call should retain its original end timestamp.');
expectArchive($db->query('SELECT status FROM calls WHERE id = 20')->fetchColumn() === 'active',
    'Calls in another group should remain active.');
expectArchive(\Causette\Calls\CallConversation::activeCall(40) === null,
    'Historical archived groups with stale active rows should be excluded from call status.');

Auth::$userId = 2;
$controller = new CallControllerFixture();
$joined = callArchiveRequest($controller->startCall(...), ['chat_id' => '2']);
expectArchive($joined->status === 200 && $joined->body['joined_existing'] && (int) $joined->body['call_id'] === 20,
    'A member should still be able to join an active group call.');
$left = callArchiveRequest($controller->leaveCall(...), ['call_id' => '20']);
expectArchive($left->status === 200 && $left->body['success']
    && $db->query('SELECT status FROM calls WHERE id = 20')->fetchColumn() === 'active',
    'Leaving should keep the call active while another member is present.');
expectArchive($db->query('SELECT event_type FROM chat_system_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
    === ['call_joined', 'call_left'], 'Ordinary group call actions should retain their history.');
Auth::$userId = 1;

$db->exec("CREATE TRIGGER reject_call_end BEFORE UPDATE OF status ON calls WHEN OLD.id = 30
    BEGIN SELECT RAISE(ABORT, 'fixture rejected retirement'); END;");
try {
    archiveConversation(3);
    throw new RuntimeException('An archive with failed call retirement should fail.');
} catch (PDOException $error) {
    expectArchive(str_contains($error->getMessage(), 'fixture rejected retirement'), 'Expected the synthetic failure.');
}
expectArchive($db->query('SELECT deleted_at FROM chats WHERE id = 3')->fetchColumn() === null
    && $db->query('SELECT left_at FROM call_participants WHERE id = 5')->fetchColumn() === null,
    'A failed retirement should roll back the archive and participation changes.');

Chat::$hasArchive = false;
$db->exec('ALTER TABLE chats DROP COLUMN deleted_at');
expectArchive((int) \Causette\Calls\CallConversation::activeCall(20)->id === 20,
    'Call status should still work on a database without archived groups.');

echo "Call archive checks passed.\n";
