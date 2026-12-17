<?php

declare(strict_types=1);

use Causette\Security\BrowserSession;

const DB_NAME = 'causette_administrator_fixture';

$app = __DIR__ . '/../public_html/app';
foreach (['core/Controller.php', 'core/Model.php', 'models/User.php', 'models/ApiKey.php', 'controllers/AdminUserController.php'] as $file) {
    require_once "$app/$file";
}

final class Database
{
    public static PDO $connection;

    public static function getInstance(): PDO
    {
        return self::$connection;
    }

    public static function query(string $sql, array $parameters = []): PDOStatement
    {
        // SQLite isolates each fixture in memory. InnoDB lock behavior is tested separately.
        if (str_starts_with($sql, 'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS')) {
            $sql = 'SELECT 0';
        }
        $sql = str_replace(
            [' FOR UPDATE', 'CAST(? AS BINARY)', BrowserSession::ACTIVE, 'NOW()', 'GET_LOCK(?, 0)', 'RELEASE_LOCK(?)'],
            ['', '?', "revoked_at IS NULL AND session_token LIKE 's1.%'", 'CURRENT_TIMESTAMP', '? IS NOT NULL', '? IS NOT NULL'],
            $sql,
        );
        $statement = self::$connection->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}

final class Attachment
{
    public static array $deletionBatches = [];

    public static function releaseForAccountDeletion(int $accountId, bool $retainMessages): bool
    {
        self::$deletionBatches[] = [$accountId, $retainMessages];
        return true;
    }
}

final class Auth
{
    public static function requireAuth(): object
    {
        return self::user();
    }

    public static function user(): object
    {
        return (object) ['id' => 1, 'role' => 'admin'];
    }

