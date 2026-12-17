<?php
use Causette\Localization\Locale;
use Causette\Security\BrowserSession;
use Causette\Security\TrustedBrowser;
use Causette\Storage\AttachmentBudget;

require_once __DIR__ . '/../core/AttachmentBudget.php';
require_once __DIR__ . '/../core/TrustedBrowser.php';

class AdminUserController extends Controller {
    private const ADMIN_REAUTHENTICATION_WINDOW = 300;

    private function supportsChatTitle(): bool {
        static $supports = null;
        if ($supports !== null) {
            return $supports;
        }

        $result = Database::query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'chats' AND COLUMN_NAME = 'title'"
        )->fetchColumn();

        $supports = ((int)$result) > 0;
        return $supports;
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

    private function generateUniqueUserNumber(): string {
        do {
            $number = str_pad((string) random_int(0, 9999999999999999), 16, '0', STR_PAD_LEFT);
            $exists = (int)Database::query(
                "SELECT COUNT(*) FROM users WHERE user_number = ?",
                [$number]
            )->fetchColumn() > 0;
        } while ($exists);

        return $number;
    }

    private function createRetainedMessagesUserForDeletedUser(int $targetUserId): int {
        $targetUserId = (int)$targetUserId;
        if ($targetUserId <= 0) {
            return 0;
        }

        $usernameBase = 'deletedretained' . $targetUserId;
        $username = substr($usernameBase, 0, 32);
        $suffix = 1;
        while (Database::query("SELECT id FROM users WHERE username = ? LIMIT 1", [$username])->fetch()) {
            $suffixToken = (string)$suffix;
            $allowedBaseLength = max(1, 32 - strlen($suffixToken));
            $username = substr($usernameBase, 0, $allowedBaseLength) . $suffixToken;
            $suffix++;
        }

        $passwordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $userNumber = $this->generateUniqueUserNumber();
        $retainedEmail = 'deleted-retained-' . $userNumber . '@prologue.local.invalid';

        Database::query(
            "INSERT INTO users (username, email, password, user_number, presence_status, is_banned, role, email_verified_at)
             VALUES (?, ?, ?, ?, 'offline', 1, 'user', NOW())",
            [$username, $retainedEmail, $passwordHash, $userNumber]
        );

        return (int)Database::getInstance()->lastInsertId();
    }

    private function getPersonalChatsForDeletedUser(int $targetUserId): array {
        return Database::query(
            "SELECT c.id,
                    c.chat_number,
                    (SELECT cm2.user_id
                     FROM chat_members cm2
                     WHERE cm2.chat_id = c.id AND cm2.user_id != ?
                     ORDER BY cm2.joined_at ASC
                     LIMIT 1) AS other_user_id
             FROM chats c
             JOIN chat_members cm ON cm.chat_id = c.id
             WHERE cm.user_id = ?
               AND c.type IN ('personal', 'dm')",
            [$targetUserId, $targetUserId]
        )->fetchAll();
    }

    private function addDeletedUserNoticeToPersonalChat(int $chatId, string $chatNumber, int $fallbackUserId): void {
        $formattedChatNumber = User::formatUserNumber($chatNumber);
        $deleteUrl = '/c/' . $formattedChatNumber . '/delete';
        $notice = 'User deleted. ' . $deleteUrl;

        if ($this->supportsSystemEvents()) {
            Database::query(
                "INSERT INTO chat_system_events (chat_id, event_type, content) VALUES (?, 'user_deleted', ?)",
                [$chatId, $notice]
            );
            return;
        }

        if ($fallbackUserId > 0) {
            Database::query(
                "INSERT INTO messages (chat_id, user_id, content) VALUES (?, ?, ?)",
                [$chatId, $fallbackUserId, $notice]
            );
        }
    }

