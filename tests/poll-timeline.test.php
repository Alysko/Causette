<?php

declare(strict_types=1);

use Causette\Installation\InstallDatabase;
use Causette\Installation\PollTimelineUpgrade;
use Causette\Installation\ReactionSchemaUpgrade;

if (getenv('CAUSETTE_RECOVERY_FIXTURE') !== '1' || !is_readable('/run/mysqld/mysqld.sock')) {
    throw new LogicException('Run with a dedicated database socket in an isolated container.');
}

const DB_HOST = 'localhost';
const DB_NAME = 'causette_recovery_fixture';
const DB_USER = 'causette_fixture';
const DB_PASS = 'fixture-only-database-password';

ob_start();
$app = __DIR__ . '/../public_html/app/';
foreach (['core/Database.php', 'core/Controller.php', 'core/Model.php', 'models/Setting.php',
    'models/Chat.php', 'models/User.php', 'models/Message.php', 'models/Attachment.php', 'models/Notification.php',
    'install/SetupConfiguration.php', 'install/InstallDatabase.php', 'install/ReactionSchemaUpgrade.php',
    'controllers/ChatController.php', 'controllers/ApiController.php', 'controllers/ReportController.php'] as $file) {
    require_once $app . $file;
}

final class PollResponse extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly array $payload = []) {}
}

trait CapturePollResponse
{
    protected function json($data, $status = 200): never
    {
        throw new PollResponse($status, $data);
    }

    protected function view($view, $data = []): never
    {
        throw new PollResponse(200, $data);
    }
}

final class PollChatController extends ChatController { use CapturePollResponse; }
final class PollApiController extends ApiController { use CapturePollResponse; }
final class PollReportController extends ReportController { use CapturePollResponse; }

final class Auth
{
    public static int $viewer = 1;

    public static function requireAuth(): object
    {
        return self::user();
    }

    public static function csrfValidate(): void {}

    public static function user(): object
    {
        return Database::query('SELECT * FROM users WHERE id = ?', [self::$viewer])->fetch();
    }
}

final class WebPushService
{
    public static function sendForNotification(int $userId, string $type): void {}
}

