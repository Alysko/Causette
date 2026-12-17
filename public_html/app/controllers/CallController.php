<?php

use Causette\Localization\DisplayPreferences;
use Causette\Localization\Locale;
use Causette\Calls\CallConversation;
use Causette\Calls\CallHistoryText;
use Causette\Calls\CallSignals;
use Causette\Calls\CallTurnConfiguration;

require_once __DIR__ . '/../core/CallSignals.php';
require_once __DIR__ . '/../core/CallHistoryText.php';
require_once __DIR__ . '/../core/CallTurnConfiguration.php';

class CallController extends Controller {
    private const CALL_USER_LIMIT = 99;

    private function callError(string $key, int $status): void {
        $this->json(['error' => Locale::current()->text('calls.' . $key)], $status);
    }

    private function supportsSystemEvents(): bool {
        static $supports = null;
        if ($supports !== null) {
            return $supports;
        }

        $result = Database::query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chat_system_events'"
        )->fetchColumn();

        $supports = ((int)$result) > 0;
        return $supports;
    }

    private function getActiveParticipantCount(int $callId): int {
        return (int)Database::query(
            "SELECT COUNT(DISTINCT cp.user_id)
             FROM call_participants cp
             JOIN calls c ON c.id = cp.call_id
             JOIN chat_members cm ON cm.chat_id = c.chat_id AND cm.user_id = cp.user_id
             JOIN users u ON u.id = cp.user_id AND COALESCE(u.is_banned, 0) = 0
             WHERE cp.call_id = ? AND cp.left_at IS NULL",
            [$callId]
        )->fetchColumn();
    }

    private function isUserActivelyInCall(int $callId, int $userId): bool {
        $count = (int)Database::query(
            "SELECT COUNT(*)
             FROM call_participants
             WHERE call_id = ?
               AND user_id = ?
               AND left_at IS NULL",
            [$callId, $userId]
        )->fetchColumn();

        return $count > 0;
    }

    private function closeEmptyGroupCall(int $callId): bool {
        $closed = Database::query(
            "UPDATE calls SET status = 'ended', ended_at = CURRENT_TIMESTAMP
             WHERE id = ? AND status = 'active' AND NOT EXISTS (
                 SELECT 1 FROM call_participants cp
                 JOIN chat_members cm ON cm.chat_id = calls.chat_id AND cm.user_id = cp.user_id
                 JOIN users u ON u.id = cp.user_id AND COALESCE(u.is_banned, 0) = 0
                 WHERE cp.call_id = calls.id AND cp.left_at IS NULL
             )",
            [$callId],
        )->rowCount() > 0;
        if ($closed) {
            Database::query(
                "UPDATE call_participants SET left_at = CURRENT_TIMESTAMP WHERE call_id = ? AND left_at IS NULL",
                [$callId],
            );
        }
        return $closed;
    }

    private function isUserInJoinedActiveCall(int $userId, int $excludeChatId = 0): bool {
        if ($userId <= 0) {
            return false;
        }

        $params = [$userId];
        $excludeChatFilter = '';
        if ($excludeChatId > 0) {
            $excludeChatFilter = ' AND c.chat_id != ?';
            $params[] = $excludeChatId;
        }

        $count = (int)Database::query(
            "SELECT COUNT(*)
             FROM calls c
             JOIN chats ch ON ch.id = c.chat_id
             JOIN call_participants cp ON cp.call_id = c.id
             JOIN chat_members cm ON cm.chat_id = c.chat_id AND cm.user_id = cp.user_id
             WHERE c.status = 'active'
               AND cp.user_id = ?
               AND cp.left_at IS NULL" . CallConversation::liveFilter() . $excludeChatFilter,
            $params
        )->fetchColumn();

        return $count > 0;
    }

    private function upsertActiveParticipant(int $callId, int $userId, int $video = 0): void {
        $active = Database::query(
            "SELECT id
             FROM call_participants
             WHERE call_id = ?
               AND user_id = ?
               AND left_at IS NULL
             ORDER BY id DESC
             LIMIT 1",
            [$callId, $userId]
        )->fetch();

        if ($active) {
            $activeId = (int)$active->id;
            Database::query(
                "UPDATE call_participants
                 SET joined_at = CURRENT_TIMESTAMP,
                     left_at = NULL,
                     video = ?
                 WHERE id = ?",
                [$video, $activeId]
            );

            Database::query(
                "UPDATE call_participants
                 SET left_at = COALESCE(left_at, NOW())
                 WHERE call_id = ?
                   AND user_id = ?
                   AND left_at IS NULL
                   AND id != ?",
                [$callId, $userId, $activeId]
            );
            return;
        }

        Database::query(
            "INSERT INTO call_participants (call_id, user_id, video) VALUES (?, ?, ?)",
            [$callId, $userId, $video]
        );
    }

    private function isPersonalChatPeerBanned(int $chatId, int $userId): bool {
        $chat = Database::query("SELECT id, type FROM chats WHERE id = ?", [$chatId])->fetch();
        if (!$chat || Chat::isGroupType($chat->type ?? null)) {
            return false;
        }

        $peer = Database::query(
            "SELECT u.is_banned
             FROM chat_members cm
             JOIN users u ON u.id = cm.user_id
             WHERE cm.chat_id = ? AND cm.user_id != ?
             LIMIT 1",
            [$chatId, $userId]
        )->fetch();

        return (int)($peer->is_banned ?? 0) === 1;
    }

    private function formatCallDuration(int $durationSeconds): string {
        $safeDuration = max(0, $durationSeconds);
        $minutes = intdiv($safeDuration, 60);
        $seconds = $safeDuration % 60;
        return $minutes . ':' . str_pad((string)$seconds, 2, '0', STR_PAD_LEFT);
    }

    private function appendCallHistoryMessage(int $callId): void {
        $call = Database::query(
            "SELECT c.id,
                    c.chat_id,
                    ch.type AS chat_type,
                    c.started_by,
                    c.started_at,
                    c.ended_at,
                    u.username AS starter_username,
                    (
                        SELECT u2.username
                        FROM chat_members cm
                        JOIN users u2 ON u2.id = cm.user_id
                        WHERE cm.chat_id = c.chat_id
                          AND cm.user_id != c.started_by
                        ORDER BY cm.joined_at ASC
                        LIMIT 1
                    ) AS callee_username,
                    (SELECT COUNT(DISTINCT cp.user_id)
                     FROM call_participants cp
                     WHERE cp.call_id = c.id) AS participant_total
             FROM calls c
             JOIN chats ch ON ch.id = c.chat_id
             JOIN users u ON u.id = c.started_by
             WHERE c.id = ?",
            [$callId]
        )->fetch();

        if (!$call) {
            return;
        }

        $participantTotal = max(0, (int)($call->participant_total ?? 0));
        $durationSeconds = 0;

        if ($participantTotal > 1) {
            $startedAt = strtotime((string)($call->started_at ?? ''));
            $endedAt = strtotime((string)($call->ended_at ?? ''));
            if ($startedAt !== false && $endedAt !== false) {
                $durationSeconds = max(0, $endedAt - $startedAt);
            }
        }

        $isGroupCall = Chat::isGroupType($call->chat_type ?? null);
        $parameters = [
            'caller' => trim((string)($call->starter_username ?? '')),
            'duration' => $this->formatCallDuration($durationSeconds),
        ];
        if (!$isGroupCall) {
            $parameters['callee'] = trim((string)($call->callee_username ?? ''));
        }
        $this->recordCallEvent(
            (int)$call->chat_id,
            (int)$call->started_by,
            $isGroupCall ? 'call_group_completed' : 'call_completed',
            $parameters,
        );
    }

    private function appendPrivateCallDeclinedMessage(int $chatId, int $declinerUserId): void {
        if ($chatId <= 0 || $declinerUserId <= 0) {
            return;
        }

        $chatType = Database::query("SELECT type FROM chats WHERE id = ?", [$chatId])->fetchColumn();
        if (Chat::isGroupType($chatType)) {
            return;
        }

        $declinerUsername = trim((string)Database::query("SELECT username FROM users WHERE id = ?", [$declinerUserId])->fetchColumn());
        $this->recordCallEvent($chatId, $declinerUserId, 'call_declined', ['name' => $declinerUsername]);
    }

    private function appendGroupCallPresenceMessage(int $chatId, int $userId, string $action): void {
        if ($chatId <= 0 || $userId <= 0) {
            return;
        }

        if (!in_array($action, ['joined', 'left'], true)) {
            return;
        }

        $chatType = Database::query("SELECT type FROM chats WHERE id = ?", [$chatId])->fetchColumn();
        if (!Chat::isGroupType($chatType)) {
            return;
        }

        $username = trim((string)Database::query("SELECT username FROM users WHERE id = ?", [$userId])->fetchColumn());
        $this->recordCallEvent($chatId, $userId, $action === 'joined' ? 'call_joined' : 'call_left', ['name' => $username]);
    }

    private function recordCallEvent(int $chatId, int $userId, string $eventType, array $parameters): void {
        $content = CallHistoryText::encode($parameters);
        if ($this->supportsSystemEvents()) {
            Database::query(
                "INSERT INTO chat_system_events (chat_id, event_type, content) VALUES (?, ?, ?)",
                [$chatId, $eventType, $content]
            );
            return;
        }

        Database::query(
            "INSERT INTO messages (chat_id, user_id, content) VALUES (?, ?, ?)",
            [$chatId, $userId, CallHistoryText::localize($eventType, $content)]
        );
    }

    public function startCall() {
        Auth::requireAuth();
        Auth::csrfValidate();
        $chatId = CallSignals::id($_POST['chat_id'] ?? null, 1);
        $userId = (int) Auth::user()->id;

        if ($chatId === null) {
            $this->callError('invalid_chat', 400);
            return;
        }

        $connection = Database::getInstance();
        $connection->beginTransaction();
        try {
            // Serialize creation in a conversation and concurrent joins by one account.
            $chat = CallConversation::lock($chatId);
            if (!CallConversation::isLive($chat)) {
                $connection->rollBack();
                $this->callError('chat_not_found', 404);
                return;
            }

            Database::query("SELECT id FROM users WHERE id = ? FOR UPDATE", [$userId])->fetch();
            $member = Database::query(
                "SELECT id FROM chat_members WHERE chat_id = ? AND user_id = ?",
                [$chatId, $userId],
            )->fetch();
            if (!$member) {
                $connection->rollBack();
                $this->callError('access_denied', 403);
                return;
            }

            if ($this->isPersonalChatPeerBanned($chatId, $userId)) {
                $connection->rollBack();
                $this->callError('cannot_call_banned_user', 403);
                return;
            }

            if ($this->isUserInJoinedActiveCall($userId, $chatId)) {
                $connection->rollBack();
                $this->callError('already_in_another_call', 409);
                return;
            }

            $group = Chat::isGroupType($chat->type ?? null);
            $activeCall = Database::query(
                "SELECT id, started_by FROM calls WHERE chat_id = ? AND status = 'active'
                 ORDER BY id DESC LIMIT 1 FOR UPDATE",
                [$chatId],
            )->fetch();
            if ($activeCall && $group && $this->closeEmptyGroupCall((int) $activeCall->id)) {
                $activeCall = null;
            }

            $joinedExisting = (bool) $activeCall;
            if ($joinedExisting) {
                $callId = (int) $activeCall->id;
                $wasAlreadyActive = $this->isUserActivelyInCall($callId, $userId);
                if (!$wasAlreadyActive && $this->getActiveParticipantCount($callId) >= self::CALL_USER_LIMIT) {
                    $connection->rollBack();
                    $this->callError('call_participant_limit', 429);
                    return;
                }

                if (!$wasAlreadyActive && !$group && (int) $activeCall->started_by !== $userId) {
                    Database::query('UPDATE calls SET started_at = CURRENT_TIMESTAMP WHERE id = ?', [$callId]);
                }
            } else {
                Database::query("INSERT INTO calls (chat_id, started_by) VALUES (?, ?)", [$chatId, $userId]);
                $callId = $connection->lastInsertId();
                $wasAlreadyActive = false;
            }

            if (!$wasAlreadyActive) {
                $this->upsertActiveParticipant((int) $callId, $userId, 0);
                if ($group) {
                    $this->appendGroupCallPresenceMessage($chatId, $userId, 'joined');
                }
            }
            $connection->commit();
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }

        $response = ['call_id' => $callId, 'joined_existing' => $joinedExisting];
        $turn = CallTurnConfiguration::issueFor((int) $callId, $userId);
        if ($turn !== null) {
            header('Cache-Control: private, no-store');
            $response['turn'] = $turn;
        }
        $this->json($response);
    }

    public function signal() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $callId = CallSignals::id($_POST['call_id'] ?? null, 1);
        $toUserId = CallSignals::id($_POST['to_user_id'] ?? 0, 0);
        $userId = (int) Auth::user()->id;
        $type = $_POST['type'] ?? null;
        $packet = $_POST['data'] ?? null;
        $locale = Locale::current();
        if ($callId === null || $toUserId === null || $toUserId === $userId
            || !is_string($type) || !is_string($packet)) {
            $this->json(['error' => $locale->text('calls.invalid_signal')], 400);
            return;
        }
        if (strlen($packet) > CallSignals::MAX_PACKET_BYTES) {
            $this->json(['error' => $locale->text('calls.signal_too_large')], 413);
            return;
        }
        $decoded = CallSignals::decode($type, $packet, $toUserId);
        if ($decoded === null) {
            $this->json(['error' => $locale->text('calls.invalid_signal')], 400);
            return;
        }

        $error = CallSignals::store($callId, $userId, $toUserId, $type, $packet, $decoded);
        if ($error !== null) {
            $status = match ($error) {
                'call_not_found' => 404,
                'access_denied' => 403,
                'peer_not_joined' => 409,
                'signal_budget_exceeded' => 429,
                'signal_busy' => 503,
            };
            $response = ['error' => $locale->text('calls.' . $error)];
            if ($status === 503) {
                $response['retry_after_ms'] = 80;
            }
            $this->json($response, $status);
            return;
        }

        $this->json(['success' => true]);
    }

    public function declineCall() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $user = Auth::user();
        $this->changeCallState($user, 'decline');
    }

    private function declineActiveCall(object $call, object $chat, object $user): array {
        $callId = (int) $call->id;
        $userId = (int) $user->id;
        $chatId = (int) $chat->id;
        $isGroup = Chat::isGroupType($chat->type);
        $this->upsertActiveParticipant($callId, $userId, 0);

        $leaveStatement = Database::query(
            "UPDATE call_participants
             SET left_at = COALESCE(left_at, NOW())
             WHERE call_id = ?
               AND user_id = ?",
            [$callId, $userId]
        );

        if ($isGroup && $leaveStatement->rowCount() > 0) {
            $this->appendGroupCallPresenceMessage($chatId, $userId, 'left');
        }

        $ended = false;
        if (!$isGroup) {
            Database::query(
                "UPDATE call_participants
                 SET left_at = COALESCE(left_at, NOW())
                 WHERE call_id = ?
                   AND left_at IS NULL",
                [$callId]
            );

            $endStatement = Database::query(
                "UPDATE calls
                 SET status = 'ended',
                     ended_at = COALESCE(ended_at, NOW())
                 WHERE id = ?
                   AND status = 'active'",
                [$callId]
            );

            if ($endStatement->rowCount() > 0) {
                $ended = true;
                $this->appendPrivateCallDeclinedMessage($chatId, $userId);
            }
        }

        $starterId = (int) $call->started_by;
        $notifiedCaller = $starterId > 0 && $starterId !== $userId;
        if ($notifiedCaller) {
            $locale = DisplayPreferences::localeForRecipient($starterId);
            Notification::createInAppBatch([[
                $starterId,
                'call',
                $locale->text('notifications.call_declined_title'),
                $locale->text('notifications.call_declined_message', ['username' => (string) $user->username]),
                '/c/' . User::formatUserNumber((int) $chat->chat_number),
            ]]);
        }

        return ['success' => true, 'notified_caller' => $notifiedCaller, 'ended' => $ended];
    }

    public function endCall() {
        Auth::requireAuth();
        Auth::csrfValidate();
        $this->changeCallState(Auth::user(), 'end');
    }

    private function finishParticipation(object $call, object $chat, int $userId, bool $end): array {
        $callId = (int) $call->id;
        $leaveStatement = Database::query(
            "UPDATE call_participants
             SET left_at = CURRENT_TIMESTAMP
             WHERE call_id = ?
               AND user_id = ? AND left_at IS NULL",
            [$callId, $userId]
        );

        if (Chat::isGroupType($chat->type)) {
            if ($leaveStatement->rowCount() > 0) {
                $this->appendGroupCallPresenceMessage((int) $chat->id, $userId, 'left');
            }
            $ended = $this->closeEmptyGroupCall($callId);
            return $end ? ['success' => true, 'ended' => $ended] : ['success' => true];
        }

        if (!$end) {
            return ['success' => true];
        }

        $remainingParticipants = (int)Database::query(
            "SELECT COUNT(DISTINCT user_id)
             FROM call_participants
             WHERE call_id = ?
               AND left_at IS NULL",
            [$callId]
        )->fetchColumn();

        $ended = false;
        if ($remainingParticipants <= 1) {
            Database::query(
                "UPDATE call_participants
                 SET left_at = COALESCE(left_at, NOW())
                 WHERE call_id = ?
                   AND left_at IS NULL",
                [$callId]
            );

            $endStatement = Database::query(
                "UPDATE calls
                 SET status = 'ended',
                     ended_at = COALESCE(ended_at, NOW())
                 WHERE id = ?
                   AND status = 'active'",
                [$callId]
            );

            if ($endStatement->rowCount() > 0) {
                $ended = true;
                $this->appendCallHistoryMessage($callId);
            }
        }

        return ['success' => true, 'ended' => $ended];
    }

    public function leaveCall() {
        Auth::requireAuth();
        Auth::csrfValidate();
        $this->changeCallState(Auth::user(), 'leave');
    }

    private function changeCallState(object $user, string $action): void {
        $callId = CallSignals::id($_POST['call_id'] ?? null, 1);
        if ($callId === null) {
            $this->callError('invalid_call', 400);
            return;
        }

        $chatId = (int) Database::query(
            'SELECT chat_id FROM calls WHERE id = ?',
            [$callId]
        )->fetchColumn();
        if ($chatId <= 0) {
            if ($action === 'leave') {
                $this->json(['success' => true]);
                return;
            }
            $this->callError('call_not_found', 404);
            return;
        }

        $connection = Database::getInstance();
        $connection->beginTransaction();
        try {
            $chat = CallConversation::lock($chatId);
            $member = $chat !== null && Database::query(
                'SELECT 1 FROM chat_members WHERE chat_id = ? AND user_id = ?',
                [$chatId, (int) $user->id],
            )->fetchColumn();
            if (!$member) {
                $connection->rollBack();
                $this->callError('access_denied', 403);
                return;
            }

            $call = CallConversation::isLive($chat) ? Database::query(
                "SELECT id, started_by FROM calls WHERE id = ? AND chat_id = ? AND status = 'active' FOR UPDATE",
                [$callId, $chatId],
            )->fetch() : false;
            if (!$call) {
                $response = match ($action) {
                    'decline' => ['success' => true, 'notified_caller' => false, 'ended' => false],
                    'end' => ['success' => true, 'ended' => true],
                    'leave' => ['success' => true],
                };
            } else {
                $response = $action === 'decline'
                    ? $this->declineActiveCall($call, $chat, $user)
                    : $this->finishParticipation($call, $chat, (int) $user->id, $action === 'end');
            }
            $connection->commit();
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }

        if ($response['notified_caller'] ?? false) {
            $this->sendCallPush((int) $call->started_by, 'call');
        }
        $this->json($response);
    }

    private function sendCallPush(int $userId, string $type): void {
        try {
            WebPushService::sendForNotification($userId, $type);
        } catch (Throwable) {
            WebPushService::reportUnexpectedFailure();
        }
    }

    public function pokeMember() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $chatId = (int)($_POST['chat_id'] ?? 0);
        $targetUserId = (int)($_POST['target_user_id'] ?? 0);
        $user = Auth::user();
        $userId = (int)$user->id;

        if ($chatId <= 0 || $targetUserId <= 0) {
            $this->callError('invalid_poke', 400);
            return;
        }

        if ($targetUserId === $userId) {
            $this->callError('cannot_poke_self', 400);
            return;
        }

        $connection = Database::getInstance();
        $connection->beginTransaction();
        try {
            $error = $this->pokeActiveGroup($chatId, $targetUserId, $user);
            if ($error === null) {
                $connection->commit();
            }
        } finally {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
        }

        if ($error !== null) {
            $this->callError(...$error);
            return;
        }
        $this->sendCallPush($targetUserId, 'poke');
        $this->json(['success' => true]);
    }

    private function pokeActiveGroup(int $chatId, int $targetUserId, object $user): ?array {
        $chat = CallConversation::lock($chatId);
        if (!CallConversation::isLive($chat)) {
            return ['chat_not_found', 404];
        }
        if (!Chat::isGroupType($chat->type ?? null)) {
            return ['pokes_require_group', 400];
        }

        $userId = (int) $user->id;
        $isRequesterMember = Database::query(
            "SELECT id
             FROM chat_members
             WHERE chat_id = ?
               AND user_id = ?
             LIMIT 1",
            [$chatId, $userId]
        )->fetch();
        if (!$isRequesterMember) {
            return ['access_denied', 403];
        }

        $isTargetMember = Database::query(
            "SELECT id
             FROM chat_members
             WHERE chat_id = ?
               AND user_id = ?
             LIMIT 1",
            [$chatId, $targetUserId]
        )->fetch();
        if (!$isTargetMember) {
            return ['peer_not_in_group', 404];
        }

        $activeCall = Database::query(
            "SELECT id
             FROM calls
             WHERE chat_id = ?
               AND status = 'active'
             ORDER BY id DESC
             LIMIT 1",
            [$chatId]
        )->fetch();
        if (!$activeCall) {
            return ['no_active_group_call', 409];
        }

        $callId = (int)($activeCall->id ?? 0);
        if ($callId <= 0 || !$this->isUserActivelyInCall($callId, $userId)) {
            return ['join_before_poking', 409];
        }

        if ($this->isUserActivelyInCall($callId, $targetUserId)) {
            return ['peer_already_in_call', 409];
        }

        $locale = DisplayPreferences::localeForRecipient($targetUserId);
        $senderUsername = trim((string) ($user->username ?? ''));
        if ($senderUsername === '') {
            $senderUsername = $locale->text('notifications.someone');
        }

        Notification::createInAppBatch([[
            $targetUserId,
            'poke',
            $locale->text('notifications.call_poke_title'),
            $locale->text('notifications.call_poke_message', ['username' => $senderUsername]),
            '/c/' . User::formatUserNumber((int)$chat->chat_number) . '?join_call=1&join_source=poke&call_id=' . $callId,
        ]]);

        return null;
    }
}
