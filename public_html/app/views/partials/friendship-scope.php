<?php
$friendshipScopeChoices = [
    'off' => ['ui.friendship_scope_off', 'fa-link-slash'],
    'current' => ['ui.friendship_scope_current', 'fa-user-group'],
    'future' => ['ui.friendship_scope_future', 'fa-user-plus'],
];
$selectedFriendshipScope = $friendshipScope ?? 'off';
[$modeLabel, $modeIcon] = $friendshipScopeChoices[$selectedFriendshipScope] ?? $friendshipScopeChoices['off'];
$statusLabel = $tr('ui.friendship_scope_title') . ' — ' . $tr($modeLabel);
?>
<details id="friendship-scope">
    <summary class="friendship-scope-toggle" aria-label="<?= $statusLabel ?>">
        <i class="fa-solid <?= $modeIcon ?>" aria-hidden="true"></i>
        <span class="friendship-scope-tooltip" aria-hidden="true"><?= $statusLabel ?></span>
    </summary>
    <form method="POST" action="<?= htmlspecialchars(base_path('/friends/scope'), ENT_QUOTES, 'UTF-8') ?>"
          class="mt-2 max-w-xl min-w-0 rounded-xl border border-zinc-700 bg-zinc-900 p-4">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="origin" value="<?= htmlspecialchars($friendshipScopeOrigin, ENT_QUOTES, 'UTF-8') ?>">
        <fieldset class="min-w-0" aria-describedby="friendship-scope-help">
            <legend class="font-semibold text-zinc-100"><?= $tr('ui.friendship_scope_title') ?></legend>
            <div class="mt-2">
                <?php foreach ($friendshipScopeChoices as $value => [$label]): ?>
                    <label class="flex items-center gap-2 py-2 text-sm text-zinc-200 cursor-pointer">
                        <input type="radio" name="scope" value="<?= $value ?>" class="shrink-0 accent-emerald-500"<?= $selectedFriendshipScope === $value ? ' checked' : '' ?>>
                        <span><?= $tr($label) ?></span>
                    </label>
                <?php endforeach; ?>
            </div>
            <div id="friendship-scope-help" class="mt-2 space-y-1 text-sm text-zinc-400">
                <p><?= $tr('ui.friendship_scope_removals') ?></p>
                <p><?= $tr('ui.friendship_scope_turn_off') ?></p>
            </div>
        </fieldset>
        <button type="submit" class="mt-3 rounded-xl bg-emerald-600 px-4 py-2 text-sm font-medium text-white hover:bg-emerald-500"><?= $tr('ui.save') ?></button>
    </form>
</details>