function assertPoll(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function pollRoute(callable $action, int $status, array $params = [], array $post = []): array
{
    $_POST = $post;
    try {
        $action($params);
    } catch (PollResponse $response) {
        assertPoll($response->status === $status, 'Unexpected route status ' . $response->status . ': ' . json_encode($response->payload));
        return $response->payload;
    }
    throw new RuntimeException('Expected a captured route response.');
}

$db = Database::getInstance();
assertPoll($db->query('SHOW TABLES')->fetchAll() === [], 'The poll fixture needs an empty database.');
$storage = sys_get_temp_dir() . '/poll-timeline-' . bin2hex(random_bytes(8));
assertPoll(mkdir($storage, 0700), 'Could not create fixture storage.');
define('STORAGE_FILESYSTEM_ROOT', $storage);
(new InstallDatabase($storage))->install([
    'url' => 'https://polls.example.test',
    'database' => ['host' => DB_HOST, 'name' => DB_NAME, 'user' => DB_USER, 'password' => DB_PASS],
], 'fixtureadmin', 'admin@example.test', 'fixture-only-poll-password');
$db->exec("INSERT INTO users (id, username, email, password, user_number) VALUES
    (2, 'voter', 'voter@example.test', 'fixture-disabled', '1000000000000002'),
    (3, 'reader', 'reader@example.test', 'fixture-disabled', '1000000000000003')");
$db->exec("INSERT INTO chats (id, chat_number, type, created_by, non_member_visibility) VALUES
    (1, '1000000000000001', 'group', 1, 'none'), (2, '1000000000000002', 'group', 1, 'none')");
$db->exec('INSERT INTO chat_members (chat_id, user_id) VALUES (1, 1), (1, 2), (2, 1)');
$db->exec("INSERT INTO messages (chat_id, user_id, content, created_at) VALUES
    (1, 1, 'Before', '2020-01-01 10:00:00'), (1, 1, 'After', '2020-01-01 12:00:00')");

$chat = new PollChatController();
$api = new PollApiController();
$report = new PollReportController();
$history = ['chat_id' => 1];
$show = ['chat_number' => '1000-0000-0000-0001'];
$question = '<Market> or "garden"?';

if (in_array($argv[1] ?? '', ['upgrade', 'partial'], true)) {
    if ($db->query("SHOW COLUMNS FROM messages LIKE 'poll_id'")->fetch()) {
        $db->exec('ALTER TABLE messages DROP FOREIGN KEY fk_messages_poll, DROP INDEX uniq_messages_poll');
        $db->exec('ALTER TABLE messages DROP COLUMN poll_id, DROP COLUMN poll_backfilled');
    }
    if ($argv[1] === 'partial') {
        $db->exec('ALTER TABLE messages ADD COLUMN poll_id BIGINT NULL DEFAULT NULL');
    }
    $db->exec("INSERT INTO polls (id, chat_id, creator_user_id, question, status, expires_at, expired_at, created_at)
        VALUES (10, 1, 1, 'Legacy question?', 'expired', '2020-01-01 11:15:00', '2020-01-01 11:15:00', '2020-01-01 11:00:00'),
               (20, 1, 1, 'Last old poll?', 'expired', '2020-01-01 13:15:00', '2020-01-01 13:15:00', '2020-01-01 13:00:00')");
    $db->exec("INSERT INTO poll_options (id, poll_id, option_text, sort_order) VALUES (11, 10, 'First', 1), (12, 10, 'Second', 2)");
    $db->exec('INSERT INTO poll_votes (poll_id, poll_option_id, user_id) VALUES (10, 12, 2)');
    $db->exec("INSERT INTO chat_system_events (chat_id, event_type, content, created_at)
        VALUES (1, 'poll_created', 'Legacy announcement', '2020-01-01 11:00:01')");

    Setting::set('database_version', '1.0.15');
    assertPoll(ReactionSchemaUpgrade::apply('1.0.15', '1.0.16') && Setting::get('database_version') === '1.0.16',
        'The shared upgrade must complete and advance the database version.');
    assertPoll((string)$db->query("SHOW INDEX FROM messages WHERE Key_name = 'uniq_messages_poll' AND Non_unique = 0")->fetchColumn() === 'messages'
        && (string)$db->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND CONSTRAINT_NAME = 'fk_messages_poll'")->fetchColumn() === 'SET NULL',
        'The shared upgrade must enforce the same unique key and foreign key as a fresh installation.');
    $db->exec('UPDATE chat_members SET last_seen_message_id = 1 WHERE chat_id = 1 AND user_id = 2');
    Auth::$viewer = 2;
    $chats = pollRoute($api->getChats(...), 200)['chats'];
    assertPoll((int)$chats[0]->unread_count === 1, 'Only the actual unread message should count before polling.');
    pollRoute($api->getMessages(...), 200, $history);
    $cursor = $db->query('SELECT last_seen_message_id FROM chat_members WHERE chat_id = 1 AND user_id = 2')->fetchColumn();
    assertPoll((int)$cursor === 2, 'The chronological last legacy poll must not advance or stall the real message cursor.');
    $chats = pollRoute($api->getChats(...), 200)['chats'];
    assertPoll((int)$chats[0]->unread_count === 0, 'Legacy polls must not leave the sidebar unread after polling.');
    $initial = pollRoute($chat->show(...), 200, $show);
    assertPoll($initial['firstUnseenMessageId'] === 0
        && array_column($initial['messages'], 'content') === ['Before', 'Legacy question?', 'After', 'Last old poll?'],
        'Initial history must place the legacy poll by original time without its old creation notice.');
    $legacy = $initial['messages'][1];
    assertPoll((int)$legacy->user_id === 1 && $legacy->created_at === '2020-01-01 11:00:00'
        && $legacy->poll->status === 'expired' && (int)$legacy->poll->total_votes === 1
        && $legacy->poll->options[1]->voters === ['voter'] && !$legacy->poll->can_expire
        && $legacy->poll->options[1]->selected_by_current_user && !isset($legacy->poll_backfilled),
        'The expired legacy poll must retain its author, timestamp and results.');
    PollTimelineUpgrade::apply($db);
    assertPoll((int)$db->query('SELECT COUNT(*) FROM messages WHERE poll_id = 10')->fetchColumn() === 1,
        'Re-entering the backfill must preserve one message per poll.');
    $_GET = ['msg' => $legacy->id];
    $anchor = pollRoute($chat->show(...), 200, $show);
    assertPoll((int)$anchor['historyAnchor'] === (int)$legacy->id && end($anchor['messages'])->poll->status === 'expired',
        'A native message permalink must carry the old poll.');
    echo "Poll timeline {$argv[1]} checks passed.\n";
    exit;
}

$draft = [
    'chat_id' => '1', 'question' => $question, 'options' => ['Market', 'Garden'], 'expiry' => '1h',
];
$db->exec('ALTER TABLE messages ADD CONSTRAINT chk_fixture_reject_poll CHECK (content <> ' . $db->quote($question) . ')');
pollRoute($chat->createGroupPoll(...), 500, post: $draft);
assertPoll((int)$db->query('SELECT COUNT(*) FROM polls')->fetchColumn() === 0
    && (int)$db->query('SELECT COUNT(*) FROM poll_options')->fetchColumn() === 0,
    'Poll and options must roll back if the new message cannot be written.');
$dropCheck = stripos((string)$db->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') === false ? 'DROP CHECK' : 'DROP CONSTRAINT';
$db->exec("ALTER TABLE messages $dropCheck chk_fixture_reject_poll");
$created = pollRoute($chat->createGroupPoll(...), 200, post: $draft);
pollRoute($chat->createGroupPoll(...), 409, post: $draft);
$pollId = (int)$created['active_poll']->id;
$beforePin = pollRoute($api->getMessages(...), 200, $history);
$message = end($beforePin['messages']);
assertPoll($beforePin['pinned_message'] === null && isset($message->poll) && (int)$message->poll->id === $pollId
    && $message->content === $question && (int)$message->user_id === 1 && !isset($message->poll->creator_email),
    'A new poll must be an unpinned native message carrying the safe poll payload.');
$messageId = (int)$message->id;
$link = ['chat_id' => '1', 'message_id' => (string)$messageId];
pollRoute($chat->editMessage(...), 403, post: $link + ['content' => 'A contradictory question']);
pollRoute($chat->deleteMessage(...), 403, post: $link);
assertPoll((int)$db->query("SELECT COUNT(*) FROM chat_system_events WHERE event_type = 'poll_created'")->fetchColumn() === 0,
    'Native poll creation must not emit a duplicate announcement.');
$pin = pollRoute($api->pinMessage(...), 200, post: $link)['pinned_message'];
assertPoll((int)$pin->id === $messageId && (int)$pin->poll->id === $pollId, 'The native pin must return the poll message.');
$initialPin = pollRoute($chat->show(...), 200, $show)['pinnedMessage'];
assertPoll((int)$initialPin->id === $messageId && (int)$initialPin->poll->id === $pollId,
    'The initial page must carry the same pinned poll as the API.');

Auth::$viewer = 2;
$chats = pollRoute($api->getChats(...), 200)['chats'];
assertPoll((int)$chats[0]->unread_count === 3, 'New poll messages must count as unread like other new messages.');
pollRoute($api->pinMessage(...), 403, post: $link);
$reportInput = ['target_type' => 'message', 'target_id' => (string)$messageId, 'reason' => 'Fixture report'];
pollRoute($report->submit(...), 200, post: $reportInput);
$chatReportInput = ['target_type' => 'chat', 'target_id' => '1', 'reason' => 'Fixture conversation report'];
pollRoute($report->submit(...), 200, post: $chatReportInput);
pollRoute($chat->voteGroupPoll(...), 200, post: [
    'chat_id' => '1', 'poll_id' => (string)$pollId, 'option_id' => (string)$message->poll->options[1]->id,
]);
$_SERVER['HTTP_X_CAUSETTE_TIMELINE'] = $beforePin['timeline_revision'];
$voted = pollRoute($api->getMessages(...), 200, $history);
unset($_SERVER['HTTP_X_CAUSETTE_TIMELINE']);
assertPoll($voted['pinned_message']->poll->user_has_voted && end($voted['messages'])->poll->options[1]->vote_count === 1,
    'A vote must update both projections and change the timeline revision.');

Auth::$viewer = 3;
pollRoute($api->getMessages(...), 403, $history);
pollRoute($report->submit(...), 404, post: $reportInput);
pollRoute($chat->createGroupPoll(...), 403, post: $draft);
assertPoll((int)$db->query("SELECT COUNT(*) FROM reports WHERE target_type = 'message'")->fetchColumn() === 1,
    'Only the authorized reader must create a report.');
$db->exec("UPDATE chats SET non_member_visibility = 'requestable' WHERE id = 1");
$preview = pollRoute($chat->show(...), 200, $show);
assertPoll($preview['messages'] === [] && $preview['pinnedMessage'] === null && $preview['activePoll'] === null,
    'Requestable previews must not reveal poll data.');
$db->exec("UPDATE chats SET non_member_visibility = 'public' WHERE id = 1");
$public = pollRoute($api->getMessages(...), 200, $history);
assertPoll(isset($public['pinned_message']->poll) && !$public['pinned_message']->poll->can_expire,
    'Public readers can see the pin without moderation permissions.');
pollRoute($report->submit(...), 200, post: $chatReportInput);
assertPoll((int)$db->query("SELECT COUNT(*) FROM reports WHERE target_type = 'chat' AND target_id = 1")->fetchColumn() === 2,
    'A member and a public reader can report the conversation.');

Auth::$viewer = 1;
pollRoute($api->pinMessage(...), 404, post: ['chat_id' => '2'] + $link);
pollRoute($chat->expireGroupPoll(...), 200, post: ['chat_id' => '1', 'poll_id' => (string)$pollId]);
$closed = pollRoute($api->getMessages(...), 200, $history);
assertPoll($closed['active_poll'] === null && $closed['pinned_message']->poll->status === 'expired'
    && $closed['pinned_message']->poll->total_votes === 1, 'Closing a pin must retain the poll and its results.');
pollRoute($api->unpinMessage(...), 200, post: $link);
$initial = pollRoute($chat->show(...), 200, $show);
assertPoll($initial['pinnedMessage'] === null && in_array($messageId, array_column($initial['messages'], 'id')),
    'Unpinning must leave the poll in the initial timeline.');
echo "Poll timeline route checks passed.\n";
