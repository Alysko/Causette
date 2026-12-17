<?php $locale = \Causette\Localization\Locale::current(); $tr = $locale->html(...); ?>
<?php
$postReactionCodes = Post::REACTION_CODES;
$currentUser = Auth::user();
$isCurrentUserAdmin = strtolower((string)($currentUser->role ?? '')) === 'admin';
$postReactionCodeToLabel = \Causette\Chat\ReactionCatalog::labels($locale);

$renderPostReactionBadges = static function (int $postId, array $reactions) use ($postReactionCodes, $postReactionCodeToLabel, $locale): string {
    if (count($reactions) === 0) {
        return '';
    }

    $reactionByCode = [];
    foreach ($reactions as $reaction) {
        $code = Post::normalizeReactionCode($reaction->reaction_code ?? '');
        if ($code === '') {
            continue;
        }
        $reactionByCode[$code] = $reaction;
    }

    $badges = '';
    foreach ($postReactionCodes as $code) {
        if (!isset($reactionByCode[$code])) {
            continue;
        }

        $reaction = $reactionByCode[$code];
        $count = max(0, (int)($reaction->count ?? 0));
        if ($count <= 0) {
            continue;
        }

        $users = [];
        if (isset($reaction->users) && is_array($reaction->users)) {
            foreach ($reaction->users as $username) {
                $normalizedUsername = User::normalizeUsername($username ?? '');
                if ($normalizedUsername !== '') {
                    $users[] = $normalizedUsername;
                }
            }
        }

        $label = $postReactionCodeToLabel[$code] ?? $locale->text('ui.reaction_label');
        $tooltip = $locale->text('ui.reaction_tooltip', [
            'reaction' => $label,
            'users' => $users === [] ? $locale->text('ui.reaction_no_users') : implode(', ', $users),
        ]);
        $reactedByCurrentUser = !empty($reaction->reacted_by_current_user);
        $badgeClass = $reactedByCurrentUser
            ? 'bg-zinc-700 border-zinc-500 text-zinc-100'
            : 'bg-zinc-800 border-zinc-700 text-zinc-300 hover:bg-zinc-700';

        $emojiPath = \Causette\Chat\ReactionCatalog::imagePath($code);
        $emojiMarkup = '<img src="' . htmlspecialchars(base_url($emojiPath), ENT_QUOTES, 'UTF-8')
            . '" alt="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '" class="w-6 h-6" loading="lazy" decoding="async">';

        $badges .= '<button type="button" class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full border text-[12px] js-profile-post-reaction-badge ' . $badgeClass . '" data-post-id="' . (int)$postId . '" data-reaction-code="' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars($tooltip, ENT_QUOTES, 'UTF-8') . '">'
            . $emojiMarkup
            . '<span>' . $count . '</span>'
            . '</button>';
    }

    if ($badges === '') {
        return '';
    }

    return '<div class="flex flex-wrap items-center gap-1.5">' . $badges . '</div>';
};

?>

