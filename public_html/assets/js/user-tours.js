(() => {
    'use strict';

    const dialog = document.getElementById('user-tour');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    const spotlight = dialog.querySelector('.user-tour-spotlight');
    const sidebar = document.getElementById('app-sidebar');
    const card = dialog.querySelector('.user-tour-card');
    const title = document.getElementById('user-tour-title');
    const description = document.getElementById('user-tour-description');
    const preview = dialog.querySelector('.user-tour-preview');
    const progress = dialog.querySelector('.user-tour-progress');
    const back = dialog.querySelector('[data-tour-action="back"]');
    const next = dialog.querySelector('[data-tour-action="next"]');
    const finish = dialog.querySelector('[data-tour-action="finish"]');
    const seen = new Set();
    const storageKey = name => `causette.tour.${window.CAUSETTE_BASE_PATH}.${window.CURRENT_USER_ID}.${name}`;
    let active = null;
    let opening = false;

    function wasSeen(name) {
        if (seen.has(name)) return true;
        try {
            return localStorage.getItem(storageKey(name)) === '1';
        } catch {
            return false;
        }
    }

    function markSeen(invitation) {
        const name = invitation.dataset.tourInvitation;
        seen.add(name);
        try {
            localStorage.setItem(storageKey(name), '1');
        } catch {
            // Keep the choice for this page when browser storage is unavailable.
        }
    }

    function updateInvitations() {
        document.querySelectorAll('[data-tour-invitation]').forEach(invitation => {
            invitation.hidden = wasSeen(invitation.dataset.tourInvitation);
        });
    }

    function targetsFor(stop) {
        if (!stop) return [];
        return [...document.querySelectorAll(`[data-tour-stop="${CSS.escape(stop)}"]`)];
    }

    function findTarget(stop) {
        const visible = targetsFor(stop).filter(element => {
            const rect = element.getBoundingClientRect();
            return rect.width > 0 && rect.height > 0 && rect.right > 0
                && rect.left < document.documentElement.clientWidth
                && getComputedStyle(element).visibility === 'visible';
        });
        return visible.find(element => !element.hasAttribute('data-tour-fallback')) ?? visible[0];
    }

    function positionSpotlight() {
        if (!dialog.open || !active) return;
        const target = findTarget(active.steps[active.index].dataset.tourTarget);
        const rect = target?.getBoundingClientRect();
        const width = document.documentElement.clientWidth;
        const height = document.documentElement.clientHeight;
        spotlight.hidden = !rect || rect.bottom <= 0 || rect.top >= height;
        if (spotlight.hidden) {
            card.style.removeProperty('top');
            return;
        }

        const top = Math.max(0, rect.top - 4);
        const bottom = Math.min(height, rect.bottom + 4);
        const left = Math.max(0, rect.left - 4);
        const right = Math.min(width, rect.right + 4);
        spotlight.style.inset = `${top}px ${width - right}px ${height - bottom}px ${left}px`;

        const cardHeight = card.offsetHeight;
        const above = top - cardHeight - 14;
        const below = bottom + 14;
        const ideal = below + cardHeight <= height - 12 || above < 12 ? below : above;
        card.style.top = `${Math.max(12, Math.min(ideal, height - cardHeight - 12))}px`;
    }

    function showStep() {
        const { steps, index } = active;
        const step = steps[index];
        title.textContent = step.dataset.tourTitle;
        description.textContent = step.dataset.tourDescription;
        const example = step.querySelector('.user-tour-example');
        preview.replaceChildren();
        if (example) preview.append(example.cloneNode(true));
        progress.textContent = dialog.dataset.progress
            .replace('{step}', String(index + 1)).replace('{total}', String(steps.length));
        back.hidden = index === 0;
        next.hidden = index === steps.length - 1;
        finish.hidden = !next.hidden;
        const targets = targetsFor(step.dataset.tourTarget);
        sidebar?.toggleAttribute('data-tour-preview', targets.length > 0 && targets.every(target => sidebar.contains(target)));
        findTarget(step.dataset.tourTarget)?.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'instant' });
        if (!dialog.open) dialog.showModal();
        positionSpotlight();
        title.focus({ preventScroll: true });
    }

    function start(template, { invitation, launcher } = {}) {
        if (!template || dialog.open) return;
        if ([...document.querySelectorAll('dialog[open], [aria-modal="true"]')]
            .some(element => element.getClientRects().length > 0)) return;
        const steps = [...template.content.children]
            .filter(step => !step.dataset.tourTarget || targetsFor(step.dataset.tourTarget).length > 0);
        if (!steps.length) return;
        active = { steps, index: 0, launcher };
        if (invitation) {
            markSeen(invitation);
            updateInvitations();
        }
        showStep();
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.hasAttribute('data-tour-skip')) {
            markSeen(button.closest('[data-tour-invitation]'));
            updateInvitations();
            document.querySelector('[data-tour-return]')?.focus({ preventScroll: true });
        }
        if (!button.hasAttribute('data-tour-open') || opening) return;
        const invitation = button.closest('[data-tour-invitation]');
        if (invitation) {
            start(invitation.querySelector('template'), { invitation });
            return;
        }

        const name = button.dataset.tourOpen;
        const local = document.querySelector(`template[data-tour-definition="${CSS.escape(name)}"]`);
        if (local) {
            start(local, { launcher: button });
            return;
        }
        if (!button.dataset.tourUrl) return;

        opening = true;
        try {
            if (await window.navigateApp(button.dataset.tourUrl, { source: 'user-tour' })) {
                const destination = [...document.querySelectorAll('[data-tour-invitation]')]
                    .find(item => item.dataset.tourInvitation === name);
                start(destination?.querySelector('template'), { invitation: destination });
            }
        } finally {
            opening = false;
        }
    });

    dialog.addEventListener('click', event => {
        if (!active) return;
        switch (event.target.closest('button')?.dataset.tourAction) {
            case 'close':
            case 'finish':
                dialog.close();
                break;
            case 'back':
                active.index--;
                showStep();
                break;
            case 'next':
                active.index++;
                showStep();
                break;
        }
    });
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        const launcher = active?.launcher;
        active = null;
        preview.replaceChildren();
        sidebar?.removeAttribute('data-tour-preview');
        if (launcher?.isConnected) {
            launcher.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: 'instant' });
            launcher.focus({ preventScroll: true });
        } else {
            document.querySelector('[data-tour-return]')?.focus({ preventScroll: true });
        }
    });
    window.registerRouteLifecycleHook('before', () => {
        if (dialog.open) dialog.close();
    });
    window.registerRouteLifecycleHook('after', updateInvitations);
    window.addEventListener('resize', positionSpotlight);
    document.addEventListener('scroll', positionSpotlight, { capture: true, passive: true });
    updateInvitations();
})();
