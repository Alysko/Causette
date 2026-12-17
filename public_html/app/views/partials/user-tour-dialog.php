<dialog id="user-tour" aria-labelledby="user-tour-title" aria-describedby="user-tour-description"
        data-progress="<?= $tr('tour.progress', ['step' => '{step}', 'total' => '{total}']) ?>">
    <div class="user-tour-spotlight" aria-hidden="true"></div>
    <div class="user-tour-card">
        <p id="user-tour-progress" class="user-tour-progress"></p>
        <h2 id="user-tour-title" aria-describedby="user-tour-progress user-tour-description" tabindex="-1" autofocus></h2>
        <p id="user-tour-description"></p>
        <div class="user-tour-preview"></div>
        <div class="user-tour-actions">
            <button type="button" data-tour-action="close"><?= $tr('tour.exit') ?></button>
            <button type="button" data-tour-action="back"><?= $tr('tour.back') ?></button>
            <button type="button" data-tour-action="next"><?= $tr('tour.next') ?></button>
            <button type="button" data-tour-action="finish"><?= $tr('tour.finish') ?></button>
        </div>
    </div>
</dialog>
