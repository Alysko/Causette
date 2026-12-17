<?php

declare(strict_types=1);

require_once __DIR__ . '/../public_html/app/core/Model.php';
require_once __DIR__ . '/../public_html/app/models/Chat.php';

class Controller
{
    public array $response = [];
    protected function json(array $data, int $status = 200): never
    {
        $this->response = $data;
        throw new SearchResponse();
    }
}
final class SearchResponse extends RuntimeException {}
final class Auth
{
    public static function requireAuth(): void {}
    public static function user(): object { return (object)['id' => 1]; }
}
final class User
{
    public static function formatUserNumber(string $number): string { return implode('-', str_split($number, 4)); }
    public static function avatarUrl(object $user): ?string { return null; }
    public static function attachEffectiveStatus(object $user): void {}
}
final class Database
{
    public static PDO $connection;
    public static function getInstance(): PDO { return self::$connection; }
    public static function query(string $sql, array $bindings = []): PDOStatement
    {
        $statement = self::$connection->prepare($sql);
        $statement->execute($bindings);
        return $statement;
    }
}

require_once __DIR__ . '/../public_html/app/controllers/ApiController.php';

$db = Database::$connection = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
$db->exec(<<<'SQL'
    CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, user_number TEXT, avatar_filename TEXT,
        presence_status TEXT, last_active_at TEXT);
    INSERT INTO users (id, username, user_number) VALUES
        (1, 'myself', '1000000000000001'),
        (2, 'alma', '1000000000000002'),
        (3, 'morgan', '1000000000000003'),
        (4, 'marielle', '1000000000000004');
    CREATE TABLE friends (user_id INTEGER, friend_id INTEGER, status TEXT,
        auto_by_user INTEGER NOT NULL DEFAULT 0, auto_by_friend INTEGER NOT NULL DEFAULT 0, auto_excluded INTEGER NOT NULL DEFAULT 0);
    INSERT INTO friends (user_id, friend_id, status) VALUES (1, 3, 'accepted'), (4, 1, 'accepted');
    CREATE TABLE chats (id INTEGER PRIMARY KEY, chat_number TEXT, type TEXT, created_by INTEGER);
    INSERT INTO chats VALUES (11, '9000000000000011', 'personal', 1);
    CREATE TABLE chat_members (chat_id INTEGER, user_id INTEGER);
    INSERT INTO chat_members VALUES (11, 1), (11, 4);
SQL);

function searchUsersFixture(string $query, bool $suggestions): array
{
    $_GET = $suggestions ? ['q' => $query, 'suggest' => '1'] : ['q' => $query];
    $controller = new ApiController();
    try {
        $controller->searchUsers();
    } catch (SearchResponse) {
        return $controller->response['users'];
    }
    throw new RuntimeException('Search must return a JSON result.');
}

$suggestions = searchUsersFixture('m', true);
if ((int)$db->query('SELECT COUNT(*) FROM chats')->fetchColumn() !== 1) {
    throw new RuntimeException('A typing suggestion created a private conversation.');
}
if (array_column($suggestions, 'username') !== ['marielle', 'morgan', 'alma']
    || $suggestions[0]->personal_chat_number !== '9000-0000-0000-0011'
    || $suggestions[1]->personal_chat_number !== null
    || $suggestions[1]->friendship_status !== 'accepted') {
    throw new RuntimeException('Suggestions must prioritize username prefixes and retain existing private links.');
}
if (searchUsersFixture('-', true) !== [] || array_column(searchUsersFixture('0000-0004', true), 'username') !== ['marielle']) {
    throw new RuntimeException('Suggestions must accept user numbers and ignore a dash-only prefix.');
}
$explicit = searchUsersFixture('morgan', false);
if (!$explicit[0]->personal_chat_number || (int)$db->query('SELECT COUNT(*) FROM chats')->fetchColumn() !== 2) {
    throw new RuntimeException('An explicit search should retain the existing private chat behavior.');
}
$db->exec("INSERT INTO friends (user_id, friend_id, status, auto_by_user) VALUES (1, 2, 'accepted', 1)");
$automatic = searchUsersFixture('alma', false)[0];
if ((int)$db->query('SELECT COUNT(*) FROM chats')->fetchColumn() !== 2
    || $automatic->personal_chat_number !== null || $automatic->friendship_status !== 'accepted') {
    throw new RuntimeException('Looking up an automatic friend must not create a private conversation.');
}
$db->exec("UPDATE friends SET status='rejected', auto_by_user=0, auto_excluded=1 WHERE friend_id=2");
if (searchUsersFixture('alma', true)[0]->friendship_status !== null) {
    throw new RuntimeException('Search must not expose automatic friendship removal records.');
}

echo "User typing suggestions preserve chat membership and prioritize username prefixes.\n";