    private function transferChatOwnershipForDeletedUser(int $targetUserId, int $fallbackOwnerUserId, bool $includeGroupChats): void {
        $chatTypeFilter = $includeGroupChats
            ? "type IN ('personal', 'dm', 'group')"
            : "type IN ('personal', 'dm')";

        $chats = Database::query(
            "SELECT id
             FROM chats
             WHERE created_by = ?
               AND " . $chatTypeFilter,
            [$targetUserId]
        )->fetchAll();

        foreach ($chats as $chat) {
            $chatId = (int)($chat->id ?? 0);
            if ($chatId <= 0) {
                continue;
            }

            $nextOwnerId = (int)Database::query(
                "SELECT cm.user_id
                 FROM chat_members cm
                 WHERE cm.chat_id = ?
                   AND cm.user_id != ?
                 ORDER BY cm.joined_at ASC
                 LIMIT 1",
                [$chatId, $targetUserId]
            )->fetchColumn();

            if ($nextOwnerId <= 0) {
                $nextOwnerId = $fallbackOwnerUserId;
            }

            if ($nextOwnerId > 0 && $nextOwnerId !== $targetUserId) {
                Database::query("UPDATE chats SET created_by = ? WHERE id = ?", [$nextOwnerId, $chatId]);
            }
        }
    }

    private function requireAdminUser() {
        Auth::requireAuth();
        $user = Auth::user();
        if (!$user || strtolower((string)($user->role ?? '')) !== 'admin') {
            ErrorHandler::abort(403, 'Access denied');
        }

        return $user;
    }

    public function index() {
        $adminUser = $this->requireAdminUser();

        $users = Database::query(
            "SELECT id, username, user_number, avatar_filename, presence_status, last_active_at, role, is_banned, created_at
             FROM users
             WHERE id != ?
             ORDER BY username ASC",
            [(int)$adminUser->id]
        )->fetchAll();

        User::attachEffectiveStatusList($users);

        $this->view('users', [
            'user' => $adminUser,
            'users' => $users,
            'csrf' => $this->csrfToken()
        ]);
    }

    public function changeGroup() {
        $adminUser = $this->requireAdminUser();
        Auth::csrfValidate();
        $adminId = (int)$adminUser->id;

        $targetUserId = $this->managedUserId($adminId);
        $role = $_POST['role'] ?? null;
        $targetRole = is_string($role) ? strtolower(trim($role)) : '';
        if (!in_array($targetRole, ['user', 'admin'], true)) {
            $this->json(['error' => Locale::current()->text('response.invalid_role')], 400);
        }

        $outcome = $this->withAuthorizedAccounts($adminId, $targetUserId, static function (object $target) use ($targetRole): array {
            $targetId = (int)$target->id;
            if ($target->role !== $targetRole) {
                Database::query('UPDATE users SET role = ? WHERE id = ?', [$targetRole, $targetId]);
                self::revokeAccountBrowserTrust($targetId);
            }
            return [['success' => true, 'role' => $targetRole], 200];
        });
        $this->json(...$outcome);
    }

