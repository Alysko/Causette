<?php

declare(strict_types=1);

use Causette\Accounts\FriendshipScope;

final class Database
{
    public static PDO $connection;
    public static bool $native = false;
    public static function getInstance(): PDO { return self::$connection; }
    public static function query(string $sql, array $parameters = []): PDOStatement
    {
        if (!self::$native) $sql = str_replace(' FOR UPDATE', '', $sql);
        $statement = self::$connection->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}

$native = in_array('--mysql', $argv, true);
Database::$native = $native;
if ($native) {
    $socket = '/run/mysqld/mysqld.sock';
    if (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable($socket)) {
        throw new LogicException('Run with the dedicated database socket in an isolated container.');
    }
    $db = new PDO("mysql:unix_socket=$socket;dbname=causette_recovery_fixture;charset=utf8mb4",
        'causette_fixture', 'fixture-only-database-password');
    if ($db->query('SHOW TABLES')->fetchAll() !== []) {
        throw new LogicException('The friendship fixture needs an empty database.');
    }
} else {
    $db = new PDO('sqlite::memory:');
    $db->sqliteCreateFunction('DATABASE', static fn(): string => 'friendship_fixture');
    $db->sqliteCreateFunction('GET_LOCK', static fn(): int => 1);
    $db->sqliteCreateFunction('RELEASE_LOCK', static fn(): int => 1);
}
Database::$connection = $db;
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$schema = <<<'SQL'
    CREATE TABLE users (id INTEGER PRIMARY KEY, is_banned INTEGER NOT NULL, email_verified_at TEXT);
    INSERT INTO users VALUES (1,0,'verified'), (2,0,'verified'), (3,0,'verified'), (4,0,NULL),
        (5,1,'verified'), (6,0,'verified'), (7,0,'verified');
    CREATE TABLE settings (`key` VARCHAR(50) PRIMARY KEY, value TEXT NOT NULL);
    INSERT INTO settings VALUES ('database_version','1.0.15');
    CREATE TABLE friendship_modes (user_id INTEGER PRIMARY KEY, mode TEXT NOT NULL);
    CREATE TABLE friends (id INTEGER PRIMARY KEY AUTO_ID, user_id INTEGER NOT NULL, friend_id INTEGER NOT NULL,
        status TEXT NOT NULL, auto_by_user INTEGER NOT NULL DEFAULT 0, auto_by_friend INTEGER NOT NULL DEFAULT 0,
        auto_excluded INTEGER NOT NULL DEFAULT 0,
        UNIQUE (user_id, friend_id));
    INSERT INTO friends (user_id, friend_id, status) VALUES (2,1,'accepted'), (6,1,'pending'), (1,7,'rejected');
    CREATE TABLE friend_favorites (user_id INTEGER NOT NULL, favorite_user_id INTEGER NOT NULL);
SQL;
foreach (preg_split('/;\R/', str_replace('AUTO_ID', $native ? 'AUTO_INCREMENT' : '', $schema)) as $statement) {
    $db->exec($statement);
}

$service = __DIR__ . '/../public_html/app/core/FriendshipScope.php';
if (is_file($service)) {
    require_once $service;
}

function expectScope(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function contacts(int $account): array
{
    return array_map('intval', Database::query(
        "SELECT CASE WHEN user_id=? THEN friend_id ELSE user_id END AS peer FROM friends
        WHERE (user_id=? OR friend_id=?) AND status='accepted' ORDER BY peer",
        [$account, $account, $account],
    )->fetchAll(PDO::FETCH_COLUMN));
}

function activateFixtureMember(int $account): void
{
    FriendshipScope::atomic(static function () use ($account): void {
        Database::query("UPDATE users SET email_verified_at='verified' WHERE id=?", [$account]);
        FriendshipScope::includeNewMember($account);
    });
}

expectScope(class_exists(FriendshipScope::class), 'There is no account-level friendship scope to save.');
expectScope(FriendshipScope::mode(1) === 'off', 'Existing accounts should start with the mode disabled.');
expectScope(FriendshipScope::save(1, 'current') && FriendshipScope::mode(1) === 'current', 'Current mode must persist for the owner.');
expectScope(FriendshipScope::mode(2) === 'off' && contacts(1) === [2,3], 'Current mode includes eligible members and respects invitations and removals.');
activateFixtureMember(4);
expectScope(contacts(4) === [], 'Current mode must not add later members.');

expectScope(FriendshipScope::save(1, 'future') && contacts(1) === [2,3,4], 'Future mode must include all currently eligible members.');
expectScope(FriendshipScope::save(3, 'current') && in_array(1, contacts(3), true), 'Both owners can support one friendship.');
$db->exec("INSERT INTO users VALUES (8,0,NULL), (9,0,NULL)");
activateFixtureMember(8);
expectScope(contacts(8) === [1], 'Only future mode automatically includes a verified newcomer.');
activateFixtureMember(8);
expectScope(contacts(8) === [1], 'Enrollment retry must not duplicate a friendship.');

expectScope(FriendshipScope::save(1, 'current'), 'A user can stop future enrollment while keeping existing contacts.');
activateFixtureMember(9);
expectScope(contacts(9) === [], 'Downgrading to current must stop adding newcomers.');
Database::query('INSERT INTO friend_favorites VALUES (?,?), (?,?), (?,?)', [1,8,8,1,1,2]);
expectScope(FriendshipScope::save(1, 'off') && contacts(1) === [2,3], 'Disabling must keep manual and independently supported friendships.');
expectScope((int)$db->query('SELECT COUNT(*) FROM friend_favorites')->fetchColumn() === 1,
    'Only favorites for revoked friendships should be removed.');
expectScope(FriendshipScope::unfriend(1, 3) && contacts(1) === [2], 'Either member can remove an automatic friendship.');
expectScope(FriendshipScope::save(1, 'future') && !in_array(3, contacts(1), true), 'Bulk modes must respect an explicit removal.');
expectScope(method_exists(FriendshipScope::class, 'request'), 'A manual request must distinguish automation exceptions from legacy rejections.');
expectScope(!FriendshipScope::request(1, 7), 'A legacy rejected request must remain declined.');
expectScope(FriendshipScope::request(1, 3) && !in_array(3, contacts(1), true), 'A new request after removal must still require acceptance.');
expectScope(!FriendshipScope::save(1, 'unknown') && FriendshipScope::mode(1) === 'future', 'Unknown modes must not change the stored preference.');
expectScope(FriendshipScope::save(1, 'off') && contacts(1) === [2], 'A manually accepted friendship survives repeated scope changes.');

echo "Friendship scope, enrollment, removal, and independent grants passed.\n";
