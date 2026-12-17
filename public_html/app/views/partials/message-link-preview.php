<?php

$preview = $message->link_preview ?? null;
if (!is_array($preview)) {
    return;
}
$escapePreview = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$previewVideo = is_string($preview['youtube']) && preg_match('/\A[A-Za-z0-9_-]{11}\z/', $preview['youtube']);
$previewHost = $previewVideo ? 'YouTube' : (string)parse_url($preview['url'], PHP_URL_HOST);
$previewTitle = $previewVideo && $preview['title'] === '' ? $tr('ui.youtube_video_title') : $preview['title'];
$previewRoute = '/api/messages/' . (int)$message->id;
$canRemovePreview = !$isReadOnlyPublicViewer && (int)$message->user_id === (int)$currentUserId;
?>
<div class="message-link-preview" data-preview-key="<?= $previewRoute ?>">
    <a class="message-link-preview-card" href="<?= $escapePreview($preview['url']) ?>" target="_blank" rel="noopener noreferrer">
        <?php if (is_string($preview['image']) && preg_match('~\A[A-Za-z0-9+/]{1,16000}={0,2}\z~', $preview['image'])): ?>
            <img src="data:image/jpeg;base64,<?= $escapePreview($preview['image']) ?>" alt="" loading="lazy">
        <?php endif; ?>
        <span class="message-link-preview-details">
            <span class="message-link-preview-host"><?= $escapePreview($previewHost) ?></span>
            <strong><?= $escapePreview($previewTitle) ?></strong>
            <?php if ($preview['description'] !== ''): ?>
                <span class="message-link-preview-summary"><?= $escapePreview($preview['description']) ?></span>
            <?php endif; ?>
        </span>
    </a>
    <?php if ($previewVideo): ?>
        <button type="button" class="message-link-preview-play" data-preview-play="<?= $escapePreview($preview['youtube']) ?>"><?= $tr('ui.play_youtube_video') ?></button>
    <?php endif; ?>
    <?php if ($canRemovePreview): ?>
        <button type="button" class="message-link-preview-remove" data-preview-remove="<?= $previewRoute ?>/link-preview/remove"
                title="<?= $tr('ui.remove_link_preview') ?>" aria-label="<?= $tr('ui.remove_link_preview') ?>">×</button>
    <?php endif; ?>
</div>
