<?php
$callTourSteps = [
    'call_start' => [
        [['calls.start_call', 'fa-phone', 'positive']],
    ],
    'call_answer' => [
        [['ui.incoming_call', '', ''], ['ui.accept', '', 'positive'], ['ui.decline', '', 'negative']],
        [['ui.call_in_progress', '', ''], ['ui.join_call', '', 'positive']],
    ],
    'call_media' => [
        [['ui.mute', 'fa-microphone', 'neutral'], ['ui.camera', 'fa-video-slash', 'neutral']],
    ],
    'call_screen' => [
        [['ui.share', 'fa-display', 'neutral']],
    ],
    'call_adjust' => [
        [['ui.call_settings', 'fa-gear', 'neutral'], ['ui.end', 'fa-phone-slash', 'negative']],
    ],
];
?>
<template data-tour-definition="calls">
    <?php foreach ($callTourSteps as $step => $rows): ?>
        <div data-tour-title="<?= $tr('tour.' . $step . '_title') ?>" data-tour-description="<?= $tr('tour.' . $step . '_body') ?>">
            <div class="user-tour-example" aria-hidden="true">
                <p class="user-tour-example-label"><?= $tr('tour.calls_preview') ?></p>
                <?php foreach ($rows as $row): ?>
                    <div class="user-tour-example-row">
                        <?php foreach ($row as [$label, $icon, $style]): ?>
                            <?php if ($style === ''): ?>
                                <span><?= $tr($label) ?></span>
                            <?php else: ?>
                                <span class="user-tour-example-control" data-tone="<?= $style ?>">
                                    <?php if ($icon !== ''): ?>
                                        <i class="fa-solid <?= $icon ?>" aria-hidden="true"></i>
                                    <?php endif; ?>
                                    <span><?= $tr($label) ?></span>
                                </span>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    <div data-tour-target="call-video-settings" data-tour-title="<?= $tr('tour.call_defaults_title') ?>"
         data-tour-description="<?= $tr('tour.call_defaults_body') ?>"></div>
</template>
