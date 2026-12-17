<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Installation\PrologueImport;
use Causette\Installation\ReactionSchemaUpgrade;
use Causette\Messaging\SavedMessages;

if (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable('/run/mysqld/mysqld.sock')) {
    throw new LogicException('Run with the dedicated database socket in an isolated container.');
}

const DB_HOST = 'localhost';
const DB_NAME = 'causette_recovery_fixture';
const DB_USER = 'causette_fixture';
const DB_PASS = 'fixture-only-database-password';

ob_start();
$app = __DIR__ . '/../public_html/app/';
foreach (['core/Database.php', 'core/Controller.php', 'core/Model.php', 'models/Chat.php', 'models/Message.php',
    'models/User.php', 'models/Setting.php', 'models/Attachment.php', 'models/Notification.php', 'core/WebPushService.php', 'install/SetupConfiguration.php',
    'install/PrologueImport.php', 'controllers/ChatController.php', 'controllers/UpdateController.php'] as $file) {
    require_once $app . $file;
}
$metadata = require __DIR__ . '/../public_html/version.php';
define('CAUSETTE_DATABASE_VERSION', $metadata['database_version']);
define('CAUSETTE_UPDATE_SOURCES', $metadata['compatible_database_versions']);

final class ThreadParityResponse extends RuntimeException
{
    public function __construct(public int $status, public array $payload = []) {}
}

final class ThreadParityController extends ChatController
{
    protected function json($data, $status = 200): never
    {
        throw new ThreadParityResponse($status, $data);
    }
}

final class Auth
{
    public static int $id = 0;
    public static bool $csrf = true;

    public static function requireAuth(): void
    {
        if (self::$id === 0) {
            throw new ThreadParityResponse(401);
        }
    }

    public static function csrfValidate(): void
    {
        if (!self::$csrf) {
            throw new ThreadParityResponse(419);
        }
    }

    public static function user(): object
    {
        return User::find(self::$id);
    }
}

function base_url(string $path): string
{
    return 'https://fixture.example.test/mounted' . $path;
}

