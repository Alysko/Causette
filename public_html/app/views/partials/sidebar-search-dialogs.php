<dialog id="chat-switcher" class="conversation-switcher sidebar-search-dialog" data-sidebar-dialog
        aria-labelledby="chat-switcher-label" data-empty-label="<?= $tr('ui.no_chat_matches') ?>"
        data-search-title="<?= $tr('ui.search') ?>" data-pm-title="<?= $tr('ui.new_pm') ?>">
    <div class="conversation-switcher-heading">
        <h2 id="chat-switcher-label"><?= $tr('ui.search') ?></h2>
        <form method="dialog">
            <button type="submit" class="conversation-switcher-close" aria-label="<?= $tr('ui.close') ?>">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </form>
    </div>
    <div class="sidebar-search-modes" role="group" aria-label="<?= $tr('ui.search') ?>">
        <?php foreach (['conversations' => 'chats', 'users' => 'users', 'messages' => 'messages', 'posts' => 'posts', 'saved' => 'saved_messages'] as $searchMode => $label): ?>
            <button type="button" data-search-mode="<?= $searchMode ?>"
                    aria-pressed="<?= $searchMode === 'conversations' ? 'true' : 'false' ?>"><?= $tr('ui.' . $label) ?></button>
        <?php endforeach; ?>
    </div>
    <section data-search-panel="conversations">
        <form id="chat-switcher-form" role="search">
            <input type="search" id="chat-switcher-input" name="find" autofocus autocomplete="off" maxlength="80"
                   aria-label="<?= $tr('ui.filter_conversations') ?>" placeholder="<?= $tr('ui.filter_conversations') ?>">
        </form>
        <p id="chat-switcher-empty" role="status" hidden></p>
        <ul id="chat-switcher-results"></ul>
    </section>
    <?php
    // Keep the search forms and deep-linked search page on the same markup.
    (static function ($tr): void {
        $hideSearchPanel = true;
        foreach (['users', 'messages', 'posts', 'saved'] as $mode) {
            $searchIdPrefix = 'sidebar-' . $mode . '-';
            require __DIR__ . '/search-panel.php';
        }
    })($tr);
    ?>
</dialog>
<dialog id="saved-messages-dialog" class="conversation-switcher sidebar-search-dialog" data-sidebar-dialog
        aria-labelledby="saved-messages-title">
    <div class="conversation-switcher-heading">
        <h2 id="saved-messages-title"><?= $tr('ui.saved_messages') ?></h2>
        <form method="dialog">
            <button type="submit" class="conversation-switcher-close" aria-label="<?= $tr('ui.close') ?>" autofocus>
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </form>
    </div>
    <div class="space-y-2" data-search-results aria-live="polite"></div>
</dialog>