    private function managedUserId(int $adminId): int
    {
        $target = $_POST['user_id'] ?? null;
        $targetId = is_string($target) || is_int($target)
            ? filter_var($target, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($targetId === false || $targetId === $adminId) {
            $this->json(['error' => Locale::current()->text('response.invalid_user')], 400);
        }

        return $targetId;
    }

    private function recentAuthenticationToken(): ?string
    {
        $sessionToken = $_SESSION['auth_session_token'] ?? null;
        $authentication = $_SESSION['password_authentication'] ?? null;
        if (!is_string($sessionToken) || !is_array($authentication) || ($authentication['session_token'] ?? null) !== $sessionToken) {
            return null;
        }

        $checkedAt = $authentication['checked_at'] ?? null;
        $now = time();
        if (!is_int($checkedAt) || $checkedAt > $now || $checkedAt < $now - self::ADMIN_REAUTHENTICATION_WINDOW) {
            return null;
        }

        return $sessionToken;
    }

    private function reauthenticationRequired(): array
    {
        return [['error' => Locale::current()->text('ui.sign_in_again'), 'reauthentication_required' => true], 403];
    }

    private function withAuthorizedAccounts(int $adminId, int $targetId, callable $operation): array
    {
        if ($this->recentAuthenticationToken() === null) {
            return $this->reauthenticationRequired();
        }

        $connection = Database::getInstance();
        $connection->beginTransaction();
        try {
            // Share the account locks with session issuance and remember-cookie restoration.
            $accounts = array_column(Database::query(
                'SELECT id, username, user_number, role, is_banned FROM users WHERE id IN (?, ?) ORDER BY id FOR UPDATE',
                [$adminId, $targetId],
            )->fetchAll(), null, 'id');
            $administrator = $accounts[$adminId] ?? null;
            $sessionToken = $this->recentAuthenticationToken();
            if ($sessionToken === null) {
                $connection->rollBack();
                return $this->reauthenticationRequired();
            }
            if (($administrator->role ?? null) !== 'admin' || User::isBanned($administrator)
                || !BrowserSession::lockActive($adminId, $sessionToken)
            ) {
                $connection->rollBack();
                ErrorHandler::abort(403, 'Access denied');
            }
            if ($this->recentAuthenticationToken() === null) {
                $connection->rollBack();
                return $this->reauthenticationRequired();
            }
            $target = $accounts[$targetId] ?? null;
            if (!$target) {
                $connection->rollBack();
                return [['error' => Locale::current()->text('response.user_not_found')], 404];
            }

            $outcome = $operation($target);
            $connection->commit();
            return $outcome;
        } catch (Throwable $failure) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $failure;
        }
    }

    private static function revokeAccountBrowserTrust(int $accountId): void
    {
        User::deleteAllSessionsForUser($accountId);
        TrustedBrowser::revokeForAccount($accountId);
    }

    public function ban() {
        $adminId = (int)$this->requireAdminUser()->id;
        Auth::csrfValidate();
        $targetId = $this->managedUserId($adminId);
        $state = $_POST['is_banned'] ?? '1';
        if (!in_array($state, ['0', '1', 0, 1], true)) {
            $this->json(['error' => Locale::current()->text('response.invalid_status')], 400);
        }
        $isBanned = (int)$state;

        $outcome = $this->withAuthorizedAccounts($adminId, $targetId, static function (object $target) use ($isBanned): array {
            $targetId = (int)$target->id;
            if ($isBanned === 1) {
                Database::query('UPDATE users SET is_banned = 1, last_active_at = NULL WHERE id = ?', [$targetId]);
            } else {
                Database::query('UPDATE users SET is_banned = 0 WHERE id = ?', [$targetId]);
            }
            if ($isBanned === 1 || User::isBanned($target)) {
                self::revokeAccountBrowserTrust($targetId);
                ApiKey::expireAllForUser($targetId);
            }
            return [['success' => true, 'is_banned' => $isBanned], 200];
        });
        $this->json(...$outcome);
    }

    public function delete() {
        $adminId = (int)$this->requireAdminUser()->id;
        Auth::csrfValidate();

        $targetId = $this->managedUserId($adminId);
        $retention = $_POST['retain_messages'] ?? '0';
        if (!in_array($retention, ['0', '1', 0, 1], true)) {
            $this->json(['error' => Locale::current()->text('response.invalid_payload')], 400);
        }
        $retainMessages = (int)$retention === 1;
        if ($this->recentAuthenticationToken() === null) {
            $this->json(...$this->reauthenticationRequired());
        }

        $outcome = AttachmentBudget::locked(function () use ($targetId, $adminId, $retainMessages): array {
            $authorization = $this->withAuthorizedAccounts($adminId, $targetId, static fn (): array => [[], 200]);
            if ($authorization[1] !== 200) {
                return $authorization;
            }
            // Commit the bounded cleanup batch independently to preserve attachment
            // ownership records even when deleting the account must be retried.
            if (!Attachment::releaseForAccountDeletion($targetId, $retainMessages)) {
                return [['error' => Locale::current()->text('response.unable_to_delete_attachment')], 503];
            }
            return $this->withAuthorizedAccounts($adminId, $targetId, function (object $target) use ($adminId, $retainMessages): array {
                $this->deleteAccountRecords($target, $adminId, $retainMessages);
                return [['success' => true, 'retain_messages' => $retainMessages], 200];
            });
        }, [['error' => Locale::current()->text('browser.attachment_upload_busy')], 503]);
        $this->json(...$outcome);
    }

