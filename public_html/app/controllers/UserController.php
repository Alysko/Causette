<?php
class UserController extends Controller {
    public function profile($params) {
        Auth::requireAuth();
        $currentUserId = Auth::user()->id;
        $formattedNumber = (string)($params['user_number'] ?? '');
        if (!preg_match('/^\d{4}-\d{4}-\d{4}-\d{4}$/', $formattedNumber)) {
            $this->flash('error', 'user_not_found');
            $this->redirect('/');
        }

        $profile = User::findByUserNumber(str_replace('-', '', $formattedNumber));
        if (!$profile) {
            $this->flash('error', 'user_not_found');
            $this->redirect('/');
        }

        User::attachEffectiveStatus($profile);

                $friendCount = (int)Database::query(
                        "SELECT COUNT(*)
                         FROM friends
                         WHERE status = 'accepted'
                             AND (user_id = ? OR friend_id = ?)",
                        [$profile->id, $profile->id]
                )->fetchColumn();

        $friendshipStatus = null;
        $friendshipDirection = null;
        $personalChatNumber = null;
        $isFavorite = false;
        $canReactToPosts = (int)$profile->id === (int)$currentUserId;
        if ((int)$profile->id !== (int)$currentUserId) {
            $friendship = Database::query(
                "SELECT user_id, friend_id, status, auto_by_user, auto_by_friend FROM friends
                 WHERE ((user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?))
                    AND NOT (status = 'rejected' AND auto_excluded = 1)
                 LIMIT 1",
                [$currentUserId, $profile->id, $profile->id, $currentUserId]
            )->fetch();
            $friendshipStatus = $friendship->status ?? null;
            $canReactToPosts = ($friendshipStatus ?? null) === 'accepted';
            if ($friendship) {
                $friendshipDirection = ((int)$friendship->user_id === (int)$currentUserId) ? 'outgoing' : 'incoming';
                if (($friendshipStatus ?? null) === 'accepted') {
                    $automatic = (int)$friendship->auto_by_user === 1 || (int)$friendship->auto_by_friend === 1;
                    $chat = $automatic ? Chat::findPersonalChatBetween($currentUserId, $profile->id)
                        : Chat::getOrCreatePersonalChat($currentUserId, $currentUserId, $profile->id);
                    $personalChatNumber = $chat ? User::formatUserNumber($chat->chat_number) : null;
                    $isFavorite = (int)Database::query(
                        "SELECT COUNT(*) FROM friend_favorites WHERE user_id = ? AND favorite_user_id = ?",
                        [$currentUserId, $profile->id]
                    )->fetchColumn() > 0;
                }
            }
        }

        $postsPerPage = 10;
        $currentPage = max(1, (int)($_GET['page'] ?? 1));
        $totalPosts = Post::countByUserId((int)$profile->id);
        $totalPages = max(1, (int)ceil($totalPosts / $postsPerPage));
        $currentPage = min($currentPage, $totalPages);
        $posts = Post::getByUserId((int)$profile->id, (int)$currentUserId, $postsPerPage, ($currentPage - 1) * $postsPerPage);

        $this->view('profile', [
            'profile' => $profile,
            'currentUserId' => $currentUserId,
            'friendshipStatus' => $friendshipStatus,
            'friendshipDirection' => $friendshipDirection,
            'personalChatNumber' => $personalChatNumber,
            'isFavorite' => $isFavorite,
            'friendCount' => $friendCount,
            'posts' => $posts,
            'currentPage' => $currentPage,
            'totalPages' => $totalPages,
            'totalPosts' => $totalPosts,
            'canReactToPosts' => $canReactToPosts,
            'csrf' => $this->csrfToken()
        ]);
    }
}
