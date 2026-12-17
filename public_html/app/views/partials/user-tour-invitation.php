<?php
$tourSteps = $tourName === 'documents'
    ? ['upload', 'file-lists', 'file-search', 'folders']
    : ['conversations', 'group-chats', 'private-chats', 'saved-messages', 'followed-threads',
        'friends', 'posts', 'message-search', 'notifications', 'presence', 'settings'];
?>
<div class="user-tour-invitation" data-tour-invitation="<?= $tourName ?>" hidden>
    <button type="button" class="user-tour-launch" data-tour-open aria-haspopup="dialog" aria-controls="user-tour">
        <i class="fa-solid fa-compass" aria-hidden="true"></i>
        <?= $tr($tourName === 'documents' ? 'tour.explore_documents' : 'tour.explore_causette') ?>
    </button>
    <button type="button" class="user-tour-skip" data-tour-skip><?= $tr('tour.not_now') ?></button>
    <template data-tour-steps>
        <?php foreach ($tourSteps as $tourStep): ?>
            <div data-tour-target="<?= $tourStep ?>"
                 data-tour-title="<?= $tr('tour.' . str_replace('-', '_', $tourStep) . '_title') ?>"
                 data-tour-description="<?= $tr('tour.' . str_replace('-', '_', $tourStep) . '_body') ?>"></div>
        <?php endforeach; ?>
    </template>
</div>
