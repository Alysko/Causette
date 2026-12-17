<?php
$searchIdPrefix = $searchIdPrefix ?? '';
$messageSearchLabel = $mode === 'saved' ? 'ui.search_message_content' : 'ui.search_messages_and_thread_replies';
?>
<?php if ($mode === 'users'): ?>
<section data-search-panel="<?= $mode ?>"<?= !empty($hideSearchPanel) ? ' hidden' : '' ?>>
    <form id="<?= $searchIdPrefix ?>user-search-form" data-search-form="users" class="flex items-center gap-3 w-full max-w-lg mb-4">
        <input type="search" aria-label="<?= $tr('ui.search_by_username_or_user_number') ?>" id="<?= $searchIdPrefix ?>user-search-input" placeholder="<?= $tr('ui.search_by_username_or_user_number') ?>" class="bg-zinc-900 border border-zinc-700 rounded-xl px-5 py-2.5 w-full" pattern="[A-Za-z0-9\-]+" title="<?= $tr('ui.use_only_letters_numbers_and_dashes') ?>" required>
        <button type="submit" class="bg-zinc-700 hover:bg-zinc-600 border border-zinc-700 px-5 py-2.5 rounded-xl"><?= $tr('ui.search') ?></button>
    </form>

    <div id="<?= $searchIdPrefix ?>user-search-results" data-search-results aria-live="polite" class="grid grid-cols-1 sm:grid-cols-2 gap-3"></div>
</section>
<?php elseif ($mode === 'messages' || $mode === 'saved'): ?>
<section data-search-panel="<?= $mode ?>"<?= !empty($hideSearchPanel) ? ' hidden' : '' ?>>
    <form id="<?= $searchIdPrefix ?>message-search-form" data-search-form="messages" data-saved-only="<?= $mode === 'saved' ? '1' : '0' ?>" class="flex items-center gap-3 w-full max-w-lg mb-4">
        <input type="search" id="<?= $searchIdPrefix ?>message-search-input" aria-label="<?= $tr($messageSearchLabel) ?>" aria-describedby="<?= $searchIdPrefix ?>message-search-help" placeholder="<?= $tr($messageSearchLabel) ?>" class="bg-zinc-900 border border-zinc-700 rounded-xl px-5 py-2.5 w-full" minlength="2" maxlength="200" value="<?= htmlspecialchars($initialQuery ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" <?= $mode === 'saved' ? '' : 'required' ?>>
        <button type="submit" class="bg-zinc-700 hover:bg-zinc-600 border border-zinc-700 px-5 py-2.5 rounded-xl"><?= $tr('ui.search') ?></button>
    </form>

    <p id="<?= $searchIdPrefix ?>message-search-help" data-search-help class="text-sm text-zinc-400 mb-4"><?= $tr('ui.message_search_syntax') ?></p>

    <div id="<?= $searchIdPrefix ?>message-search-results" data-search-results class="space-y-2" aria-live="polite"></div>
</section>
<?php else: ?>
<section data-search-panel="<?= $mode ?>"<?= !empty($hideSearchPanel) ? ' hidden' : '' ?>>
    <form id="<?= $searchIdPrefix ?>post-search-form" data-search-form="posts" class="flex items-center gap-3 w-full max-w-lg mb-4">
        <input type="search" aria-label="<?= $tr('ui.search_post_content') ?>" id="<?= $searchIdPrefix ?>post-search-input" placeholder="<?= $tr('ui.search_post_content') ?>" class="bg-zinc-900 border border-zinc-700 rounded-xl px-5 py-2.5 w-full" minlength="2" required>
        <button type="submit" class="bg-zinc-700 hover:bg-zinc-600 border border-zinc-700 px-5 py-2.5 rounded-xl"><?= $tr('ui.search') ?></button>
    </form>

    <p id="<?= $searchIdPrefix ?>post-search-help" data-search-help class="text-sm text-zinc-400 mb-4"><?= $tr('ui.search_posts_from_all_users_on') ?></p>

    <div id="<?= $searchIdPrefix ?>post-search-results" data-search-results aria-live="polite" class="space-y-2"></div>
</section>
<?php endif; ?>
