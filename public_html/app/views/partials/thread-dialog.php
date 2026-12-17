<?php
require_once __DIR__ . '/../../core/AttachmentBudget.php';
$threadAttachmentExtensions = Attachment::acceptedExtensions();
?>
<dialog id="message-thread" class="message-thread" aria-labelledby="message-thread-title">
    <div class="message-thread-heading">
        <h2 id="message-thread-title"><?= $tr('ui.thread_title') ?></h2>
        <div class="message-thread-header-actions">
            <button type="button" class="message-thread-follow" data-thread-follow aria-pressed="false" hidden><?= $tr('ui.thread_follow') ?></button>
            <button type="button" class="conversation-switcher-close" data-thread-close aria-label="<?= $tr('ui.close') ?>" autofocus>
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
    </div>
    <div class="message-thread-pin" data-thread-pinned hidden></div>
    <div class="message-thread-history" role="region" aria-label="<?= $tr('ui.thread_history') ?>" tabindex="0">
        <div data-thread-root></div>
        <button type="button" data-thread-older hidden><?= $tr('ui.thread_older') ?></button>
        <ol data-thread-replies></ol>
    </div>
    <div class="message-thread-status" data-thread-status role="status"></div>
    <form class="message-thread-form" data-thread-form hidden>
        <div class="message-quote message-quote-draft" data-thread-quote-preview hidden>
            <div data-thread-quote-text></div>
            <button type="button" class="message-quote-clear text-zinc-400 hover:text-zinc-200" data-thread-quote-clear aria-label="<?= $tr('ui.clear_quote') ?>">
                <i class="fa-solid fa-xmark" aria-hidden="true"></i>
            </button>
        </div>
        <label for="message-thread-input"><?= $tr('ui.thread_reply') ?></label>
        <textarea id="message-thread-input" name="content" rows="2" maxlength="4096"></textarea>
        <div id="thread-attachments-drawer" class="message-thread-drawer bg-zinc-900 border border-zinc-700 rounded-md shadow-2xl p-4" hidden>
            <?php if ($threadAttachmentExtensions !== []): ?>
            <div class="message-thread-drawer-heading">
                <p class="text-sm text-zinc-300"><?= $tr('ui.attachment_types_and_limit', [
                    'types' => implode(',', $threadAttachmentExtensions),
                    'size' => (int) round(Attachment::maxFileSizeBytes() / (1024 * 1024)),
                ]) ?></p>
                <input id="message-thread-attachments" type="file" data-thread-attachment-picker multiple hidden
                    data-max-count="<?= \Causette\Storage\AttachmentBudget::pendingLimit() ?>"
                    accept="<?= htmlspecialchars('.' . implode(',.', $threadAttachmentExtensions), ENT_QUOTES, 'UTF-8') ?>">
                <button type="button" class="message-thread-select-files bg-zinc-800 hover:bg-zinc-700 border border-zinc-600 rounded-lg px-3 py-1.5 text-xs" data-thread-select-files><?= $tr('ui.select_files') ?></button>
            </div>
            <p class="text-sm text-zinc-400 border border-dashed border-zinc-700 rounded-xl px-4 py-6 text-center" data-thread-attachment-empty><?= $tr('ui.no_attachments_yet_click_select_files') ?></p>
            <?php endif; ?>
            <ul class="message-thread-attachment-grid" data-thread-pending-attachments hidden></ul>
            <div class="mt-2 text-sm text-zinc-300" data-thread-attachment-progress hidden>
                <p role="status"></p>
                <progress class="upload-meter" max="100" aria-label="<?= $tr('browser.attachment_uploading') ?>"></progress>
            </div>
            <p class="mt-2 text-sm text-red-300" role="alert" data-thread-attachment-error hidden></p>
        </div>
        <button type="button" class="message-thread-attachments-toggle bg-zinc-800 border border-zinc-700 hover:bg-zinc-700 rounded-3xl" data-thread-attachments-toggle
            title="<?= $tr('ui.open_attachments_menu') ?>" aria-label="<?= $tr('ui.open_attachments_menu') ?>" aria-expanded="false" aria-controls="thread-attachments-drawer"<?= $threadAttachmentExtensions === [] ? ' hidden' : '' ?>>
            <i class="fa-solid fa-paperclip" aria-hidden="true"></i><span data-thread-attachment-count hidden></span>
        </button>
        <button type="submit"><?= $tr('ui.send') ?></button>
    </form>
    <dialog id="thread-attachment-lightbox" class="message-thread-lightbox" aria-label="<?= $tr('ui.attachment_preview') ?>">
        <button type="button" class="conversation-switcher-close" data-thread-lightbox-close aria-label="<?= $tr('ui.close_image_preview') ?>" autofocus>
            <i class="fa-solid fa-xmark" aria-hidden="true"></i>
        </button>
        <img alt="">
    </dialog>
</dialog>
