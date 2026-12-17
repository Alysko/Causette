<?php

declare(strict_types=1);

use Causette\Localization\DisplayPreferences;
use Causette\Messaging\SavedMessages;

require_once __DIR__ . '/../public_html/app/core/DisplayPreferences.php';

define('CAUSETTE_PUBLIC_PATH', '');

class Controller
{
    public array $response;
    public int $status;
    protected function json(mixed $data, int $status = 200): void
    {
        $this->response = $data;
        $this->status = $status;
    }
}
final class Auth
{
    public static int $accountId = 1;
    public static function requireAuth(): void {}
    public static function csrfValidate(): void {
        if (($_POST['csrf_token'] ?? '') !== 'fixture-csrf') throw new RuntimeException('Invalid CSRF');
    }
    public static function user(): object { return (object)['id' => self::$accountId]; }
}
final class Setting
{
    public static function get(string $key): ?string {
        $value = Database::query('SELECT `value` FROM settings WHERE `key` = ?', [$key])->fetchColumn();
        return $value === false ? null : $value;
    }
    public static function set(string $key, string $value): void {
        Database::query('UPDATE settings SET `value` = ? WHERE `key` = ?', [$value, $key]);
    }
}
final class Chat
{
    public static function supportsSoftDelete(): bool { return true; }
    public static function normalizeType(string $type): string { return $type; }
}
final class User
{
    public static function decorateDeletedRetainedUsername(string $username, ?string $email): string { return $username; }
    public static function formatUserNumber(string $number): string { return implode('-', str_split($number, 4)); }
    public static function avatarUrl(object $user): ?string { return null; }
}
final class Database
{
    public static PDO $pdo;
    public static function getInstance(): PDO { return self::$pdo; }
    public static function query(string $sql, array $parameters = []): PDOStatement
    {
        if (self::$pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $sql = str_replace([' FOR UPDATE', 'ON DUPLICATE KEY UPDATE `value` = `value`'], ['', 'ON CONFLICT DO NOTHING'], $sql);
            $sql = str_contains($sql, 'INFORMATION_SCHEMA.COLUMNS') ? 'SELECT 1' : $sql;
        }
        $statement = self::$pdo->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}

require_once __DIR__ . '/../public_html/app/controllers/ApiController.php';

$nativeDatabase = in_array('--mysql', $argv, true);
if ($nativeDatabase) {
    $socket = '/run/mysqld/mysqld.sock';
    if (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable($socket)) {
        throw new LogicException('Run with the dedicated database socket in an isolated container.');
    }
    $db = new PDO("mysql:unix_socket=$socket;dbname=causette_recovery_fixture;charset=utf8mb4",
        'causette_fixture', 'fixture-only-database-password');
    if ($db->query('SHOW TABLES')->fetchAll() !== []) {
        throw new LogicException('The search fixture needs an empty database.');
    }
} else {
    $db = new PDO('sqlite::memory:');
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_OBJ);
Database::$pdo = $db;

function seedSearchFixture(PDO $db, string $sql): void
{
    foreach (preg_split('/;\R/', $sql) as $statement) {
        $db->exec($statement);
    }
}

seedSearchFixture($db, <<<'SQL'
    CREATE TABLE chats (id INTEGER, chat_number TEXT, type TEXT, title TEXT, deleted_at TEXT, non_member_visibility TEXT);
    CREATE TABLE settings (`key` VARCHAR(191) PRIMARY KEY, `value` TEXT);
    INSERT INTO settings VALUES ('saved_messages_1', '[11, 21, 31]');
    CREATE TABLE chat_members (chat_id INTEGER, user_id INTEGER, joined_at DATETIME DEFAULT '2026-11-25 00:00:00');
    CREATE TABLE users (id INTEGER, username TEXT, email TEXT, user_number TEXT, avatar_filename TEXT);
    CREATE TABLE messages (id INTEGER, chat_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, bot_name TEXT);
    CREATE TABLE thread_replies (id INTEGER, root_id INTEGER, user_id INTEGER, content TEXT, created_at TEXT, client_key TEXT, deleted_at DATETIME);
    INSERT INTO chats VALUES
        (1, '1000000000000001', 'group', 'Support team', NULL, 'public'),
        (2, '1000000000000002', 'group', 'Private', NULL, 'private'),
        (3, '1000000000000003', 'group', 'Archived', '2026-11-28', 'private'),
        (4, '1000000000000004', 'personal', NULL, NULL, 'private');
    INSERT INTO users (id, username, email) VALUES (1, 'alice', 'alice@example.invalid'), (2, 'bob', 'bob@example.invalid'), (3, 'charlie', 'charlie@example.invalid');
    INSERT INTO chat_members (chat_id, user_id) VALUES (1, 1), (1, 2), (2, 2), (3, 1), (4, 1), (4, 3);
    INSERT INTO messages (id, chat_id, user_id, content, created_at) VALUES
        (11, 1, 2, 'release notes 100% done', '2026-11-26 23:30:00'),
        (12, 1, 1, 'release notes 100X done', '2026-11-27 15:00:00'),
        (13, 1, 2, 'release draft notes', '2026-11-27 16:00:00'),
        (21, 2, 2, 'release notes 100% done', '2026-11-27 17:00:00'),
        (31, 3, 2, 'release notes 100% done', '2026-11-27 18:00:00'),
        (41, 4, 3, 'release notes 100% done', '2026-11-28 00:00:00');
    SQL);

function search(mixed $input, int $accountId, bool $savedOnly = false, int $page = 1): array
{
    Auth::$accountId = $accountId;
    DisplayPreferences::initialize($accountId, 'UTC+1');
    $_GET = ['q' => $input, 'page' => (string)$page] + ($savedOnly ? ['saved' => '1'] : []);
    $api = new ApiController();
    $api->searchMessages();
    return $api->response;
}

function expectSaved(int $accountId, array $expected): void
{
    $actual = array_column(search('', $accountId, true)['messages'], 'message_id');
    if ($actual !== $expected) throw new RuntimeException('Saved messages returned ' . json_encode($actual));
}

function bookmark(int $messageId, bool $save, string $token = 'fixture-csrf'): array
{
    Auth::$accountId = 1;
    $_POST = ['csrf_token' => $token, 'message_id' => (string)$messageId, 'saved' => $save ? '1' : '0'];
    $api = new ApiController();
    $api->setSavedMessage();
    return $api->response;
}

function bookmarkReply(mixed $replyId, string $save, int $accountId = 1, array $extra = []): ApiController
{
    Auth::$accountId = $accountId;
    $_POST = $extra + ['csrf_token' => 'fixture-csrf', 'thread_reply_id' => $replyId, 'saved' => $save];
    $api = new ApiController();
    $api->setSavedMessage();
    return $api;
}

function expectReplyBookmark(mixed $id, string $save, int $status = 200, int $accountId = 1, array $extra = []): void
{
    $api = bookmarkReply($id, $save, $accountId, $extra);
    if ($api->status !== $status || ($api->response['saved'] ?? null) !== ($status === 200 ? $save === '1' : null)) {
        throw new RuntimeException("Reply bookmark expected HTTP $status, received HTTP {$api->status}.");
    }
}

function expectSearch(string $input, array $expected, int $accountId = 1): void
{
    $response = search($input, $accountId);
    $actual = array_column($response['messages'], 'message_id');
    sort($actual);
    if ($actual !== $expected || $response['total'] !== count($expected)
        || array_filter($response['messages'], static fn(object $result): bool => property_exists($result, 'sender_email'))) {
        throw new RuntimeException((string)$input . ' returned ' . json_encode($actual));
    }
}

expectSearch('release notes', [11, 12, 41]);
expectSearch('"release notes" 100% from:bob in:"Support team" on:2026-11-27', [11]);
expectSearch('release -draft -from:alice -in:charlie', [11]);
expectSearch('in:1000-0000-0000-0004', [41]);
expectSearch('in:charlie', [41]);
expectSearch('after:2026-11-26 before:2026-11-28', [11, 12, 13]);
expectSearch('from:bob in:Private', [21], 2);
expectSearch('from:bob in:Private', []);
expectSearch('in:Archived', []);

seedSearchFixture($db, <<<'SQL'
    INSERT INTO messages (id, chat_id, user_id, content, created_at) VALUES
        (51, 1, 2, 'roadmap update 100%', '2026-12-04 10:00:00');
    INSERT INTO thread_replies (id, root_id, user_id, content, created_at, client_key) VALUES
        (51, 11, 1, 'roadmap update 100%', '2026-12-04 10:00:00', 'internal-request-key'),
        (52, 11, 2, 'roadmap draft 100X', '2026-12-04 11:00:00', 'internal-request-key'),
        (53, 21, 2, 'roadmap update 100%', '2026-12-04 12:00:00', 'internal-request-key'),
        (54, 31, 2, 'roadmap update 100%', '2026-12-04 13:00:00', 'internal-request-key'),
        (55, 999, 2, 'roadmap update 100%', '2026-12-04 14:00:00', 'internal-request-key'),
        (56, 41, 3, 'roadmap update 100%', '2026-12-04 09:00:00', 'internal-request-key');
    SQL);

$db->exec("INSERT INTO thread_replies (id, root_id, user_id, content, created_at, client_key, deleted_at)
    VALUES (57, 11, 1, 'roadmap update 100%', '2026-12-04 10:00:00', 'deleted-request-key', '2026-12-04 10:30:00')");

function expectHits(string $query, int $accountId, array $expected, bool $savedOnly = false): void
{
    $response = search($query, $accountId, $savedOnly);
    $actual = array_map(static function (object $hit): array {
        foreach (['sender_email', 'client_key', 'root_author'] as $field) {
            if (property_exists($hit, $field)) throw new RuntimeException("Search exposed $field.");
        }
        return [$hit->message_id ?? null, $hit->thread_root_id ?? null, $hit->thread_reply_id ?? null, $hit->sender_username];
    }, $response['messages']);
    if ($actual !== $expected || $response['total'] !== count($expected)) {
        throw new RuntimeException($query . ' returned ' . json_encode($actual));
    }
}

expectHits('"roadmap update" 100% on:2026-12-04', 1, [
    [51, null, null, 'bob'], [null, 11, 51, 'alice'], [null, 41, 56, 'charlie'],
]);
expectHits('roadmap -draft from:alice in:"Support team"', 1, [[null, 11, 51, 'alice']]);
expectHits('roadmap in:charlie', 1, [[null, 41, 56, 'charlie']]);
expectHits('roadmap in:Private', 1, []);
expectHits('roadmap in:Private', 2, [[null, 21, 53, 'bob']]);
expectHits('roadmap in:"Support team"', 3, []);
expectHits('roadmap', 1, [], true);

$db->exec("INSERT INTO messages (id, chat_id, user_id, content, created_at)
    VALUES (64, 1, 2, 'Pagination fixture', '2026-12-04 12:00:00')");
for ($id = 64; $id <= 75; $id++) {
    Database::query('INSERT INTO thread_replies (id, root_id, user_id, content, created_at, client_key) VALUES (?, 64, 1, ?, ?, ?)',
        [$id, 'Pagination fixture', '2026-12-04 12:00:00', "fixture-$id"]);
}
$firstPage = search('Pagination fixture', 1);
$lastPage = search('Pagination fixture', 1, false, 50);
$replyIds = array_column($firstPage['messages'], 'thread_reply_id');
$lastIds = array_map(static fn(object $hit): array => [$hit->message_id, $hit->thread_reply_id], $lastPage['messages']);
if ($firstPage['total'] !== 13 || $firstPage['total_pages'] !== 2 || $lastPage['page'] !== 2
    || $replyIds !== range(75, 66) || $lastIds !== [[null, 65], [null, 64], [64, null]]) {
    throw new RuntimeException('Mixed search pagination must preserve all hits across pages and resolve timestamp and ID ties.');
}

expectSaved(1, [11]);
expectSaved(2, []);
foreach ([21, 31, 99] as $unavailableId) {
    if (isset(bookmark($unavailableId, true)['saved'])) throw new RuntimeException('Saved an inaccessible message.');
}
try {
    bookmark(12, true, 'invalid');
    throw new RuntimeException('Bookmark accepted without CSRF.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Invalid CSRF') throw $error;
}
bookmark(12, true);
bookmark(12, true);
expectSaved(1, [12, 11]);
bookmark(12, false);
expectSaved(1, [11]);

bookmark(51, true);
expectReplyBookmark('51', '1');
expectReplyBookmark('51', '1');
if (SavedMessages::ids(1) !== [11, 21, 31, 51] || SavedMessages::replyIds(1) !== [51] || SavedMessages::replyIds(2) !== []) {
    throw new RuntimeException('Reply and message bookmarks must coexist with the same ID and stay account scoped.');
}
expectHits('"roadmap update" 100%', 1, [[51, null, null, 'bob'], [null, 11, 51, 'alice']], true);
expectHits('', 1, [[51, null, null, 'bob'], [null, 11, 51, 'alice'], [11, null, null, 'bob']], true);
expectHits('', 2, [], true);
expectReplyBookmark('53', '1', 200, 2);
expectHits('', 2, [[null, 21, 53, 'bob']], true);
$privateReply = search('', 2, true)['messages'][0];
if ($privateReply->chat_number_formatted !== '1000-0000-0000-0002') {
    throw new RuntimeException('Saved reply results must link to the conversation containing the thread.');
}
expectReplyBookmark('53', '0', 200, 2);
foreach (['53', '54', '55', '57', '999'] as $unavailableId) {
    expectReplyBookmark($unavailableId, '1', 404);
}
expectReplyBookmark('51', '1', 404, 3);
expectReplyBookmark('51', '0', 404, 3);
expectReplyBookmark('51', '1', 400, 1, ['message_id' => '51']);
expectReplyBookmark('-51', '1', 400);
expectReplyBookmark(['51'], '1', 400);
expectReplyBookmark('51', 'true', 400);
try {
    bookmarkReply('56', '1', 1, ['csrf_token' => 'invalid']);
    throw new RuntimeException('Reply bookmark accepted without CSRF.');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Invalid CSRF') throw $error;
}
expectReplyBookmark('51', '0');
expectHits('roadmap', 1, [[51, null, null, 'bob']], true);
bookmark(51, false);

bookmark(64, true);
foreach (range(64, 75) as $id) {
    expectReplyBookmark((string)$id, '1');
}
$firstSavedPage = search('Pagination fixture', 1, true);
$lastSavedPage = search('Pagination fixture', 1, true, 50);
if ($firstSavedPage['total'] !== 13 || $firstSavedPage['total_pages'] !== 2 || $lastSavedPage['page'] !== 2
    || array_column($firstSavedPage['messages'], 'thread_reply_id') !== $replyIds
    || array_map(static fn(object $hit): array => [$hit->message_id, $hit->thread_reply_id], $lastSavedPage['messages']) !== $lastIds) {
    throw new RuntimeException('Saved messages and replies must share the same ordered pages.');
}

expectReplyBookmark('51', '1');
Database::query("UPDATE thread_replies SET deleted_at = '2026-12-05 00:00:00' WHERE id = 51");
expectHits('roadmap', 1, [], true);
expectReplyBookmark('51', '0', 404);

foreach (range(101, 200) as $id) {
    Database::query('INSERT INTO messages (id, chat_id, user_id, content, created_at) VALUES (?, 1, 2, ?, ?)',
        [$id, 'Capacity fixture', '2026-12-04 12:00:00']);
}
Setting::set('saved_messages_1', json_encode([...range(101, 199), -64], JSON_THROW_ON_ERROR));
expectReplyBookmark('64', '1');
expectReplyBookmark('65', '1', 409);
$api = new ApiController();
$_POST = ['csrf_token' => 'fixture-csrf', 'message_id' => '200', 'saved' => '1'];
$api->setSavedMessage();
if ($api->status !== 409) throw new RuntimeException('A saved reply must count towards the message bookmark limit.');
Database::query("UPDATE thread_replies SET deleted_at = '2026-12-05 00:00:00' WHERE id = 64");
expectReplyBookmark('65', '1');
if (SavedMessages::ids(1) !== range(101, 199) || SavedMessages::replyIds(1) !== [65]) {
    throw new RuntimeException('A deleted reply should free capacity when the combined list fills.');
}
Database::query('DELETE FROM messages WHERE id = 64');
expectHits('Pagination fixture', 1, [], true);
expectReplyBookmark('65', '1', 404);
expectReplyBookmark('52', '1');
Database::query('DELETE FROM chat_members WHERE chat_id = 1 AND user_id = 1');
expectHits('', 1, [], true);
expectHits('roadmap in:"Support team"', 1, []);
expectReplyBookmark('52', '1', 404);
bookmark(11, false);

foreach ([[], '', 'a', 'on:2026-02-30', '-on:2026-11-27', 'from:', '"unclosed', str_repeat('a', 201)] as $invalid) {
    if ((search($invalid, 1)['messages'] ?? []) !== []) {
        throw new RuntimeException('Accepted malformed search: ' . json_encode($invalid));
    }
}

echo "Message and thread reply search scopes, filters, pagination and validation passed.\n";