    public static function csrfValidate(): void
    {
        if (($_POST['csrf_token'] ?? null) !== 'fixture-form-token') {
            ErrorHandler::abort(419);
        }
    }
}

final class ErrorHandler
{
    public static function abort(int $status, string $message = ''): never
    {
        throw new RoleChangeResponse($status, []);
    }
}

final class RoleChangeResponse extends RuntimeException
{
    public function __construct(int $status, public readonly array $body)
    {
        parent::__construct('', $status);
    }
}

final class TestAdminUserController extends AdminUserController
{
    protected function json($data, $status = 200): never
    {
        throw new RoleChangeResponse($status, $data);
    }
}

function expectRoleChange(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function roleChangeRequest(int $expectedStatus, string $action = 'changeGroup'): RoleChangeResponse
{
    try {
        (new TestAdminUserController())->$action();
    } catch (RoleChangeResponse $response) {
        expectRoleChange($response->getCode() === $expectedStatus,
            "Expected HTTP $expectedStatus, received {$response->getCode()}.");
        expectRoleChange(!Database::$connection->inTransaction(), 'The administrator response left the transaction open.');
        return $response;
    }
    throw new RuntimeException('The administrator action did not respond.');
}

function roleChangeFixture(string $role = 'user'): PDO
{
    $db = new PDO('sqlite::memory:', options: [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_OBJ]);
    Database::$connection = $db;
    $db->exec(<<<'SQL'
        CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, user_number TEXT, role TEXT, is_banned INTEGER, last_active_at TEXT);
        CREATE TABLE user_sessions (id INTEGER PRIMARY KEY, user_id INTEGER, session_token TEXT, remember_token TEXT, revoked_at TEXT);
        CREATE TABLE settings (`key` TEXT PRIMARY KEY, value TEXT NOT NULL);
        CREATE TABLE api_keys (id INTEGER PRIMARY KEY, user_id INTEGER, status TEXT, expires_at TEXT);
        INSERT INTO users (id, username, user_number, role, is_banned) VALUES
            (1,'admin','001','admin',0), (3,'other','003','user',0);
        INSERT INTO user_sessions (user_id, session_token, remember_token) VALUES
            (2,'s1.fixture-target-browser','r1.fixture-target-remember'), (2,'s1.fixture-target-second',NULL),
            (3,'s1.fixture-other-browser','r1.fixture-other-remember');
        INSERT INTO settings VALUES ('auth_mfa_devices_2','{}'), ('auth_mfa_devices_3','{}');
        INSERT INTO api_keys (user_id, status) VALUES (2,'active'), (3,'active');
        SQL);
    $token = BrowserSession::newSession();
    Database::query('INSERT INTO users (id, username, user_number, role, is_banned) VALUES (2, ?, ?, ?, 0)', ['target', '002', $role]);
    Database::query('INSERT INTO user_sessions (user_id, session_token) VALUES (1, ?)', [BrowserSession::sessionDigest($token)]);
    $_SESSION = [
        'user_id' => 1,
        'auth_session_token' => $token,
        'password_authentication' => ['session_token' => $token, 'checked_at' => time()],
    ];
    $_POST = ['user_id' => '2', 'role' => 'admin', 'csrf_token' => 'fixture-form-token'];
    return $db;
}

function expectTargetState(PDO $db, string $role, bool $oldTrustExists): void
{
    expectRoleChange($db->query('SELECT role FROM users WHERE id = 2')->fetchColumn() === $role,
        'The target account has the wrong role.');
    expectRoleChange((int) $db->query('SELECT COUNT(*) FROM user_sessions WHERE user_id = 2')->fetchColumn() === ($oldTrustExists ? 2 : 0),
        'The target account has the wrong browser or remember sessions after the request.');
    expectRoleChange(($db->query("SELECT value FROM settings WHERE `key` = 'auth_mfa_devices_2'")->fetchColumn() !== false) === $oldTrustExists,
        'The target account has the wrong trusted-device state after the request.');
    expectRoleChange((int) $db->query('SELECT COUNT(*) FROM user_sessions WHERE user_id = 3')->fetchColumn() === 1
        && $db->query("SELECT value FROM settings WHERE `key` = 'auth_mfa_devices_3'")->fetchColumn() !== false,
        'The role change disturbed another account’s browser trust.');
}

foreach (['admin' => 'user', 'user' => 'admin'] as $next => $previous) {
    $db = roleChangeFixture($previous);
    $_POST['role'] = $next;
    expectRoleChange(roleChangeRequest(200)->body === ['success' => true, 'role' => $next], 'The authorized role change did not succeed.');
    expectTargetState($db, $next, false);

    $db = roleChangeFixture($next);
    $_POST['role'] = $next;
    roleChangeRequest(200);
    expectTargetState($db, $next, true);
}

foreach (['missing', 'expired', 'other-session', 'future'] as $authentication) {
    $db = roleChangeFixture();
    match ($authentication) {
        'missing' => $_SESSION['password_authentication'] = [],
        'expired' => $_SESSION['password_authentication']['checked_at'] = time() - 301,
        'other-session' => $_SESSION['password_authentication']['session_token'] = BrowserSession::newSession(),
        'future' => $_SESSION['password_authentication']['checked_at'] = time() + 60,
    };
    expectRoleChange(roleChangeRequest(403)->body === ['error' => 'Sign in again', 'reauthentication_required' => true],
        "The response did not explain how to reauthenticate ($authentication).");
    expectTargetState($db, 'user', true);
}

$db = roleChangeFixture();
$_POST['csrf_token'] = 'incorrect';
roleChangeRequest(419);
expectTargetState($db, 'user', true);

$db = roleChangeFixture();
$db->exec("UPDATE users SET role = 'user' WHERE id = 1");
roleChangeRequest(403);
expectTargetState($db, 'user', true);

$db = roleChangeFixture();
$db->exec('DELETE FROM user_sessions WHERE user_id = 1');
roleChangeRequest(403);
expectTargetState($db, 'user', true);

$db = roleChangeFixture();
$db->exec(<<<'SQL'
    CREATE TRIGGER reject_device_cleanup BEFORE DELETE ON settings
    WHEN OLD.`key` = 'auth_mfa_devices_2'
    BEGIN SELECT RAISE(FAIL, 'fixture cleanup failure'); END;
    SQL);
try {
    roleChangeRequest(200);
    throw new RuntimeException('The role change should fail when revocation cannot finish.');
} catch (PDOException $failure) {
    expectRoleChange(str_contains($failure->getMessage(), 'fixture cleanup failure'), 'Unexpected database error.');
    expectRoleChange(!$db->inTransaction(), 'Failure left the role change transaction open.');
    expectTargetState($db, 'user', true);
}

$db = roleChangeFixture();
$_POST['is_banned'] = '1';
expectRoleChange(roleChangeRequest(200, 'ban')->body === ['success' => true, 'is_banned' => 1], 'The authorized ban failed.');
expectTargetState($db, 'user', false);
expectRoleChange($db->query('SELECT status FROM api_keys WHERE user_id = 2')->fetchColumn() === 'expired',
    'Banning an account must expire its API keys.');
expectRoleChange($db->query('SELECT status FROM api_keys WHERE user_id = 3')->fetchColumn() === 'active',
    'Banning one account must leave other accounts’ keys active.');
$_POST['is_banned'] = '0';
expectRoleChange(roleChangeRequest(200, 'ban')->body === ['success' => true, 'is_banned' => 0], 'The authorized unban failed.');
expectTargetState($db, 'user', false);
expectRoleChange($db->query('SELECT status FROM api_keys WHERE user_id = 2')->fetchColumn() === 'expired',
    'Unbanning an account must leave revoked credentials expired.');

$db = roleChangeFixture();
$db->exec('UPDATE users SET is_banned = 1 WHERE id = 2');
$_POST['is_banned'] = '0';
expectRoleChange(roleChangeRequest(200, 'ban')->body === ['success' => true, 'is_banned' => 0],
    'An account banned before this change must still be eligible for unban.');
expectTargetState($db, 'user', false);
expectRoleChange($db->query('SELECT status FROM api_keys WHERE user_id = 2')->fetchColumn() === 'expired',
    'Unbanning an older account must revoke its remaining credentials.');

$db = roleChangeFixture();
$_POST['is_banned'] = '1';
$db->exec(<<<'SQL'
    CREATE TRIGGER reject_device_cleanup BEFORE DELETE ON settings
    WHEN OLD.`key` = 'auth_mfa_devices_2'
    BEGIN SELECT RAISE(FAIL, 'fixture cleanup failure'); END;
    SQL);
try {
    roleChangeRequest(200, 'ban');
    throw new RuntimeException('The ban should fail when revocation cannot finish.');
} catch (PDOException $failure) {
    expectRoleChange(str_contains($failure->getMessage(), 'fixture cleanup failure'), 'Unexpected database error.');
    expectRoleChange(!$db->inTransaction(), 'Failure left the ban transaction open.');
    expectTargetState($db, 'user', true);
    expectRoleChange((int)$db->query('SELECT is_banned FROM users WHERE id = 2')->fetchColumn() === 0,
        'The failed revocation must roll back the ban.');
    expectRoleChange($db->query('SELECT status FROM api_keys WHERE user_id = 2')->fetchColumn() === 'active',
        'The failed revocation must roll back API-key expiry.');
}

$db = roleChangeFixture();
$db->exec(<<<'SQL'
    CREATE TABLE chats (id INTEGER PRIMARY KEY, created_by INTEGER, type TEXT, chat_number TEXT);
    CREATE TABLE chat_members (chat_id INTEGER, user_id INTEGER, joined_at TEXT);
    CREATE TABLE reports (reporter_id INTEGER);
    CREATE TABLE call_participants (user_id INTEGER);
    CREATE TABLE calls (chat_id INTEGER, started_by INTEGER);
    CREATE TABLE messages (user_id INTEGER);
    SQL);
$_POST['retain_messages'] = '0';
expectRoleChange(roleChangeRequest(200, 'delete')->body === ['success' => true, 'retain_messages' => false],
    'An administrator who recently signed in must be able to delete an account.');
expectRoleChange(Attachment::$deletionBatches === [[2, false]], 'Deletion must prepare only the targeted account’s files.');
expectRoleChange($db->query('SELECT id FROM users WHERE id = 2')->fetchColumn() === false
    && $db->query('SELECT id FROM user_sessions WHERE user_id = 2')->fetchColumn() === false
    && $db->query("SELECT value FROM settings WHERE `key` = 'auth_mfa_devices_2'")->fetchColumn() === false
    && $db->query('SELECT id FROM api_keys WHERE user_id = 2')->fetchColumn() === false,
    'Account deletion must remove the account and its credentials.');
expectRoleChange((int)$db->query('SELECT COUNT(*) FROM user_sessions WHERE user_id = 3')->fetchColumn() === 1,
    'Deletion must preserve unrelated credentials.');

echo "Administrator role, ban, deletion and trust revocation checks passed.\n";