    private function deleteAccountRecords(object $targetUser, int $adminId, bool $retainMessages): void
    {
        $targetUserId = (int)$targetUser->id;
        $targetUsername = (string)($targetUser->username ?? 'deleted-user');

        $personalChats = $this->getPersonalChatsForDeletedUser($targetUserId);
        if ($this->supportsChatTitle()) {
            foreach ($personalChats as $personalChat) {
                $chatId = (int)($personalChat->id ?? 0);
                if ($chatId <= 0) {
                    continue;
                }

                Database::query("UPDATE chats SET title = ? WHERE id = ?", [$targetUsername, $chatId]);
            }
        }

        foreach ($personalChats as $personalChat) {
            $chatId = (int)($personalChat->id ?? 0);
            if ($chatId <= 0) {
                continue;
            }

            $chatNumber = (string)($personalChat->chat_number ?? '');
            $fallbackUserId = (int)($personalChat->other_user_id ?? 0);
            if ($chatNumber !== '' && preg_match('/^\d{16}$/', $chatNumber)) {
                $this->addDeletedUserNoticeToPersonalChat($chatId, $chatNumber, $fallbackUserId);
            }
        }

        $this->transferChatOwnershipForDeletedUser($targetUserId, $adminId, $retainMessages);
        self::revokeAccountBrowserTrust($targetUserId);

        Database::query("DELETE FROM reports WHERE reporter_id = ?", [$targetUserId]);
        Database::query("DELETE FROM call_participants WHERE user_id = ?", [$targetUserId]);
        ApiKey::deleteAllForUser($targetUserId);

        $retainedMessagesUserId = 0;
        if ($retainMessages) {
            $retainedMessagesUserId = $this->createRetainedMessagesUserForDeletedUser($targetUserId);
            $this->retainAccountAttachments($targetUser, $retainedMessagesUserId);

            Database::query(
                "UPDATE messages SET user_id = ? WHERE user_id = ?",
                [$retainedMessagesUserId, $targetUserId]
            );
            Database::query(
                'UPDATE thread_replies SET user_id = ? WHERE user_id = ?',
                [$retainedMessagesUserId, $targetUserId]
            );
            Database::query(
                "UPDATE calls SET started_by = ? WHERE started_by = ?",
                [$retainedMessagesUserId, $targetUserId]
            );
        } else {
            Database::query("DELETE FROM calls WHERE started_by = ?", [$targetUserId]);
            Database::query(
                "DELETE FROM calls WHERE chat_id IN (SELECT id FROM chats WHERE created_by = ? AND type = 'group')",
                [$targetUserId]
            );
            Database::query("DELETE FROM messages WHERE user_id = ?", [$targetUserId]);
            Database::query("DELETE FROM chats WHERE created_by = ? AND type = 'group'", [$targetUserId]);
        }

        Database::query("DELETE FROM users WHERE id = ?", [$targetUserId]);

        if ($retainMessages && $retainedMessagesUserId > 0 && $targetUsername !== '') {
            try {
                Database::query(
                    "UPDATE users SET username = ? WHERE id = ?",
                    [$targetUsername, $retainedMessagesUserId]
                );
            } catch (Throwable $renameException) {
            }
        }
    }

    private function retainAccountAttachments(object $target, int $retainedId): void
    {
        $attachments = Database::query(
            "UPDATE attachments SET user_id = ? WHERE user_id = ? AND status = 'submitted' AND message_id IS NOT NULL",
            [$retainedId, (int)$target->id],
        );
        if ($attachments->rowCount() > 0) {
            // The disabled owner keeps the physical directory and logical URLs without moving bytes.
            Database::query('UPDATE users SET user_number = ? WHERE id = ?', [$this->generateUniqueUserNumber(), (int)$target->id]);
            Database::query('UPDATE users SET user_number = ? WHERE id = ?', [(string)$target->user_number, $retainedId]);
        }
    }
}
