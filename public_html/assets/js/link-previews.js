function messageLinkUrl(value) {
    if (typeof value !== 'string' || !/^https?:\/\//i.test(value) || /[\s\\]/u.test(value)) return null;
    try {
        const url = new URL(value);
        return url.username || url.password ? null : url;
    } catch {
        return null;
    }
}

function* messageLinkMatches(text) {
    for (const match of text.matchAll(/(?<![\p{L}\p{N}/])https?:\/\/[^\s<>"']+/giu)) {
        if (match[0].length > 2064) continue;
        let url = match[0].replace(/[.,!?;:]+$/, '');
        for (const [closing, opening] of [[')', '('], [']', '['], ['}', '{']]) {
            let extra = url.split(closing).length - url.split(opening).length;
            while (extra > 0 && url.endsWith(closing)) {
                url = url.slice(0, -1).replace(/[.,!?;:]+$/, '');
                extra--;
            }
        }
        if (messageLinkUrl(url)) yield { url, index: match.index };
    }
}

function appendLinkedMessageText(container, text) {
    let cursor = 0;
    for (const { url, index } of messageLinkMatches(text)) {
        appendPlainTextWithEmoji(container, text.slice(cursor, index));
        const anchor = document.createElement('a');
        anchor.className = 'message-external-link';
        anchor.href = url;
        anchor.target = '_blank';
        anchor.rel = 'noopener noreferrer';
        anchor.textContent = url;
        container.append(anchor);
        cursor = index + url.length;
    }
    appendPlainTextWithEmoji(container, text.slice(cursor));
}

function createLinkPreview(preview, messageId, replyId = null, canRemove = false) {
    const url = messageLinkUrl(preview?.url);
    if (!url || !Number.isSafeInteger(messageId) || messageId < 1
        || (replyId !== null && (!Number.isSafeInteger(replyId) || replyId < 1))) return null;
    const card = document.createElement('div');
    card.className = 'message-link-preview';
    const route = replyId === null ? `/api/messages/${messageId}` : `/api/threads/${messageId}/replies/${replyId}`;
    card.dataset.previewKey = route;

    const anchor = document.createElement('a');
    anchor.className = 'message-link-preview-card';
    anchor.href = url.href;
    anchor.target = '_blank';
    anchor.rel = 'noopener noreferrer';
    if (typeof preview.image === 'string' && preview.image.length <= 16000 && /^[A-Za-z0-9+/]+={0,2}$/.test(preview.image)) {
        const image = document.createElement('img');
        image.src = 'data:image/jpeg;base64,' + preview.image;
        image.alt = '';
        image.loading = 'lazy';
        anchor.append(image);
    }
    const details = document.createElement('span');
    details.className = 'message-link-preview-details';
    const host = document.createElement('span');
    host.className = 'message-link-preview-host';
    const isVideo = typeof preview.youtube === 'string' && /^[A-Za-z0-9_-]{11}$/.test(preview.youtube);
    host.textContent = isVideo ? 'YouTube' : url.hostname;
    const title = document.createElement('strong');
    title.textContent = preview.title || (isVideo ? uiText('youtube_video_title') : url.hostname);
    details.append(host, title);
    if (preview.description) {
        const description = document.createElement('span');
        description.className = 'message-link-preview-summary';
        description.textContent = preview.description;
        details.append(description);
    }
    anchor.append(details);
    card.append(anchor);

    if (isVideo) {
        const play = document.createElement('button');
        play.type = 'button';
        play.className = 'message-link-preview-play';
        play.dataset.previewPlay = preview.youtube;
        play.textContent = uiText('play_youtube_video');
        card.append(play);
    }
    if (canRemove) {
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'message-link-preview-remove';
        remove.dataset.previewRemove = route + '/link-preview/remove';
        remove.title = uiText('remove_link_preview');
        remove.setAttribute('aria-label', remove.title);
        remove.textContent = '×';
        card.append(remove);
    }
    return card;
}

function openLinkPreviewVideo(button) {
    const id = button.dataset.previewPlay;
    const chat = document.getElementById('chat-view');
    if (!chat || !/^[A-Za-z0-9_-]{11}$/.test(id)) return;
    const dialog = document.createElement('dialog');
    dialog.className = 'message-link-video';
    dialog.setAttribute('aria-label', uiText('play_youtube_video'));
    const controls = document.createElement('div');
    controls.className = 'message-link-video-controls';
    const watch = document.createElement('a');
    watch.href = `https://www.youtube.com/watch?v=${id}`;
    watch.target = '_blank';
    watch.rel = 'noopener noreferrer';
    watch.textContent = uiText('open_video_on_youtube');
    const close = document.createElement('button');
    close.type = 'button';
    close.textContent = uiText('close_video_player');
    close.addEventListener('click', () => dialog.close());
    controls.append(watch, close);
    const frame = document.createElement('iframe');
    frame.title = uiText('play_youtube_video');
    frame.referrerPolicy = 'strict-origin';
    frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
    frame.allow = 'fullscreen; encrypted-media';
    frame.src = `https://www.youtube-nocookie.com/embed/${id}`;
    dialog.append(controls, frame);
    dialog.addEventListener('close', () => {
        dialog.remove();
        if (button.isConnected) button.focus();
    }, { once: true });
    chat.append(dialog);
    dialog.showModal();
}

document.addEventListener('click', async event => {
    const play = event.target.closest?.('[data-preview-play]');
    if (play) {
        openLinkPreviewVideo(play);
        return;
    }
    const button = event.target.closest?.('[data-preview-remove]');
    const card = button?.closest('.message-link-preview');
    if (!card || button.disabled) return;
    button.disabled = true;
    try {
        const result = await postForm(button.dataset.previewRemove, { csrf_token: getCsrfToken() });
        if (result?.success !== true) throw new Error('Link preview removal failed');
        document.querySelectorAll('.message-link-preview').forEach(node => {
            if (node.dataset.previewKey === card.dataset.previewKey) node.remove();
        });
    } catch {
        if (button.isConnected) showToast(uiText('link_preview_remove_failed'), 'error');
    } finally {
        button.disabled = false;
    }
});