function expectParity(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function threadRequest(string $action, int $root, int $viewer, int $status, array $fields = [], bool $csrf = true): array
{
    Auth::$id = $viewer;
    Auth::$csrf = $csrf;
    $_GET = $_POST = $fields;
    try {
        (new ThreadParityController())->$action(['message_id' => (string)$root, 'reply_id' => $fields['reply_id'] ?? null]);
    } catch (ThreadParityResponse $response) {
        expectParity($response->status === $status, "$action returned {$response->status}, expected $status.");
        return $response->payload;
    }
    throw new RuntimeException("$action did not return JSON.");
}

$db = Database::getInstance();
expectParity($db->query('SHOW TABLES')->fetchAll() === [], 'Thread parity requires an empty fixture database.');
$storage = sys_get_temp_dir() . '/thread-parity-' . bin2hex(random_bytes(8));
expectParity(mkdir($storage, 0700) && mkdir($storage . '/avatars', 0700), 'Could not create fixture storage.');
define('STORAGE_FILESYSTEM_ROOT', $storage);
$config = [
    'url' => base_url(''),
    'database' => ['host' => DB_HOST, 'name' => DB_NAME, 'user' => DB_USER, 'password' => DB_PASS],
];
(new InstallDatabase($storage))->install($config, 'fixtureadmin', 'admin@example.test', 'fixture-only-password');

$mode = $argv[1] ?? '';
if ($mode === 'upgrade') {
    expectParity(UpdateController::supportsVersion('1.0.15') && UpdateController::supportsVersion('1.0.16'),
        'The protected updater must accept both earlier thread schemas.');
    expectParity(Setting::get('database_version') === CAUSETTE_DATABASE_VERSION, 'Fresh installation must set the new marker.');
}

$db->exec("INSERT INTO users (id, username, email, password, user_number, avatar_filename) VALUES
    (2, 'owner', 'owner@example.test', 'fixture-disabled', '1000000000000002', '1234567890123456.png'),
    (3, 'member', 'member@example.test', 'fixture-disabled', '1000000000000003', '../invalid.png'),
    (4, 'moderator', 'moderator@example.test', 'fixture-disabled', '1000000000000004', NULL),
    (5, 'outsider', 'outsider@example.test', 'fixture-disabled', '1000000000000005', NULL),
    (6, 'retained', 'deleted-retained-6@prologue.local.invalid', 'fixture-disabled', '1000000000000006', '1234567890123456.png')");
touch($storage . '/avatars/1234567890123456.png');
$db->exec("INSERT INTO chats (id, chat_number, type, created_by, non_member_visibility) VALUES
    (1, '2000000000000001', 'group', 2, 'public'), (2, '2000000000000002', 'personal', 2, 'none')");
$db->exec("INSERT INTO chat_members (chat_id, user_id, role) VALUES
    (1, 1, 'member'), (1, 2, 'member'), (1, 3, 'member'), (1, 4, 'moderator'), (2, 2, 'member'), (2, 3, 'member')");
$db->exec("INSERT INTO messages (id, chat_id, user_id, content, bot_name) VALUES
    (10, 1, 2, 'Group root', NULL), (11, 1, 2, 'Other root', 'Fixture bot'),
    (12, 2, 2, 'Direct root', NULL), (13, 1, 6, 'Retained root', NULL)");
$db->exec("INSERT INTO thread_replies (id, root_id, user_id, client_key, content) VALUES
    (101, 10, 2, UUID(), 'First reply'), (102, 10, 3, UUID(), 'Second reply'),
    (103, 11, 2, UUID(), 'Other thread'), (104, 12, 2, UUID(), 'Direct reply'),
    (105, 10, 6, UUID(), 'Retained reply')");
Setting::set('group_delete_window_1', 'forever');
Setting::set('group_edit_window_1', 'forever');
Setting::set('pinned_message_chat_1', '11');

if ($mode === 'upgrade') {
    $pollIdType = $db->query("SHOW COLUMNS FROM messages LIKE 'poll_id'")->fetch(PDO::FETCH_ASSOC);
    $pollFlag = $db->query("SHOW COLUMNS FROM messages LIKE 'poll_backfilled'")->fetch(PDO::FETCH_ASSOC);
    expectParity($pollIdType['Type'] === $db->query("SHOW COLUMNS FROM polls LIKE 'id'")->fetch(PDO::FETCH_ASSOC)['Type']
        && $pollIdType['Null'] === 'YES' && $pollIdType['Key'] === 'UNI'
        && $pollFlag['Null'] === 'NO' && (string)$pollFlag['Default'] === '0',
        'Fresh messages must have a unique nullable signed poll link and a backfill flag.');
    $db->exec('ALTER TABLE messages DROP FOREIGN KEY fk_messages_poll, DROP COLUMN poll_id, DROP COLUMN poll_backfilled');
    $db->exec('DROP TABLE thread_reply_pins');
    $db->exec('ALTER TABLE thread_replies DROP COLUMN quoted_reply_id, DROP INDEX idx_thread_reply_page,
        ADD KEY idx_thread_reply_page (root_id, id)');
    Setting::set('database_version', '1.0.15');
    $competing = new PDO('mysql:host=localhost;dbname=' . DB_NAME, DB_USER, DB_PASS);
    $lock = 'causette:schema:' . substr(hash('sha256', DB_NAME), 0, 40);
    $acquire = $competing->prepare('SELECT GET_LOCK(?, 0)');
    $acquire->execute([$lock]);
    expectParity((int)$acquire->fetchColumn() === 1 && !ReactionSchemaUpgrade::apply('1.0.15', '1.0.16')
        && Setting::get('database_version') === '1.0.15', 'A competing update must leave schema and version unchanged.');
    $competing->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
    $db->exec('CREATE TABLE thread_reply_pins (root_id INT PRIMARY KEY) ENGINE=InnoDB');
    try {
        ReactionSchemaUpgrade::apply('1.0.15', '1.0.16');
        throw new LogicException('The updater accepted a malformed pin table.');
    } catch (RuntimeException $error) {
        expectParity(str_contains($error->getMessage(), 'thread parity'), 'The migration must reject the malformed table.');
    }
    expectParity(Setting::get('database_version') === '1.0.15'
        && $db->query("SHOW COLUMNS FROM thread_replies LIKE 'quoted_reply_id'")->fetchColumn() === 'quoted_reply_id',
        'Interrupted DDL must leave the prior marker in place.');
    $db->exec('DROP TABLE thread_reply_pins');
    expectParity(ReactionSchemaUpgrade::apply('1.0.15', '1.0.16')
        && !ReactionSchemaUpgrade::apply('1.0.15', '1.0.16')
        && Setting::get('database_version') === '1.0.16', 'The interrupted update must resume and reject a stale request.');
    expectParity($db->query('SELECT content, quoted_reply_id FROM thread_replies WHERE id = 101')->fetch(PDO::FETCH_NUM)
        === ['First reply', null], 'The migration must preserve existing replies without quotes.');
    expectParity($db->query("SHOW COLUMNS FROM messages LIKE 'poll_backfilled'")->fetchColumn() === 'poll_backfilled',
        'The shared migration must provision the poll backfill flag.');

    $db->exec('ALTER TABLE thread_replies DROP COLUMN link_preview_data');
    expectParity(ReactionSchemaUpgrade::apply('1.0.16', '1.0.17')
        && !ReactionSchemaUpgrade::apply('1.0.16', '1.0.17')
        && Setting::get('database_version') === '1.0.17',
        'Link preview installation must resume after one column was created.');
    expectParity($db->query('SELECT content, link_preview_data FROM thread_replies WHERE id = 101')->fetch(PDO::FETCH_NUM)
        === ['First reply', null], 'The migration must preserve replies and leave old links as they were.');

    try {
        $db->exec('INSERT INTO thread_reply_pins (root_id, reply_id) VALUES (10, 103)');
        throw new LogicException('A cross-root pin unexpectedly passed the database constraint.');
    } catch (PDOException $error) {
        expectParity($error->getCode() === '23000', 'The composite foreign key must reject a cross-root pin.');
    }
    $db->exec('INSERT INTO thread_reply_pins (root_id, reply_id) VALUES (10, 101), (11, 103)');
    $db->exec('DELETE FROM thread_replies WHERE id = 101');
    $db->exec('DELETE FROM messages WHERE id = 11');
    expectParity((int)$db->query('SELECT COUNT(*) FROM thread_reply_pins')->fetchColumn() === 0,
        'Hard deletion of either pinned reply or root must remove the pin.');

    [$tables] = InstallDatabase::schema();
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (['api_rate_limits', 'thread_reply_pins', 'thread_replies', 'thread_followers', 'thread_reply_reactions',
        'thread_read_states', 'chat_drafts', 'documents', 'document_folders', 'friendship_modes'] as $table) {
        $db->exec("DROP TABLE `$table`");
    }
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    foreach (['message_reactions', 'post_reactions'] as $table) {
        $db->exec("ALTER TABLE `$table` MODIFY reaction_code VARCHAR(128) CHARACTER SET utf8mb4 NOT NULL");
    }
    // The audited source lacks these tables and all ASCII columns used by fork-only features.
    Setting::set('database_version', '1.0.1');
    (new ReflectionMethod(PrologueImport::class, 'validateSource'))->invoke(new PrologueImport($storage), $db);
    echo "Thread parity migration, resumed DDL, legacy import validation, and cascades passed.\n";
    return;
}

if ($mode === 'quote' || $mode === 'all') {
    $input = ['content' => 'A quoting reply', 'client_key' => '10000000-0000-4000-8000-000000000001', 'quoted_reply_id' => '101'];
    $reply = threadRequest('replyToThread', 10, 3, 200, $input)['reply'];
    $quote = ['id' => 101, 'author' => 'owner', 'content' => 'First reply'];
    expectParity(($reply['quote'] ?? null) === $quote, 'An authorized send must return the same-thread quote.');
    $id = $reply['id'];
    expectParity($reply['saved'] === false && SavedMessages::updateReply(3, $id, true) === 'updated'
        && SavedMessages::updateReply(2, $id, true) === 'updated', 'A new reply must start unsaved and be bookmarkable.');
    $retry = threadRequest('replyToThread', 10, 3, 200, $input)['reply'];
    expectParity($retry['id'] === $id && $retry['saved'] === true, 'A retry must reuse its reply ID and reflect current bookmarks.');
    threadRequest('replyToThread', 10, 3, 409, ['quoted_reply_id' => '102'] + $input);
    threadRequest('replyToThread', 10, 3, 409, ['quoted_reply_id' => '0'] + $input);
    $fresh = ['client_key' => '10000000-0000-4000-8000-000000000002'] + $input;
    threadRequest('replyToThread', 10, 3, 404, ['quoted_reply_id' => '103'] + $fresh);
    threadRequest('replyToThread', 10, 3, 404, ['quoted_reply_id' => '104'] + $fresh);
    threadRequest('replyToThread', 10, 3, 400, ['quoted_reply_id' => ['101']] + $fresh);
    threadRequest('replyToThread', 10, 5, 404, $fresh);
    threadRequest('replyToThread', 10, 3, 419, $fresh, false);
    $plain = threadRequest('replyToThread', 10, 3, 200, ['quoted_reply_id' => ''] + $fresh)['reply'];
    expectParity(array_key_exists('quote', $plain) && $plain['quote'] === null
        && threadRequest('replyToThread', 10, 3, 200, ['quoted_reply_id' => '0'] + $fresh)['reply']['id'] === $plain['id'],
        'Empty and zero quotes must be equivalent for idempotent sends.');
    threadRequest('editThreadReply', 10, 2, 200, ['reply_id' => '101', 'content' => 'Edited source']);
    $page = threadRequest('getThread', 10, 3, 200, ['reply' => (string)$id, 'refresh' => (string)$id]);
    expectParity($page['refreshed'][0]['quote']['content'] === 'Edited source'
        && $page['refreshed'][0]['saved'] === true, 'Refresh must project live quote content and bookmark state.');
    $edited = threadRequest('editThreadReply', 10, 3, 200, ['reply_id' => (string)$id, 'content' => 'Edited reply']);
    expectParity($edited['reply']['quote']['id'] === 101 && $edited['reply']['saved'] === true,
        'Editing a reply must preserve the quote and bookmark state.');
    threadRequest('deleteThreadReply', 10, 2, 200, ['reply_id' => '101']);
    $retried = threadRequest('replyToThread', 10, 3, 200, $input)['reply'];
    expectParity($retried['id'] === $id && $retried['content'] === 'Edited reply' && $retried['quote'] === null,
        'A retry must preserve edited content and hide a deleted quote without changing the original key.');
    $db->exec('DELETE FROM thread_replies WHERE id = 101');
    expectParity(threadRequest('replyToThread', 10, 3, 200, $input)['reply']['quote'] === null,
        'Hard deletion must also hide the quote while allowing an exact retry.');
    threadRequest('replyToThread', 10, 3, 404, ['client_key' => '10000000-0000-4000-8000-000000000003'] + $input);
    echo "Thread quotes, scope, edit, deletion and stable send keys passed.\n";
}

if ($mode === 'pin' || $mode === 'all') {
    $db->exec("INSERT INTO thread_reply_reactions (reply_id, user_id, reaction_code) VALUES (102, 2, '1F44D')");
    $db->exec("INSERT INTO attachments (chat_id, message_id, thread_reply_id, user_id, original_name,
        file_name, file_extension, mime_type, file_size, status)
        VALUES (1, 10, 102, 3, 'Example.pdf', '1234567890123457', 'pdf', 'application/pdf', 123, 'submitted')");
    $initial = threadRequest('getThread', 10, 2, 200);
    expectParity(($initial['can_pin'] ?? null) === true && array_key_exists('pinned_reply', $initial) && $initial['pinned_reply'] === null,
        'GET must expose pin permission and the empty pin.');
    expectParity($initial['root']['user_number'] === '1000000000000002'
        && str_starts_with($initial['root']['avatar_url'], base_url('/avatars/1234567890123456.png?v=')),
        'The root must expose mount-aware safe avatar and profile metadata.');
    $member = threadRequest('getThread', 10, 3, 200);
    $items = array_column($member['replies'], null, 'id');
    expectParity($member['can_pin'] === false && $items[102]['avatar_url'] === null && $items[105]['user_number'] === null
        && $items[105]['avatar_url'] === null && !array_key_exists('email', $items[102])
        && !array_key_exists('avatar_filename', $items[102]), 'Rich replies must omit private metadata and hide invalid avatars.');
    $bot = threadRequest('getThread', 11, 2, 200)['root'];
    expectParity($bot['author'] === 'Fixture bot' && $bot['user_number'] === null && $bot['avatar_url'] === null,
        'A bot root must not inherit its associated account metadata.');
    $pin = ['reply_id' => '102', 'pinned' => '1'];
    threadRequest('setThreadPin', 10, 0, 401, $pin);
    threadRequest('setThreadPin', 10, 2, 419, $pin, false);
    threadRequest('setThreadPin', 10, 3, 403, $pin);
    threadRequest('setThreadPin', 10, 5, 404, $pin);
    threadRequest('setThreadPin', 10, 2, 400, ['force_replace' => ['1']] + $pin);
    threadRequest('setThreadPin', 10, 2, 404, ['reply_id' => '103'] + $pin);
    threadRequest('setThreadPin', 11, 2, 404, $pin);
    $pinned = threadRequest('setThreadPin', 10, 2, 200, $pin)['pinned_reply'];
    expectParity($pinned === array_column($initial['replies'], null, 'id')[102]
        && $pinned['saved'] === false && $pinned['attachments'][0]['original_name'] === 'Example.pdf'
        && $pinned['reactions'][0]['reacted_by_current_user'] === true && Setting::get('pinned_message_chat_1') === '11',
        'A thread pin must return a rich reply and leave the conversation pin unchanged.');
    expectParity(SavedMessages::updateReply(2, 102, true) === 'updated'
        && threadRequest('setThreadPin', 10, 2, 200, $pin)['pinned_reply']['saved'] === true
        && threadRequest('getThread', 10, 3, 200)['pinned_reply']['saved'] === false,
        'Pinned reply bookmarks must be private to the current viewer.');
    expectParity(threadRequest('setThreadPin', 10, 4, 200, $pin)['pinned_reply']['id'] === 102,
        'A moderator can idempotently pin the same reply.');
    expectParity(threadRequest('getThread', 10, 1, 200)['can_pin'] === true, 'An admin member may pin.');
    $replace = ['reply_id' => '105'] + $pin;
    $confirm = threadRequest('setThreadPin', 10, 1, 409, $replace);
    expectParity($confirm['requires_confirm'] === true && $confirm['pinned_reply']['id'] === 102,
        'A replacement must require explicit confirmation and return the current pin.');
    threadRequest('setThreadPin', 10, 1, 200, ['force_replace' => '1'] + $replace);
    $stale = threadRequest('setThreadPin', 10, 2, 200, ['pinned' => '0'] + $pin);
    expectParity($stale['pinned_reply']['id'] === 105, 'A stale unpin must preserve the replacement.');
    for ($index = 0; $index <= 40; $index++) {
        $db->exec("INSERT INTO thread_replies (root_id, user_id, client_key, content) VALUES (10, 3, UUID(), 'Later reply')");
    }
    $page = threadRequest('getThread', 10, 3, 200);
    expectParity(!in_array(105, array_column($page['replies'], 'id'), true) && $page['pinned_reply']['id'] === 105,
        'The pin must be returned outside the reply page.');
    expectParity(threadRequest('setThreadPin', 10, 4, 200, ['pinned' => '0'] + $replace)['pinned_reply'] === null,
        'A moderator can unpin the selected reply.');
    threadRequest('setThreadPin', 10, 2, 200, $pin);
    threadRequest('deleteThreadReply', 10, 3, 200, ['reply_id' => '102']);
    expectParity(threadRequest('getThread', 10, 2, 200)['pinned_reply'] === null, 'Soft deletion must clear the pin.');
    threadRequest('setThreadPin', 10, 2, 404, $pin);
    // Simulate an existing pin made stale by a direct maintenance write.
    $db->exec('INSERT INTO thread_reply_pins (root_id, reply_id) VALUES (10, 102)');
    expectParity(threadRequest('setThreadPin', 10, 2, 200, $replace)['pinned_reply']['id'] === 105,
        'A stale pin must not require replacement confirmation.');
    expectParity(threadRequest('getThread', 12, 3, 200)['can_pin'] === true
        && threadRequest('setThreadPin', 12, 3, 200, ['reply_id' => '104'] + $pin)['pinned_reply']['id'] === 104,
        'Ordinary personal members can pin independently of other conversations.');
    $db->exec('DELETE FROM chat_members WHERE chat_id = 1 AND user_id IN (1, 4)');
    threadRequest('setThreadPin', 10, 1, 404, $replace);
    threadRequest('getThread', 10, 4, 404);
    $db->exec('UPDATE chats SET deleted_at = CURRENT_TIMESTAMP WHERE id = 1');
    threadRequest('setThreadPin', 10, 2, 404, $replace);
    echo "Thread pins, permissions, stale operations, pagination and metadata passed.\n";
}