<div class="h-full overflow-auto">
<div class="p-8">
    <div class="w-full">
        <?php $profileAvatar = User::avatarUrl($profile); ?>
        <div class="mb-5">
            <?php if ($profileAvatar): ?>
                <img src="<?= htmlspecialchars($profileAvatar, ENT_QUOTES, 'UTF-8') ?>" alt="<?= $tr('ui.user_avatar', ['name' => $profile->username]) ?>" class="w-20 h-20 rounded-full object-cover border border-zinc-700">
            <?php else: ?>
                <div class="w-20 h-20 rounded-full border border-zinc-700 flex items-center justify-center text-2xl font-semibold <?= htmlspecialchars(User::avatarColorClasses($profile->user_number), ENT_QUOTES, 'UTF-8') ?>">
                    <?= htmlspecialchars(User::avatarInitial($profile->username), ENT_QUOTES, 'UTF-8') ?>
                </div>
            <?php endif; ?>
        </div>
        <h1 class="text-3xl font-bold mb-2"><?= htmlspecialchars($profile->username, ENT_QUOTES, 'UTF-8') ?></h1>
        <p class="text-xl text-zinc-400 mb-6"><?= htmlspecialchars(User::formatUserNumber($profile->user_number), ENT_QUOTES, 'UTF-8') ?></p>

        <?php
            $lastActiveRaw = trim((string)($profile->last_active_at ?? ''));
            $lastActiveLabel = \Causette\Localization\DisplayPreferences::formatTimestamp($lastActiveRaw);

            $joinedAtRaw = trim((string)($profile->created_at ?? ''));
            $joinedAtLabel = \Causette\Localization\DisplayPreferences::formatTimestamp($joinedAtRaw, dateOnly: true);
        ?>
        <div class="mb-6 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <div class="rounded-xl border border-zinc-700 bg-zinc-800/60 p-3">
                <div class="text-xs uppercase tracking-wide text-zinc-500"><?= $tr('ui.status') ?></div>
                <div class="mt-1 text-sm <?= htmlspecialchars($profile->effective_status_text_class ?? 'text-zinc-500', ENT_QUOTES, 'UTF-8') ?>">
                    <?= $tr('ui.' . (User::normalizePresenceStatus($profile->effective_status ?? null) ?? 'offline')) ?>
                </div>
            </div>
            <div class="rounded-xl border border-zinc-700 bg-zinc-800/60 p-3">
                <div class="text-xs uppercase tracking-wide text-zinc-500"><?= $tr('ui.last_active') ?></div>
                <div class="mt-1 text-sm text-zinc-200">
                    <?php if ($lastActiveRaw !== ''): ?>
                        <span data-utc="<?= htmlspecialchars($lastActiveRaw, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($lastActiveRaw, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($lastActiveLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php else: ?>
                        <?= $tr('ui.never') ?>
                    <?php endif; ?>
                </div>
            </div>
            <div class="rounded-xl border border-zinc-700 bg-zinc-800/60 p-3">
                <div class="text-xs uppercase tracking-wide text-zinc-500"><?= $tr('ui.friends') ?></div>
                <div class="mt-1 text-sm text-zinc-200"><?= (int)($friendCount ?? 0) ?></div>
            </div>
            <div class="rounded-xl border border-zinc-700 bg-zinc-800/60 p-3">
                <div class="text-xs uppercase tracking-wide text-zinc-500"><?= $tr('ui.joined') ?></div>
                <div class="mt-1 text-sm text-zinc-200">
                    <?php if ($joinedAtRaw !== ''): ?>
                        <span data-date-only data-utc="<?= htmlspecialchars($joinedAtRaw, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($joinedAtLabel, ENT_QUOTES, 'UTF-8') ?></span>
                    <?php else: ?>
                        <?= $tr('ui.unknown_date') ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php
            $profileActionBaseClass = 'inline-flex items-center gap-2 px-4 py-2 rounded-lg text-sm font-medium transition focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-offset-zinc-900';
            $profileActionMutedClass = $profileActionBaseClass . ' bg-zinc-800 border border-zinc-700 text-zinc-300 cursor-default';
            $profileActionNeutralClass = $profileActionBaseClass . ' bg-zinc-800 border border-zinc-700 text-zinc-100 hover:bg-zinc-700 focus:ring-zinc-500';
            $profileActionSuccessClass = $profileActionBaseClass . ' bg-emerald-600 text-white hover:bg-emerald-500 focus:ring-emerald-400';
            $profileActionWarnClass = $profileActionBaseClass . ' bg-amber-600 text-white hover:bg-amber-500 focus:ring-amber-400';
            $profileActionDangerClass = $profileActionBaseClass . ' bg-red-700 text-white hover:bg-red-600 focus:ring-red-400';
        ?>
        <?php if ((int)$profile->id !== (int)$currentUserId): ?>
        <div class="mt-1">
            <div class="text-xs uppercase tracking-wide text-zinc-500 mb-3"><?= $tr('ui.actions') ?></div>
            <div class="flex flex-wrap gap-2">
            <?php if (($friendshipStatus ?? null) === 'accepted'): ?>
            <?php if (!empty($personalChatNumber ?? null)): ?>
            <a href="<?= htmlspecialchars(base_url('/c/' . $personalChatNumber), ENT_QUOTES, 'UTF-8') ?>" class="<?= htmlspecialchars($profileActionSuccessClass, ENT_QUOTES, 'UTF-8') ?>"><i class="fa fa-comment-dots text-xs"></i> <?= $tr('ui.personal_chat') ?></a>
            <?php else: ?>
            <form method="post" action="<?= htmlspecialchars(base_path('/friends/chat'), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="user_id" value="<?= (int)$profile->id ?>">
                <button type="submit" class="<?= htmlspecialchars($profileActionSuccessClass, ENT_QUOTES, 'UTF-8') ?>"><i class="fa fa-comment-dots text-xs"></i> <?= $tr('ui.personal_chat') ?></button>
            </form>
            <?php endif; ?>
            <button type="button" data-app-action="toggle-favorite-user" data-user-id="<?= (int)$profile->id ?>" data-favorite="<?= !empty($isFavorite ?? false) ? '0' : '1' ?>" class="<?= htmlspecialchars(!empty($isFavorite ?? false) ? $profileActionNeutralClass : $profileActionWarnClass, ENT_QUOTES, 'UTF-8') ?>">
                <i class="fa <?= !empty($isFavorite ?? false) ? 'fa-star-half-stroke' : 'fa-star' ?> text-xs"></i>
                <?= $tr(!empty($isFavorite ?? false) ? 'ui.remove_favorite' : 'ui.add_to_favorites') ?>
            </button>
            <button type="button" data-app-action="unfriend" data-user-id="<?= (int)$profile->id ?>" class="<?= htmlspecialchars($profileActionDangerClass, ENT_QUOTES, 'UTF-8') ?>"><i class="fa fa-user-minus text-xs"></i> <?= $tr('ui.unfriend') ?></button>
            <?php elseif (($friendshipStatus ?? null) === 'pending' && ($friendshipDirection ?? null) === 'incoming'): ?>
            <button data-app-action="accept-friend-request" data-user-id="<?= (int)$profile->id ?>" class="<?= htmlspecialchars($profileActionSuccessClass, ENT_QUOTES, 'UTF-8') ?>"><i class="fa fa-check text-xs"></i> <?= $tr('ui.accept_request') ?></button>
            <?php elseif (($friendshipStatus ?? null) === 'pending' && ($friendshipDirection ?? null) === 'outgoing'): ?>
            <button type="button" class="<?= htmlspecialchars($profileActionMutedClass, ENT_QUOTES, 'UTF-8') ?>" disabled><i class="fa fa-paper-plane text-xs"></i> <?= $tr('ui.request_sent') ?></button>
            <?php else: ?>
            <button data-app-action="send-friend-request" data-user-number="<?= htmlspecialchars(User::formatUserNumber($profile->user_number), ENT_QUOTES, 'UTF-8') ?>" class="<?= htmlspecialchars($profileActionSuccessClass, ENT_QUOTES, 'UTF-8') ?>"><i class="fa fa-user-plus text-xs"></i> <?= $tr('ui.add_friend') ?></button>
            <?php endif; ?>
            <button data-app-action="report-user" data-user-id="<?= (int)$profile->id ?>" class="<?= htmlspecialchars($profileActionDangerClass, ENT_QUOTES, 'UTF-8') ?>"><i class="fa fa-flag text-xs"></i> <?= $tr('ui.report_user') ?></button>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="px-8 pb-8" id="profile-posts-root" data-profile-user-id="<?= (int)$profile->id ?>" data-can-react-posts="<?= !empty($canReactToPosts) ? '1' : '0' ?>">
    <div class="flex items-center justify-between gap-3 mb-4">
        <h2 class="text-xl font-semibold text-zinc-100"><?= $tr('ui.posts') ?></h2>
        <div class="flex items-center gap-3">
            <span class="text-xs text-zinc-500 uppercase tracking-wide"><?= $tr('ui.post_total', ['count' => (int)($totalPosts ?? count($posts ?? []))]) ?></span>
            <?php if ((int)$profile->id === (int)$currentUserId): ?>
                <button type="button" data-app-action="new-post" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-emerald-600 hover:bg-emerald-500 text-white text-sm transition">
                    <i class="fa fa-plus text-xs"></i> <?= $tr('ui.new_post') ?>
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div id="profile-post-list" class="space-y-3">
        <?php foreach (($posts ?? []) as $post): ?>
            <?php
                $postId = (int)($post->id ?? 0);
                $postContent = trim((string)($post->content ?? ''));
                if ($postId <= 0 || $postContent === '') {
                    continue;
                }

                $postCreatedAtRaw = trim((string)($post->created_at ?? ''));
                $postCreatedAtLabel = \Causette\Localization\DisplayPreferences::formatTimestamp($postCreatedAtRaw)
                    ?: \Causette\Localization\Locale::current()->text('ui.unknown_date');
                $postReactions = (isset($post->reactions) && is_array($post->reactions)) ? $post->reactions : [];
                $postOwnerId = (int)($post->user_id ?? (int)$profile->id);
                $canDeletePost = Post::canUserDeletePost($currentUser, $post);
            ?>
            <article class="bg-zinc-800 rounded-xl p-3" data-profile-post-id="<?= $postId ?>">
                <div class="text-zinc-100 whitespace-pre-wrap break-words leading-6"><?= nl2br(htmlspecialchars($postContent, ENT_QUOTES, 'UTF-8')) ?></div>
                <div class="relative mt-2">
                    <div class="hidden js-profile-post-reaction-picker mb-2" data-post-reaction-picker-for="<?= $postId ?>"></div>
                    <div class="text-xs flex items-center gap-3">
                        <span class="text-zinc-500" data-utc="<?= htmlspecialchars($postCreatedAtRaw, ENT_QUOTES, 'UTF-8') ?>" title="<?= htmlspecialchars($postCreatedAtRaw, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($postCreatedAtLabel, ENT_QUOTES, 'UTF-8') ?></span>
                        <?php if ($canDeletePost): ?>
                            <button
                                type="button"
                                class="text-zinc-400 hover:text-red-300 js-profile-post-delete-open"
                                data-post-id="<?= $postId ?>"
                                data-post-username="<?= htmlspecialchars((string)$profile->username, ENT_QUOTES, 'UTF-8') ?>"
                                aria-label="<?= $tr('ui.delete_post') ?>"
                            >
                                <?= $tr('ui.delete') ?>
                            </button>
                        <?php endif; ?>
                        <?php if (!empty($canReactToPosts)): ?>
                            <button type="button" class="text-zinc-400 hover:text-zinc-300 js-profile-post-react-link" data-post-id="<?= $postId ?>"><?= $tr('ui.react') ?></button>
                        <?php endif; ?>
                        <?= $renderPostReactionBadges($postId, $postReactions) ?>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>

        <?php if (count($posts ?? []) === 0): ?>
            <p class="text-sm text-zinc-400"><?= $tr('ui.no_posts_yet') ?></p>
        <?php endif; ?>
    </div>

    <?php
        $currentPage = (int)($currentPage ?? 1);
        $totalPages = (int)($totalPages ?? 1);
        $profilePageBaseUrl = base_url('/u/' . htmlspecialchars(User::formatUserNumber($profile->user_number), ENT_QUOTES, 'UTF-8'));
    ?>
    <?php if ($totalPages > 1): ?>
        <div class="flex items-center justify-between mt-6 pt-4 border-t border-zinc-700">
            <?php if ($currentPage > 1): ?>
                <a href="<?= htmlspecialchars($profilePageBaseUrl, ENT_QUOTES, 'UTF-8') ?>?page=<?= $currentPage - 1 ?>" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-zinc-800 border border-zinc-700 text-zinc-300 hover:bg-zinc-700 text-sm transition"><i class="fa fa-arrow-left text-xs"></i> <?= $tr('ui.previous') ?></a>
            <?php else: ?>
                <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-zinc-800/40 border border-zinc-700/40 text-zinc-600 text-sm cursor-default"><i class="fa fa-arrow-left text-xs"></i> <?= $tr('ui.previous') ?></span>
            <?php endif; ?>
            <span class="text-zinc-400 text-sm"><?= $tr('ui.pagination_position', ['page' => $currentPage, 'total' => $totalPages]) ?></span>
            <?php if ($currentPage < $totalPages): ?>
                <a href="<?= htmlspecialchars($profilePageBaseUrl, ENT_QUOTES, 'UTF-8') ?>?page=<?= $currentPage + 1 ?>" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-zinc-800 border border-zinc-700 text-zinc-300 hover:bg-zinc-700 text-sm transition"><?= $tr('ui.next') ?> <i class="fa fa-arrow-right text-xs"></i></a>
            <?php else: ?>
                <span class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-zinc-800/40 border border-zinc-700/40 text-zinc-600 text-sm cursor-default"><?= $tr('ui.next') ?> <i class="fa fa-arrow-right text-xs"></i></span>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

</div>

<?php if ((int)$profile->id !== (int)$currentUserId && ($friendshipStatus ?? null) === 'accepted'): ?>
<div id="unfriend-confirm-modal" class="hidden fixed inset-0 bg-black/70 z-50 p-4 md:p-6" aria-hidden="true">
    <div class="h-full w-full flex items-center justify-center">
        <div class="w-full max-w-md bg-zinc-900 border border-zinc-700 rounded-2xl shadow-2xl p-6" role="dialog" aria-modal="true" aria-labelledby="unfriend-confirm-title">
            <h2 id="unfriend-confirm-title" class="text-lg font-semibold text-zinc-100"><?= $tr('ui.unfriend_user') ?></h2>
            <p class="mt-2 text-sm text-zinc-400"><?= $tr('ui.you_will_keep_your_existing_conversation') ?></p>
            <div class="mt-5 flex items-center justify-end gap-3">
                <button type="button" id="unfriend-confirm-cancel" class="px-4 py-2 rounded-xl bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 text-zinc-200"><?= $tr('ui.cancel') ?></button>
                <button type="button" id="unfriend-confirm-submit" class="px-4 py-2 rounded-xl bg-red-700 hover:bg-red-600 text-white"><?= $tr('ui.unfriend') ?></button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
