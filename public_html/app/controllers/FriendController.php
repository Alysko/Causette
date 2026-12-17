<?php

use Causette\Accounts\FriendshipScope;
use Causette\Localization\DisplayPreferences;

require_once __DIR__ . '/../core/FriendshipScope.php';

class FriendController extends Controller {
    public function saveScope(): void
    {
        $viewer = Auth::requireAuth();
        Auth::csrfValidate(403);
        $scope = $_POST['scope'] ?? null;
        $saved = is_string($scope) && FriendshipScope::save((int)$viewer->id, $scope);
        $this->flash($saved ? 'success' : 'error', $saved ? 'friendship_scope_saved' : 'friendship_scope_invalid');
        if (($_POST['origin'] ?? null) === 'settings') {
            $this->redirect('/settings');
        }
        $this->redirect('/#friendship-scope');
    }

    public function sendRequest() {
        Auth::requireAuth();
        Auth::csrfValidate();
        $user = Auth::user();
        $userId = $user->id;
        $submittedNumber = $_POST['user_number'] ?? null;
        if (!is_string($submittedNumber) || !preg_match('/\A(?:[0-9]{16}|[0-9]{4}(?:-[0-9]{4}){3})\z/', $submittedNumber)) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_user')], 400);
        }

        $targetNumber = str_replace('-', '', $submittedNumber);
        $target = User::findByUserNumber($targetNumber);
        if (!$target) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_user')], 400);
        }

        if ((int)$target->id === (int)$userId) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.you_cannot_send_a_friend_request_to_yourself')], 400);
        }

        if (!FriendshipScope::request((int)$userId, (int)$target->id)) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.friend_relationship_already_exists')], 409);
        }

        $locale = DisplayPreferences::localeForRecipient((int) $target->id);
        Notification::create(
            $target->id,
            'friend_request',
            $locale->text('notifications.friend_request_title'),
            $locale->text('notifications.friend_request_message', ['username' => $user->username]),
            '/?tab=requests&requests=incoming',
        );
        $this->json(['success' => true]);
    }

    public function acceptRequest() {
        Auth::requireAuth();
        Auth::csrfValidate();
        $user = Auth::user();
        $userId = $user->id;
        $requesterId = (int)($_POST['requester_id'] ?? 0);

        if ($requesterId <= 0) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_requester')], 400);
        }

        [$updated, $chat] = FriendshipScope::atomic(static function () use ($userId, $requesterId): array {
            $updated = Database::query(
                "UPDATE friends SET status = 'accepted' WHERE friend_id = ? AND user_id = ? AND status = 'pending'",
                [$userId, $requesterId]
            )->rowCount() === 1;
            $accepted = $updated || Database::query(
                "SELECT id FROM friends WHERE friend_id = ? AND user_id = ? AND status = 'accepted'",
                [$userId, $requesterId]
            )->fetch();
            return [$updated, $accepted ? Chat::getOrCreatePersonalChat($userId, $userId, $requesterId) : null];
        });

        if (!$chat) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.request_not_found')], 404);
        }

        if ($updated) {
            $locale = DisplayPreferences::localeForRecipient($requesterId);
            Notification::create(
                $requesterId,
                'friend_request_accepted',
                $locale->text('notifications.friend_request_accepted_title'),
                $locale->text('notifications.friend_request_accepted_message', ['username' => $user->username]),
                '/u/' . User::formatUserNumber($user->user_number),
            );
        }

        $this->json(['success' => true, 'chat_number' => $chat->chat_number]);
    }

    public function cancelRequest() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $userId = (int)Auth::user()->id;
        $targetUserId = (int)($_POST['target_user_id'] ?? 0);

        if ($targetUserId <= 0 || $targetUserId === $userId) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_request_target')], 400);
        }

        $result = FriendshipScope::atomic(static fn() => Database::query(
            "UPDATE friends SET status = 'rejected', auto_excluded = 1 WHERE user_id = ? AND friend_id = ? AND status = 'pending'",
            [$userId, $targetUserId],
        )->rowCount());

        if ($result <= 0) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.request_not_found_or_already_accepted')], 404);
        }

        $this->json(['success' => true]);
    }

    public function unfriend() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $userId = (int)Auth::user()->id;
        $targetUserId = (int)($_POST['user_id'] ?? 0);

        if ($targetUserId <= 0 || $targetUserId === $userId) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_user')], 400);
        }

        if (!FriendshipScope::unfriend($userId, $targetUserId)) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.friendship_not_found')], 404);
        }

        $this->json(['success' => true]);
    }

    public function openChat(): void
    {
        $viewer = Auth::requireAuth();
        Auth::csrfValidate(403);
        $userId = (int)$viewer->id;
        $peerId = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($peerId === false || $peerId === $userId) {
            ErrorHandler::abort(400);
        }
        $chat = FriendshipScope::atomic(static function () use ($userId, $peerId) {
            $friendship = Database::query(
                "SELECT f.id FROM friends f JOIN users peer ON peer.id = ? AND peer.is_banned = 0
                 WHERE f.status = 'accepted' AND ((f.user_id = ? AND f.friend_id = ?) OR (f.user_id = ? AND f.friend_id = ?))",
                [$peerId, $userId, $peerId, $peerId, $userId],
            )->fetchColumn();
            return $friendship ? Chat::getOrCreatePersonalChat($userId, $userId, $peerId) : null;
        });
        if (!$chat) {
            ErrorHandler::abort(403);
        }
        $this->redirect('/c/' . User::formatUserNumber($chat->chat_number));
    }

    public function toggleFavorite() {
        Auth::requireAuth();
        Auth::csrfValidate();

        $userId = (int)Auth::user()->id;
        $targetUserId = (int)($_POST['user_id'] ?? 0);
        $makeFavorite = (int)($_POST['favorite'] ?? 0) === 1;

        if ($targetUserId <= 0 || $targetUserId === $userId) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.invalid_user')], 400);
        }

        $isFavorite = FriendshipScope::atomic(static function () use ($userId, $targetUserId, $makeFavorite): ?bool {
            $friendship = Database::query(
                "SELECT id FROM friends
                 WHERE ((user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?))
                   AND status = 'accepted'
                 LIMIT 1",
                [$userId, $targetUserId, $targetUserId, $userId]
            )->fetch();
            if (!$friendship) {
                return null;
            }
            if ($makeFavorite) {
                Database::query(
                    'INSERT IGNORE INTO friend_favorites (user_id, favorite_user_id) VALUES (?, ?)',
                    [$userId, $targetUserId]
                );
            } else {
                Database::query(
                    'DELETE FROM friend_favorites WHERE user_id = ? AND favorite_user_id = ?',
                    [$userId, $targetUserId]
                );
            }
            return $makeFavorite;
        });

        if ($isFavorite === null) {
            $this->json(['error' => \Causette\Localization\Locale::current()->text('response.only_accepted_friends_can_be_favorited')], 403);
        }

        $this->json(['success' => true, 'is_favorite' => $isFavorite]);
    }
}
