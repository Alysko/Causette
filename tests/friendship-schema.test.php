<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Installation\PrologueImport;
use Causette\Installation\SetupFailure;

if (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable('/run/mysqld/mysqld.sock')) {
    throw new LogicException('Run with the dedicated database socket in an isolated container.');
}

const DB_HOST = 'localhost';
const DB_NAME = 'causette_recovery_fixture';
const DB_USER = 'causette_fixture';
const DB_PASS = 'fixture-only-database-password';
const CAUSETTE_DATABASE_VERSION = '1.0.15';

$app = __DIR__ . '/../public_html/app/';
foreach (['core/Database.php', 'core/Model.php', 'models/Setting.php', 'core/Controller.php',
    'install/SetupConfiguration.php', 'install/InstallDatabase.php', 'install/PrologueImport.php', 'controllers/UpdateController.php'] as $file) {
    require_once $app . $file;
}
$metadata = require __DIR__ . '/../public_html/version.php';
define('CAUSETTE_UPDATE_SOURCES', $metadata['compatible_database_versions']);

function requireFriendshipSchema(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function verifyFriendshipSchema(PDO $db): void
{
    requireFriendshipSchema($db->query("SHOW TABLES LIKE 'friendship_modes'")->fetchColumn() === 'friendship_modes',
        'The friendship schema must provision friendship_modes.');
    $modes = $db->query("SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE, COLUMN_KEY FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'friendship_modes' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_NUM);
    requireFriendshipSchema($modes === [['user_id', 'int', 'NO', 'PRI'], ['mode', 'enum', 'NO', 'MUL']]
        && $db->query("SHOW COLUMNS FROM friendship_modes WHERE Field = 'mode'")->fetch(PDO::FETCH_ASSOC)['Type'] === "enum('current','future')",
        'The mode table must constrain each account to one current or future setting.');
    $index = $db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'friendship_modes' AND INDEX_NAME = 'idx_friendship_modes_mode' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_COLUMN);
    requireFriendshipSchema($index === ['mode', 'user_id'], 'The mode index must cover the mode and account in that order.');
    $flags = $db->query("SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'friends' AND LEFT(COLUMN_NAME, 5) = 'auto_' ORDER BY COLUMN_NAME")
        ->fetchAll(PDO::FETCH_NUM);
    requireFriendshipSchema($flags === [
        ['auto_by_friend', 'tinyint(1)', 'NO', '0'], ['auto_by_user', 'tinyint(1)', 'NO', '0'], ['auto_excluded', 'tinyint(1)', 'NO', '0'],
    ], 'The directional grant flags and removal flag must default to zero.');
}

function verifyModeCascade(PDO $db): void
{
    $db->exec("INSERT INTO friendship_modes (user_id, mode) VALUES (2, 'current'), (3, 'future')");
    $db->exec('DELETE FROM users WHERE id = 3');
    requireFriendshipSchema($db->query('SELECT user_id, mode FROM friendship_modes')->fetchAll(PDO::FETCH_NUM) === [[2, 'current']],
        'Deleting an account must cascade only its mode.');
}

$scenario = $argv[1] ?? '';
requireFriendshipSchema(in_array($scenario, ['fresh', 'upgrade'], true), 'Select the fresh or upgrade fixture.');
$db = Database::getInstance();
requireFriendshipSchema($db->query('SHOW TABLES')->fetchAll() === [], 'The friendship fixture needs an empty database.');
$storage = sys_get_temp_dir() . '/friendship-schema-' . bin2hex(random_bytes(8));
requireFriendshipSchema(mkdir($storage, 0700), 'Could not create fixture storage.');
define('STORAGE_FILESYSTEM_ROOT', $storage);
(new InstallDatabase($storage))->install([
    'url' => 'https://friendship.example.test',
    'database' => ['host' => DB_HOST, 'name' => DB_NAME, 'user' => DB_USER, 'password' => DB_PASS],
], 'fixtureadmin', 'admin@example.test', 'fixture-only-friendship-password');
$db->exec("INSERT INTO users (id, username, email, password, user_number) VALUES
    (2, 'fixturepeer', 'peer@example.test', 'disabled', '1234123412341234'),
    (3, 'fixtureother', 'other@example.test', 'disabled', '1234123412341235')");

if ($scenario === 'fresh') {
    verifyFriendshipSchema($db);
    requireFriendshipSchema(Setting::get('database_version') === $metadata['database_version'],
        'Fresh installation must set the package database marker.');
    verifyModeCascade($db);
    echo "Fresh installation: friendship modes, index, cascade, and default flags passed.\n";
    exit;
}

$db->exec('DROP TABLE IF EXISTS friendship_modes');
Setting::set('database_version', '1.0.1');
// A legacy restore must reach the protected updater without the new mode table.
$validateImport = new ReflectionMethod(PrologueImport::class, 'validateSource');
try {
    $validateImport->invoke(new PrologueImport($storage), $db);
} catch (SetupFailure $failure) {
    // This fixture reuses current tables with ASCII technical columns. The legacy table check must still pass.
    requireFriendshipSchema($failure->translationKey === 'install.import_charset',
        'The legacy table check must allow a source without friendship_modes.');
}

foreach (['auto_by_user', 'auto_by_friend', 'auto_excluded'] as $flag) {
    if (Database::query('SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['friends', $flag])->fetchColumn() !== false) {
        $db->exec("ALTER TABLE friends DROP COLUMN $flag");
    }
}
$db->exec("INSERT INTO friends (user_id, friend_id, status, created_at) VALUES
    (1, 2, 'pending', '2026-01-01 10:00:00'), (2, 1, 'accepted', '2026-01-02 10:00:00'), (1, 3, 'rejected', '2026-01-03 10:00:00')");
$legacyRows = 'SELECT id, user_id, friend_id, status, created_at FROM friends ORDER BY id';
$existing = $db->query($legacyRows)->fetchAll(PDO::FETCH_NUM);
Setting::set('database_version', '1.0.14');
$updater = new class extends UpdateController {
    public function upgrade(): bool
    {
        return $this->advanceVersion('1.0.14');
    }
};

$db->exec('CREATE TABLE friendship_modes (user_id INT PRIMARY KEY) ENGINE=InnoDB');
try {
    $updater->upgrade();
    throw new LogicException('The updater accepted an incompatible friendship_modes table.');
} catch (RuntimeException $error) {
    requireFriendshipSchema(str_contains($error->getMessage(), 'friendship'), 'The mode table must fail schema verification.');
}
requireFriendshipSchema(Setting::get('database_version') === '1.0.14', 'Refusing incompatible DDL must preserve the old marker.');
$db->exec('DROP TABLE friendship_modes');

requireFriendshipSchema(UpdateController::supportsVersion('1.0.14') && $updater->upgrade()
    && Setting::get('database_version') === CAUSETTE_DATABASE_VERSION, 'The browser updater must support and advance the 1.0.14 marker.');
verifyFriendshipSchema($db);
requireFriendshipSchema($db->query($legacyRows)->fetchAll(PDO::FETCH_NUM) === $existing
    && $db->query('SELECT COUNT(*) FROM friends WHERE auto_by_user = 0 AND auto_by_friend = 0')->fetchColumn() === 3
    && $db->query('SELECT COUNT(*) FROM friendship_modes')->fetchColumn() === 0,
    'Existing IDs, friend statuses and timestamps must survive with zero flags and no mode records.');

// Rehearse a retry after the mode table and one flag already exist.
$db->exec("INSERT INTO friendship_modes (user_id, mode) VALUES (2, 'future')");
$db->exec('UPDATE friends SET auto_by_user = 1 WHERE user_id = 1 AND friend_id = 2');
$db->exec('ALTER TABLE friends DROP COLUMN auto_by_friend');
Setting::set('database_version', '1.0.14');
requireFriendshipSchema($updater->upgrade() && Setting::get('database_version') === CAUSETTE_DATABASE_VERSION,
    'A partially applied friendship schema must be resumable.');
verifyFriendshipSchema($db);
requireFriendshipSchema($db->query('SELECT auto_by_user, auto_by_friend FROM friends WHERE user_id = 1 AND friend_id = 2')
    ->fetch(PDO::FETCH_NUM) === [1, 0] && $db->query('SELECT mode FROM friendship_modes WHERE user_id = 2')->fetchColumn() === 'future',
    'Retry must preserve the existing flag and mode and add the missing flag with a zero default.');
requireFriendshipSchema(!$updater->upgrade(), 'A stale update request must leave the completed migration alone.');
$db->exec('DELETE FROM friendship_modes');
verifyModeCascade($db);
echo "Friendship upgrade 1.0.14 to 1.0.15: schema verification, legacy rows, retry, stale request, and cascade passed.\n";
