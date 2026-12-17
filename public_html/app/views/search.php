<?php $tr = \Causette\Localization\Locale::current()->html(...); ?>
<?php
$mode = $mode ?? 'users';
if (!in_array($mode, ['users', 'messages', 'posts', 'saved'], true)) {
    $mode = 'users';
}
$usersUrl = base_url('/search?mode=users');
$messagesUrl = base_url('/search?mode=messages');
$postsUrl = base_url('/search?mode=posts');
$savedUrl = base_url('/search?mode=saved');
?>

<div class="search-page p-8 overflow-auto">
    <div class="mb-6 flex flex-wrap items-center gap-4">
        <a href="<?= htmlspecialchars(base_url('/'), ENT_QUOTES, 'UTF-8') ?>" class="text-zinc-400 hover:text-zinc-200 transition">
            <i class="fa fa-arrow-left"></i>
        </a>
        <h1 class="text-3xl font-bold"><?= $tr('ui.search') ?></h1>
        <div class="ml-2 inline-flex flex-wrap items-center rounded-lg border border-zinc-700 p-1 text-xs">
            <a
                href="<?= htmlspecialchars($usersUrl, ENT_QUOTES, 'UTF-8') ?>"
                class="px-2.5 py-1 rounded-md transition <?= $mode === 'users' ? 'bg-zinc-700 text-zinc-100' : 'text-zinc-400 hover:text-zinc-200' ?>"
            >
                <?= $tr('ui.users') ?>
            </a>
            <a
                href="<?= htmlspecialchars($messagesUrl, ENT_QUOTES, 'UTF-8') ?>"
                class="px-2.5 py-1 rounded-md transition <?= $mode === 'messages' ? 'bg-zinc-700 text-zinc-100' : 'text-zinc-400 hover:text-zinc-200' ?>"
            >
                <?= $tr('ui.messages') ?>
            </a>
            <a
                href="<?= htmlspecialchars($postsUrl, ENT_QUOTES, 'UTF-8') ?>"
                class="px-2.5 py-1 rounded-md transition <?= $mode === 'posts' ? 'bg-zinc-700 text-zinc-100' : 'text-zinc-400 hover:text-zinc-200' ?>"
            >
                <?= $tr('ui.posts') ?>
            </a>
            <a href="<?= htmlspecialchars($savedUrl, ENT_QUOTES, 'UTF-8') ?>"
               class="px-2.5 py-1 rounded-md transition <?= $mode === 'saved' ? 'bg-zinc-700 text-zinc-100' : 'text-zinc-400 hover:text-zinc-200' ?>">
                <?= $tr('ui.saved_messages') ?>
            </a>
        </div>
    </div>

    <?php require __DIR__ . '/partials/search-panel.php'; ?>
</div>
