function bindThreadDialog() {
    const dialog = document.getElementById('message-thread');
    if (!dialog) return;
    const root = dialog.querySelector('[data-thread-root]');
    const pinned = dialog.querySelector('[data-thread-pinned]');
    const history = dialog.querySelector('.message-thread-history');
    const replies = dialog.querySelector('[data-thread-replies]');
    const older = dialog.querySelector('[data-thread-older]');
    const follow = dialog.querySelector('[data-thread-follow]');
    const status = dialog.querySelector('[data-thread-status]');
    const form = dialog.querySelector('[data-thread-form]');
    const input = form.elements.content;
    const submit = form.querySelector('button[type="submit"]');
    const quotePreview = form.querySelector('[data-thread-quote-preview]');
    const quoteText = form.querySelector('[data-thread-quote-text]');
    const picker = form.querySelector('[data-thread-attachment-picker]');
    const pendingFiles = form.querySelector('[data-thread-pending-attachments]');
    const attachmentsToggle = form.querySelector('[data-thread-attachments-toggle]');
    const attachmentsDrawer = form.querySelector('#thread-attachments-drawer');
    const attachmentCount = form.querySelector('[data-thread-attachment-count]');
    const selectFiles = form.querySelector('[data-thread-select-files]');
    const attachmentEmpty = form.querySelector('[data-thread-attachment-empty]');
    const attachmentProgress = form.querySelector('[data-thread-attachment-progress]');
    const attachmentError = form.querySelector('[data-thread-attachment-error]');
    const lightbox = dialog.querySelector('#thread-attachment-lightbox');
    const lightboxImage = dialog.querySelector('#thread-attachment-lightbox img');
    const renderedReplies = new WeakMap();
    let current = null;

    function responseNode(message, tag) {
        const container = document.createElement(tag);
        container.className = 'thread-message group';
        const avatar = document.createElement('div');
        avatar.className = 'thread-message-avatar';
        const identity = { username: message.author, user_number: message.user_number, user_id: message.user_id,
            avatar_url: message.avatar_url };
        avatar.append(document.createRange().createContextualFragment(renderAvatarMarkup(identity, 'w-10 h-10 mt-0.5')));
        const main = document.createElement('div');
        main.className = 'thread-message-main min-w-0 flex-1';
        const profile = getProfileUrlForUser(identity);
        const author = document.createElement(profile ? 'a' : 'strong');
        author.className = 'thread-message-author causette-accent text-sm font-bold leading-5';
        author.textContent = message.author;
        if (profile) author.href = profile;
        const quote = document.createElement('blockquote');
        quote.className = 'message-quote thread-message-quote';
        updateQuote(quote, message.quote);
        const body = document.createElement('div');
        body.className = 'message-body';
        const content = document.createElement('div');
        content.className = 'thread-message-content message-text text-zinc-200';
        content.append(createMessageContent(message.content));
        body.append(content);
        const meta = document.createElement('div');
        meta.className = 'thread-message-meta message-meta text-xs';
        const date = document.createElement('time');
        date.className = 'text-zinc-500';
        date.dataset.timelineTime = '';
        meta.append(date);
        const edited = document.createElement('span');
        edited.className = 'thread-message-edited text-zinc-500 italic';
        edited.hidden = !message.edited_at;
        edited.textContent = uiText('edited');
        meta.append(edited);
        main.append(author, quote, body, meta);
        if (message.link_preview) {
            const preview = createLinkPreview(message.link_preview, Number(current.id), tag === 'li' ? Number(message.id) : null,
                message.can_remove_link_preview === true);
            if (preview) meta.before(preview);
        }
        container.append(avatar, main);
        return container;
    }

    function updateQuote(container, quote) {
        container.replaceChildren();
        container.hidden = !quote;
        if (!quote) return;
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'thread-quote-link';
        button.title = uiText('goto_quoted_message');
        button.dataset.threadJump = String(quote.id);
        button.append(quoteSummary(quote));
        button.addEventListener('click', () => jumpToReply(Number(quote.id)));
        container.append(button);
    }

    function quoteSummary(message) {
        const summary = document.createDocumentFragment();
        const author = document.createElement('strong');
        author.className = 'message-quote-caption block text-zinc-300';
        author.textContent = message.author;
        const excerpt = document.createElement('span');
        excerpt.className = 'message-quote-excerpt block truncate text-zinc-400';
        excerpt.textContent = decodeStoredMentionsToPlainText(message.content) || uiText('attachment_label');
        summary.append(author, excerpt);
        return summary;
    }

    function refreshThreadTimeline(state) {
        if (!state?.rootMessage) return;
        function setDate(entry, message, earlier) {
            const date = entry.querySelector('[data-timeline-time]');
            const timestamp = String(message.created_at ?? '');
            const previousTimestamp = String(earlier?.created_at ?? '');
            const label = formatTimelineTimestamp(timestamp, previousTimestamp);
            date.dataset.utc = timestamp;
            date.dataset.previousUtc = previousTimestamp;
            date.title = timestamp;
            date.hidden = label === '';
            if (date.textContent !== label) date.textContent = label;
        }
        const key = message => message.user_id || message.user_number || message.author;
        setDate(root.firstElementChild, state.rootMessage);
        let earlier = state.rootMessage;
        for (const entry of replies.children) {
            const message = renderedReplies.get(entry);
            entry.toggleAttribute('data-thread-continuation', key(earlier) === key(message));
            setDate(entry, message, earlier);
            earlier = message;
        }
    }

    function threadIcon(name) {
        const icon = document.createElement('i');
        icon.className = 'fa-solid fa-' + name;
        icon.setAttribute('aria-hidden', 'true');
        return icon;
    }

    function attachmentPreview(file, url, pending) {
        if (url && ['image/jpeg', 'image/png', 'image/webp'].includes(file.mime_type)) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'block w-full';
            if (!pending && document.documentElement.dataset.imagePreview === 'collapsed') {
                const label = document.createElement('span');
                label.className = 'chat-image-filename';
                label.append(threadIcon('image'), file.original_name);
                button.append(label);
            } else {
                const image = document.createElement('img');
                image.className = 'w-full h-24 object-cover rounded-lg border border-zinc-700';
                image.alt = file.original_name;
                image.loading = 'lazy';
                image.decoding = 'async';
                image.src = url.href;
                button.append(image);
            }
            button.addEventListener('click', () => {
                lightboxImage.alt = file.original_name;
                lightboxImage.src = url.href;
                lightbox.showModal();
            });
            return button;
        }
        if (url && !pending && ['video/mp4', 'video/webm', 'video/matroska'].includes(file.mime_type)) {
            const video = document.createElement('video');
            video.controls = true;
            video.playsInline = true;
            video.preload = 'none';
            video.src = url.href;
            video.setAttribute('aria-label', file.original_name);
            return video;
        }

        const preview = document.createElement('div');
        preview.className = 'w-full h-24 rounded-lg border border-zinc-700 bg-zinc-900/70 flex flex-col items-center justify-center gap-1.5';
        const icon = threadIcon(file.is_deleted ? 'file-circle-xmark' : 'file');
        icon.className += ' text-2xl text-zinc-400';
        const label = document.createElement('span');
        label.className = 'text-xs text-zinc-300 text-center px-2';
        label.textContent = file.is_deleted
            ? uiText(file.delete_reason === 'expired' ? 'attachment_expired' : 'attachment_deleted')
            : '.' + file.file_extension.toUpperCase();
        preview.append(icon, label);
        return preview;
    }

    function attachmentCard(file, state = null) {
        const pending = state !== null;
        const card = document.createElement(pending ? 'li' : 'div');
        card.className = 'message-thread-attachment bg-zinc-800/70 border border-zinc-700 rounded-xl p-2';
        let url = null;
        if (!file.is_deleted && URL.canParse(file.url, location.href)) {
            const candidate = new URL(file.url, location.href);
            const prefix = appPath('/a/');
            if (candidate.origin === location.origin && !candidate.username && !candidate.password
                && candidate.pathname.startsWith(prefix)
                && /^\d{16}\/\d{16}\.[a-z0-9]+$/.test(candidate.pathname.slice(prefix.length))) {
                url = candidate;
            }
        }
        const name = document.createElement('div');
        name.className = 'mt-2 text-xs text-zinc-400 truncate';
        name.title = file.original_name;
        name.textContent = file.original_name;
        card.append(attachmentPreview(file, url, pending), name);
        if (file.is_deleted) return card;

        const detail = document.createElement('div');
        detail.className = 'text-xs text-zinc-400 flex items-center justify-between gap-2';
        const size = document.createElement('span');
        size.textContent = formatFileSize(file.file_size);
        detail.append(size);
        if (pending) {
            const remove = replyButton('delete_pending_attachment', () => removePendingFile(state, file.id), '', 'trash');
            remove.classList.add('message-thread-attachment-action', 'text-red-300', 'hover:text-red-200');
            remove.disabled = Boolean(state.upload || state.sending || state.removing);
            detail.append(remove);
        } else if (url) {
            const download = document.createElement('a');
            const downloadUrl = new URL(url);
            downloadUrl.searchParams.set('download', '1');
            download.href = downloadUrl.href;
            download.download = file.original_name;
            download.className = 'message-thread-attachment-action text-zinc-300 hover:text-zinc-100';
            download.title = uiText('download');
            download.setAttribute('aria-label', download.title);
            download.append(threadIcon('download'));
            detail.append(download);
        }
        card.append(detail);
        return card;
    }

    function renderReplyAttachments(reply) {
        const files = document.createElement('div');
        files.className = 'message-thread-attachment-grid';
        for (const raw of reply.attachments || []) {
            const file = normalizeAttachment(raw);
            if (file) files.append(attachmentCard(file));
        }
        return files;
    }

    function renderReplyReactions(entry, reply) {
        const toolbar = document.createElement('div');
        toolbar.className = 'message-thread-reactions';
        for (const reaction of reply.reactions || []) {
            const code = normalizeReactionCode(reaction.reaction_code);
            if (!code || reaction.count <= 0) continue;
            const badge = document.createElement('button');
            badge.type = 'button';
            badge.setAttribute('aria-pressed', String(reaction.reacted_by_current_user === true));
            const label = MESSAGE_REACTION_LABEL_BY_CODE.get(code) || uiText('emoji_catalog_fallback', {code});
            badge.setAttribute('aria-label', label + ' ' + reaction.count);
            const icon = document.createElement('img');
            icon.src = getReactionImageUrlByCode(code);
            icon.alt = '';
            badge.append(icon, ' ' + reaction.count);
            badge.addEventListener('click', () => selectReplyReaction(entry, code));
            toolbar.append(badge);
        }
        toolbar.hidden = toolbar.childElementCount === 0;
        return toolbar;
    }

    function selectReplyReaction(entry, code) {
        const reply = renderedReplies.get(entry);
        const selected = (reply.reactions || []).some(item => normalizeReactionCode(item.reaction_code) === code && item.reacted_by_current_user);
        changeReplyReaction(reply, selected ? '' : code);
    }

    function toggleReplyReactionPicker(entry) {
        const palette = entry.querySelector('.thread-message-palette');
        if (!palette.classList.contains('hidden')) {
            closeThreadReactionPicker();
            return;
        }
        closeThreadReactionPicker();
        const trigger = entry.querySelector('[data-reply-action="react"]');
        trigger.setAttribute('aria-expanded', 'true');
        showReactionPalette(palette, renderedReplies.get(entry).id, 'thread', code => {
            closeThreadReactionPicker(true);
            selectReplyReaction(entry, code);
        });
        palette.querySelector('input')?.focus();
    }

    function closeThreadReactionPicker(restoreFocus = false) {
        const palette = dialog.querySelector('.thread-message-palette:not(.hidden)');
        if (!palette) return false;
        palette.classList.add('hidden');
        const trigger = palette.closest('[data-thread-reply]')?.querySelector('[data-reply-action="react"]');
        trigger?.setAttribute('aria-expanded', 'false');
        if (restoreFocus) trigger?.focus();
        return true;
    }

    async function changeReplyReaction(reply, code) {
        const state = current;
        if (!state || state.blocked || state.reacting.has(reply.id)) return;
        const storageKey = reactionUsageKey();
        state.reacting.add(reply.id);
        state.mutationVersion += 1;
        try {
            const result = await postForm(`/api/threads/${state.id}/replies/${reply.id}/reaction`, {
                csrf_token: getCsrfToken(), reaction_code: code,
            }, {timeoutMs: 15000});
            if (code && Array.isArray(result?.reactions) && result.reactions.some(reaction =>
                reaction?.reaction_code === code && reaction.reacted_by_current_user === true
            )) {
                recordReactionUsage(code, storageKey);
            }
            if (current !== state || state.blocked) return;
            state.mutationVersion += 1;
            const entry = replies.querySelector(`[data-thread-reply="${Number(reply.id)}"]`);
            if (!Array.isArray(result?.reactions)) {
                status.textContent = uiActionError(result?.error, 'unable_to_update_reaction');
            } else if (entry && !entry.dataset.replyEditing) {
                const currentReply = renderedReplies.get(entry);
                addReply({...currentReply, reactions: result.reactions}, true);
            }
        } catch {
            if (current === state && !state.blocked) status.textContent = uiText('unable_to_update_reaction');
        } finally {
            state.reacting.delete(reply.id);
        }
    }

    function addReply(reply, replace = false) {
        const id = Number(reply.id);
        if (!Number.isSafeInteger(id) || id <= 0) return;
        const existing = replies.querySelector(`[data-thread-reply="${id}"]`);
        if (existing) {
            if (replace) updateReply(existing, reply);
            return existing;
        }
        const entry = responseNode(reply, 'li');
        entry.dataset.threadReply = String(id);
        renderedReplies.set(entry, reply);
        const meta = entry.querySelector('.thread-message-meta');
        const palette = document.createElement('div');
        palette.className = 'thread-message-palette hidden';
        meta.before(renderReplyAttachments(reply), palette);
        meta.querySelector('[data-timeline-time]').after(renderReplyReactions(entry, reply));
        entry.querySelector('.message-body').append(renderReplyActions(entry, reply));
        const next = Array.from(replies.children).find(node => Number(node.dataset.threadReply) > id);
        replies.insertBefore(entry, next ?? null);
        return entry;
    }

    function renderReplyActions(entry, reply) {
        const actions = document.createElement('div');
        actions.className = 'message-thread-reply-actions message-actions message-body-actions text-xs';
        const trigger = replyButton('react', () => toggleReplyReactionPicker(entry), 'react', 'face-smile');
        trigger.setAttribute('aria-expanded', String(Boolean(entry.querySelector('.thread-message-palette:not(.hidden)'))));
        actions.append(trigger);
        if (current?.canReply) {
            actions.append(replyButton('quote', () => selectQuote(renderedReplies.get(entry)), 'quote', 'reply'));
        }
        if (reply.can_edit) {
            actions.append(replyButton('edit', () => editReply(entry, renderedReplies.get(entry)), 'edit', 'pen'));
        }
        if (reply.can_delete) actions.append(replyButton('delete', () => confirmReplyDeletion(entry, reply.id), 'delete', 'trash'));
        if (current?.canPin) {
            const isPinned = Number(current.pin?.id) === Number(reply.id);
            const button = replyButton(isPinned ? 'unpin' : 'pin', () => setReplyPin(reply.id, !isPinned, entry), 'pin', 'thumbtack', chatLabel);
            button.setAttribute('aria-pressed', String(isPinned));
            actions.append(button);
        }
        if (typeof reply.saved === 'boolean') {
            const save = replyButton('save_message', () => saveReply(entry), 'save', 'bookmark');
            save.disabled = current?.saving.has(reply.id) === true;
            updateSaveButton(save, reply.saved);
            actions.append(save);
        }
        return actions;
    }

    function updateSaveButton(button, saved) {
        button.setAttribute('aria-pressed', String(saved));
        button.firstElementChild.classList.toggle('fa-solid', saved);
        button.firstElementChild.classList.toggle('fa-regular', !saved);
    }

    function updateReply(entry, reply) {
        const previous = renderedReplies.get(entry);
        const focusedAction = entry.contains(document.activeElement) && document.activeElement?.dataset.replyAction;
        renderedReplies.set(entry, reply);
        if (['author', 'user_number', 'avatar_url'].some(field => previous[field] !== reply[field])) {
            const updated = responseNode(reply, 'li');
            for (const selector of ['.thread-message-avatar', '.thread-message-author']) {
                entry.querySelector(selector).replaceWith(updated.querySelector(selector));
            }
        }
        if (previous.content !== reply.content) entry.querySelector('.thread-message-content').replaceChildren(createMessageContent(reply.content));
        if (JSON.stringify(previous.link_preview) !== JSON.stringify(reply.link_preview)
            || previous.can_remove_link_preview !== reply.can_remove_link_preview) {
            entry.querySelector('.message-link-preview')?.remove();
            if (reply.link_preview) {
                const preview = createLinkPreview(reply.link_preview, Number(current.id), Number(reply.id), reply.can_remove_link_preview === true);
                if (preview) entry.querySelector('.message-body').after(preview);
            }
        }
        if (JSON.stringify(previous.quote) !== JSON.stringify(reply.quote)) updateQuote(entry.querySelector('.thread-message-quote'), reply.quote);
        entry.querySelector('.thread-message-edited').hidden = !reply.edited_at;
        if (JSON.stringify(previous.attachments) !== JSON.stringify(reply.attachments)) {
            entry.querySelector('.message-thread-attachment-grid').replaceWith(renderReplyAttachments(reply));
        }
        if (JSON.stringify(previous.reactions) !== JSON.stringify(reply.reactions)) {
            entry.querySelector('.message-thread-reactions').replaceWith(renderReplyReactions(entry, reply));
        }
        if (previous.can_edit !== reply.can_edit || previous.can_delete !== reply.can_delete || typeof previous.saved !== typeof reply.saved) {
            refreshActions(entry);
        } else if (previous.saved !== reply.saved) {
            const button = entry.querySelector('[data-reply-action="save"]');
            if (button) updateSaveButton(button, reply.saved);
        }
        if (focusedAction && !entry.contains(document.activeElement)) {
            entry.querySelector(`[data-reply-action="${focusedAction}"]`)?.focus();
        }
    }

    function selectQuote(reply) {
        if (!current?.canReply || current.sending) return;
        showComposerQuote(current, reply);
        input.focus();
    }

    function showComposerQuote(state, reply) {
        state.quote = reply;
        quoteText.replaceChildren(reply ? quoteSummary(reply) : '');
        quotePreview.hidden = !reply;
    }

    async function saveReply(entry) {
        const state = current;
        const reply = renderedReplies.get(entry);
        const button = entry.querySelector('[data-reply-action="save"]');
        if (!state || state.blocked || !button || state.saving.has(reply.id)) return;
        state.saving.add(reply.id);
        button.disabled = true;
        state.mutationVersion += 1;
        try {
            const result = await postForm('/api/messages/saved', {
                csrf_token: getCsrfToken(), thread_reply_id: reply.id, saved: reply.saved ? '0' : '1',
            }, {timeoutMs: 15000});
            if (state !== current || state.blocked) return;
            const updatedEntry = replies.querySelector(`[data-thread-reply="${Number(reply.id)}"]`);
            if (!updatedEntry) return;
            if (typeof result?.saved === 'boolean') updateReply(updatedEntry, {...renderedReplies.get(updatedEntry), saved: result.saved});
            else status.textContent = uiActionError(result?.error, 'save_message_failed');
        } catch {
            if (state === current && !state.blocked) status.textContent = uiText('save_message_failed');
        } finally {
            state.mutationVersion += 1;
            state.saving.delete(reply.id);
            if (state === current && !state.blocked) {
                const control = replies.querySelector(`[data-thread-reply="${Number(reply.id)}"] [data-reply-action="save"]`);
                if (control) control.disabled = false;
            }
        }
    }

    function refreshActions(entry) {
        if (!entry || entry.dataset.replyEditing) return;
        const focusedAction = entry.contains(document.activeElement) && document.activeElement?.dataset.replyAction;
        const actions = renderReplyActions(entry, renderedReplies.get(entry));
        entry.querySelector('.message-thread-reply-actions').replaceWith(actions);
        if (focusedAction) actions.querySelector(`[data-reply-action="${focusedAction}"]`)?.focus();
    }

    function renderThreadPin(state, reply) {
        const revision = JSON.stringify([state.canPin, reply]);
        if (state.pinRevision === revision) return;
        state.pinRevision = revision;
        const previous = state.pin;
        state.pin = reply;
        pinned.replaceChildren();
        pinned.hidden = !reply;
        if (reply) {
            const header = document.createElement('span');
            header.className = 'thread-pin-title';
            header.append(threadIcon('thumbtack'), ' ' + chatLabel('pinned'));
            const link = document.createElement('button');
            link.type = 'button';
            link.className = 'thread-pin-link';
            link.title = chatLabel('goto_pin');
            link.append(quoteSummary(reply));
            link.addEventListener('click', () => jumpToReply(Number(reply.id)));
            pinned.append(header, link);
            if (state.canPin) {
                const unpin = replyButton('unpin', () => setReplyPin(reply.id, false), '', 'xmark', chatLabel);
                unpin.className = 'conversation-switcher-close';
                pinned.append(unpin);
            }
        }
        for (const id of new Set([previous?.id, reply?.id])) {
            if (id) refreshActions(replies.querySelector(`[data-thread-reply="${Number(id)}"]`));
        }
    }

    async function setReplyPin(id, pin, entry, force = false) {
        const state = current;
        if (!state?.canPin || state.blocked || state.pinning) return;
        state.pinning = true;
        state.mutationVersion += 1;
        const failure = pin ? 'pin_error' : 'unpin_error';
        try {
            const result = await postForm(`/api/threads/${state.id}/pin`, {
                csrf_token: getCsrfToken(), reply_id: id, pinned: pin ? '1' : '0', force_replace: force ? '1' : '0',
            }, {timeoutMs: 15000});
            if (state !== current || state.blocked) return;
            if (result?.requires_confirm && entry) {
                const editor = manageReply(entry, 'pin', 'pin', chatLabel);
                if (!editor) return;
                const prompt = document.createElement('p');
                prompt.textContent = chatLabel('replace_pin');
                editor.prepend(prompt);
                const replace = document.createElement('button');
                replace.type = 'submit';
                replace.textContent = chatLabel('pin');
                editor.append(replace);
                editor.addEventListener('submit', event => {
                    event.preventDefault();
                    editor.querySelector('button[type="button"]').click();
                    setReplyPin(id, true, entry, true);
                });
                replace.focus();
            } else if (result && Object.hasOwn(result, 'pinned_reply')) {
                renderThreadPin(state, result.pinned_reply);
                if (!pin && !entry) (replies.querySelector(`[data-thread-reply="${Number(id)}"] [data-reply-action="pin"]`) ?? history).focus();
            } else {
                status.textContent = uiActionError(result?.error, null) || chatLabel(failure);
            }
        } catch {
            if (state === current && !state.blocked) status.textContent = chatLabel(failure);
        } finally {
            state.mutationVersion += 1;
            state.pinning = false;
        }
    }

    function focusReply(id) {
        const entry = replies.querySelector(`[data-thread-reply="${id}"]`);
        if (!entry) return false;
        for (const highlighted of replies.querySelectorAll('[aria-current="true"]')) highlighted.removeAttribute('aria-current');
        entry.setAttribute('aria-current', 'true');
        entry.tabIndex = -1;
        entry.focus({preventScroll: true});
        entry.scrollIntoView({block: 'center'});
        return true;
    }

    function jumpToReply(id) {
        if (!Number.isSafeInteger(id) || id <= 0 || !current || current.blocked || focusReply(id)) return;
        if (current.request) {
            current.pendingJump = id;
            return;
        }
        load(current, 'target', id);
    }

    function replyButton(label, action, name, icon, translate = uiText) {
        const button = document.createElement('button');
        button.type = 'button';
        const text = translate(label);
        if (icon) {
            button.title = text;
            button.setAttribute('aria-label', text);
            button.append(threadIcon(icon));
        } else {
            button.textContent = text;
        }
        if (name) button.dataset.replyAction = name;
        button.addEventListener('click', action);
        return button;
    }

    function manageReply(entry, action, label, translate = uiText) {
        const actions = entry.querySelector('.message-thread-reply-actions');
        if (entry.dataset.replyEditing || !actions) return null;
        entry.dataset.replyEditing = 'true';
        actions.hidden = true;
        const editor = document.createElement('form');
        editor.className = 'message-thread-edit-form';
        editor.setAttribute('aria-label', translate(label));
        const cancel = replyButton('cancel', () => {
            editor.remove();
            delete entry.dataset.replyEditing;
            refreshActions(entry);
            entry.querySelector(`[data-reply-action="${action}"]`)?.focus();
        });
        editor.append(cancel);
        entry.querySelector('.thread-message-main').append(editor);
        return editor;
    }

    function editReply(entry, reply) {
        const editor = manageReply(entry, 'edit', 'thread_edit_label');
        if (!editor) return;
        const field = document.createElement('textarea');
        field.rows = 2;
        field.maxLength = 4096;
        field.value = reply.content;
        field.required = !reply.attachments?.length;
        field.setAttribute('aria-label', uiText('thread_edit_label'));
        editor.prepend(field);
        bindReplyMutation(editor, entry, reply.id, 'edit', 'save', () => ({content: field.value.trim()}));
        field.focus();
    }

    function confirmReplyDeletion(entry, id) {
        const editor = manageReply(entry, 'delete', 'thread_delete_confirm');
        if (!editor) return;
        const prompt = document.createElement('p');
        prompt.textContent = uiText('thread_delete_confirm');
        editor.prepend(prompt);
        bindReplyMutation(editor, entry, id, 'delete', 'delete', () => ({}));
        editor.querySelector('button').focus();
    }

    function bindReplyMutation(editor, entry, id, operation, label, fields) {
        const action = document.createElement('button');
        action.type = 'submit';
        action.textContent = uiText(label);
        editor.append(action);
        editor.addEventListener('submit', async event => {
            event.preventDefault();
            const state = current;
            if (!state || state.blocked || action.disabled) return;
            const failure = operation === 'edit' ? 'failed_to_edit_message' : 'failed_to_delete_message';
            const values = fields();
            status.textContent = '';
            const controls = Array.from(editor.elements);
            controls.forEach(control => { control.disabled = true; });
            try {
                const result = await postForm(`/api/threads/${state.id}/replies/${id}/${operation}`, {
                    csrf_token: getCsrfToken(), ...values,
                }, {timeoutMs: 15000});
                if (current !== state || state.blocked || !entry.isConnected) return;
                if (operation === 'edit' && Number(result?.reply?.id) === Number(id)) {
                    state.mutationVersion += 1;
                    editor.remove();
                    delete entry.dataset.replyEditing;
                    entry.querySelector('.message-thread-reply-actions').hidden = false;
                    addReply(result.reply, true)?.querySelector('[data-reply-action="edit"]')?.focus();
                } else if (operation === 'delete' && result?.deleted === true) {
                    state.mutationVersion += 1;
                    entry.remove();
                    if (Number(state.pin?.id) === Number(id)) renderThreadPin(state, null);
                    if (Number(state.quote?.id) === Number(id)) showComposerQuote(state, null);
                    refreshThreadTimeline(state);
                    (form.hidden ? history : input).focus();
                } else {
                    status.textContent = uiActionError(result?.error, failure);
                }
            } catch {
                if (current === state && !state.blocked) status.textContent = uiText(failure);
            } finally {
                controls.forEach(control => { control.disabled = false; });
            }
        });
    }

    function refreshBatch(state) {
        const entries = Array.from(replies.children);
        if (!entries.length) return [];
        const start = state.refreshOffset >= entries.length ? 0 : state.refreshOffset;
        const batch = entries.slice(start, start + 40);
        state.refreshOffset = start + batch.length;
        return batch.filter(entry => !entry.dataset.replyEditing);
    }

    function refreshReplies(state, data, previous) {
        if (!Array.isArray(data.refreshed)) return;
        const present = new Set(data.refreshed.map(reply => String(reply.id)));
        for (const entry of previous) {
            if (entry.dataset.replyEditing || present.has(entry.dataset.threadReply)) continue;
            if (Number(entry.dataset.threadReply) === Number(state.quote?.id)) {
                showComposerQuote(state, null);
                state.sendError = true;
                status.textContent = uiText('quoted_message_is_not_in_the_loaded_history');
            }
            entry.remove();
        }
        for (const reply of data.refreshed) {
            const entry = replies.querySelector(`[data-thread-reply="${Number(reply.id)}"]`);
            if (!entry?.dataset.replyEditing) addReply(reply, true);
        }
    }

    function reset() {
        if (!current) return;
        clearInterval(current.timer);
        if (current.readFrame !== null) cancelAnimationFrame(current.readFrame);
        current.request?.abort();
        current.upload?.abort();
        current = null;
        delete dialog.dataset.loadedThreadId;
    }

    function renderPendingFiles(state) {
        const busy = Boolean(state.upload || state.sending || state.removing);
        submit.disabled = busy;
        if (!pendingFiles) return;
        const count = state.files.length;
        pendingFiles.replaceChildren(...state.files.map(file => attachmentCard(file, state)));
        pendingFiles.hidden = count === 0;
        attachmentCount.textContent = count ? String(count) : '';
        attachmentCount.hidden = count === 0;
        if (attachmentEmpty) attachmentEmpty.hidden = count > 0;
        if (picker) picker.disabled = busy;
        if (selectFiles) selectFiles.disabled = busy;
        attachmentsToggle.hidden = !picker && count === 0;
        if (attachmentsToggle.hidden) setThreadAttachmentsOpen(false);
    }

    function setThreadAttachmentsOpen(open) {
        attachmentsDrawer.hidden = !open;
        attachmentsToggle.setAttribute('aria-expanded', String(open));
    }

    function showThreadAttachmentError(message) {
        attachmentError.textContent = message;
        attachmentError.hidden = !message;
    }

    function updateThreadUploadProgress(ratio, processing = false) {
        const meter = attachmentProgress.querySelector('progress');
        const uploadStatus = attachmentProgress.querySelector('[role="status"]');
        uploadStatus.textContent = uiText(processing ? 'attachment_processing' : 'attachment_uploading');
        if (ratio === null) meter.removeAttribute('value');
        else meter.value = ratio * 100;
        meter.classList.toggle('hidden', processing);
    }

    async function removePendingFile(state, id) {
        if (current !== state || state.blocked || state.upload || state.sending || state.removing) return;
        state.removing = true;
        showThreadAttachmentError('');
        renderPendingFiles(state);
        try {
            const result = await postForm('/api/attachments/delete', {
                csrf_token: getCsrfToken(), attachment_id: String(id), pending_only: '1',
            }, {timeoutMs: 15000});
            if (current !== state || state.blocked) return;
            if (!result?.success && result?.error !== 'attachment_unavailable') {
                showThreadAttachmentError(uiActionError(result?.error, 'unable_to_delete_attachment'));
                return;
            }
            state.files = state.files.filter(file => file.id !== id);
        } catch {
            if (current === state && !state.blocked) showThreadAttachmentError(uiText('unable_to_delete_attachment'));
        } finally {
            state.removing = false;
            if (current === state && !state.blocked) {
                renderPendingFiles(state);
                if (!attachmentsDrawer.hidden) selectFiles?.focus();
            }
        }
    }

    attachmentsToggle?.addEventListener('click', () => setThreadAttachmentsOpen(attachmentsDrawer.hidden));
    selectFiles?.addEventListener('click', () => picker.click());
    picker?.addEventListener('change', async () => {
        const state = current;
        const files = Array.from(picker.files || []);
        picker.value = '';
        if (!state || state.blocked || form.hidden || state.upload || state.sending || state.removing || !files.length) return;
        setThreadAttachmentsOpen(true);
        showThreadAttachmentError('');
        if (state.files.length + files.length > Number(picker.dataset.maxCount)) {
            showThreadAttachmentError(uiText('attachment_batch_too_large'));
            return;
        }
        if (!filesMatchAcceptedExtensions(files, picker.accept)) {
            showThreadAttachmentError(uiText('attachment_invalid_type'));
            return;
        }
        const request = new AbortController();
        state.upload = request;
        renderPendingFiles(state);
        attachmentProgress.hidden = false;
        const totalBytes = files.reduce((total, file) => total + Math.max(1, file.size), 0);
        let uploadedBytes = 0;
        let failure = '';
        try {
            for (const file of files) {
                if (current !== state || request.signal.aborted) break;
                const data = new FormData();
                data.append('csrf_token', getCsrfToken());
                data.append('chat_id', String(state.chatId));
                data.append('thread_root_id', String(state.id));
                data.append('attachment', file);
                const bytes = Math.max(1, file.size);
                updateThreadUploadProgress(uploadedBytes / totalBytes);
                const uploaded = await uploadMultipart('/api/attachments/upload', data, (ratio, processing) => {
                    if (current === state && !state.blocked) {
                        updateThreadUploadProgress(ratio === null ? null : (uploadedBytes + bytes * ratio) / totalBytes, processing);
                    }
                }, request.signal);
                if (current !== state || state.blocked) break;
                const payload = JSON.parse(uploaded.text);
                const attachment = normalizeAttachment(payload?.attachment);
                if (uploaded.status < 200 || uploaded.status >= 300 || !payload?.success || !attachment) {
                    failure = uiActionError(payload?.error, uploaded.status === 413 ? 'attachment_too_large' : 'attachment_upload_failed');
                    break;
                }
                uploadedBytes += bytes;
                state.files.push(attachment);
                renderPendingFiles(state);
            }
        } catch {
            failure = uiText('attachment_upload_failed');
        } finally {
            state.upload = null;
            if (current === state && !state.blocked) {
                attachmentProgress.hidden = true;
                showThreadAttachmentError(failure);
                renderPendingFiles(state);
            }
        }
    });

    function queueVisibleThreadRead(state) {
        if (!state?.tracksRead || state.readFrame !== null || state.markingRead || document.hidden) return;
        state.readFrame = requestAnimationFrame(async () => {
            state.readFrame = null;
            if (state !== current || !dialog.open || lightbox.open || state.blocked || document.hidden) return;
            const bounds = history.getBoundingClientRect();
            const top = Math.max(0, bounds.top);
            const bottom = Math.min(document.documentElement.clientHeight, bounds.bottom);
            let reply = replies.lastElementChild;
            // A just-sent reply may be visible before the next page fills in intervening replies.
            while (reply && (Number(reply.dataset.threadReply) > state.loadedThrough
                || reply.getBoundingClientRect().bottom > bottom + 1)) {
                reply = reply.previousElementSibling;
            }
            if (!reply || reply.getBoundingClientRect().bottom <= top) return;
            const through = Number(reply.dataset.threadReply);
            if (!Number.isSafeInteger(through) || through <= state.readThrough) return;

            state.markingRead = true;
            let confirmed = false;
            try {
                const result = await postForm(`/api/threads/${state.id}/read`, {
                    csrf_token: getCsrfToken(), reply_id: through,
                }, {timeoutMs: 15000});
                if (state !== current || state.blocked || result?.success !== true) return;
                state.readThrough = through;
                if (typeof result.thread_unread === 'boolean') updateThreadBadgeUnread(state.id, result.thread_unread);
                confirmed = true;
            } catch {
                // Retry on the next visible refresh or scroll.
            } finally {
                state.markingRead = false;
                if (confirmed) queueVisibleThreadRead(state);
            }
        });
    }

    async function load(state, direction, targetId = null) {
        if (state.request || state.blocked) return;
        const request = new AbortController();
        const followVersion = state.followVersion;
        const mutationVersion = state.mutationVersion;
        const refresh = direction === 'later' ? refreshBatch(state) : [];
        state.request = request;
        const query = new URLSearchParams();
        if (direction === 'initial' && state.replyId) query.set('reply', String(state.replyId));
        if (direction === 'target') query.set('reply', String(targetId));
        if (direction === 'earlier') query.set('before', replies.firstElementChild?.dataset.threadReply || '');
        if (direction === 'later') query.set('after', String(state.loadedThrough));
        if (refresh.length) query.set('refresh', refresh.map(entry => entry.dataset.threadReply).join(','));
        try {
            const route = appPath(`/api/threads/${state.id}`);
            let response = await fetch(`${route}?${query}`, {signal: request.signal});
            if (current !== state || request.signal.aborted) return;
            const retryWithoutReply = response.status === 404 && direction === 'initial' && query.has('reply');
            if (retryWithoutReply) {
                response = await fetch(route, {signal: request.signal});
            }
            const data = await response.json();
            if (current !== state || request.signal.aborted) return;
            const belongsToChat = Number(data.chat_id) === state.chatId;
            if (!response.ok || !belongsToChat || !data.root || !Array.isArray(data.replies)) {
                if (direction === 'target' && response.status === 404) {
                    status.textContent = uiText('quoted_message_is_not_in_the_loaded_history');
                    return;
                }
                status.textContent = uiActionError(data?.error, 'thread_load_failed');
                if ((response.ok && !belongsToChat) || [401, 403, 404].includes(response.status)) {
                    state.blocked = true;
                    form.hidden = true;
                    older.hidden = true;
                    follow.hidden = true;
                    state.upload?.abort();
                    delete dialog.dataset.loadedThreadId;
                    root.replaceChildren();
                    state.rootMessage = null;
                    replies.replaceChildren();
                    showComposerQuote(state, null);
                    renderThreadPin(state, null);
                }
                return;
            }
            if (retryWithoutReply) state.replyId = null;
            dialog.dataset.loadedThreadId = String(state.id);
            follow.hidden = false;
            if (state.followVersion === followVersion && !state.followingPending) {
                follow.setAttribute('aria-pressed', String(data.following === true));
            }
            const rootRevision = JSON.stringify(data.root);
            if (rootRevision !== state.rootRevision) {
                root.replaceChildren(responseNode(data.root, 'article'));
                state.rootRevision = rootRevision;
                state.rootMessage = data.root;
            }
            form.hidden = !data.can_reply;
            if (direction === 'initial' && Array.isArray(data.pending_attachments)) {
                state.files = data.pending_attachments.map(normalizeAttachment).filter(Boolean);
                renderPendingFiles(state);
            }
            const previousHeight = history.scrollHeight;
            const atBottom = previousHeight - history.scrollTop - history.clientHeight < 24;
            if (state.mutationVersion !== mutationVersion) return;
            const permissionsChanged = state.canReply !== data.can_reply || state.canPin !== (data.can_pin === true);
            state.canReply = data.can_reply;
            state.canPin = data.can_pin === true;
            if (permissionsChanged) {
                for (const entry of replies.children) refreshActions(entry);
            }
            if (Object.hasOwn(data, 'pinned_reply')) renderThreadPin(state, data.pinned_reply);
            refreshReplies(state, data, refresh);
            if (direction === 'target') {
                replies.replaceChildren();
                state.refreshOffset = 0;
                state.loadedThrough = 0;
                state.replyId = targetId;
            }
            data.replies.forEach(reply => addReply(reply));
            refreshThreadTimeline(state);
            if (direction === 'target') {
                state.loadedThrough = Math.max(state.loadedThrough, Number(data.replies.at(-1)?.id) || 0);
                older.hidden = !data.has_older;
                focusReply(targetId);
            } else if (direction !== 'earlier') {
                state.loadedThrough = Math.max(state.loadedThrough, Number(data.replies.at(-1)?.id) || 0);
                if (direction === 'initial' && state.replyId) {
                    focusReply(state.replyId);
                } else if (direction === 'initial' || (atBottom && !state.replyId)) {
                    history.scrollTop = history.scrollHeight;
                }
            } else {
                history.scrollTop += history.scrollHeight - previousHeight;
            }
            if (direction === 'initial' || direction === 'earlier') older.hidden = !data.has_older;
            if (!state.sendError && !state.upload && !state.removing) status.textContent = '';
            state.loaded = true;
            state.tracksRead = data.tracks_read === true;
            queueVisibleThreadRead(state);
        } catch {
            if (current === state && !request.signal.aborted && !state.sendError) {
                status.textContent = uiText('thread_load_failed');
            }
        } finally {
            state.request = null;
            if (state === current && !state.blocked && state.pendingJump) {
                const pending = state.pendingJump;
                state.pendingJump = null;
                jumpToReply(pending);
            }
        }
    }

    function openThread(id, replyId = null, returnFocus = false) {
        const chatId = Number(currentChat?.id);
        if (!Number.isSafeInteger(id) || id <= 0 || !(chatId > 0) || dialog.open) return;
        reset();
        const state = {id, chatId, replyId, returnFocus, loadedThrough: 0, readFrame: null, readThrough: 0, request: null, pending: null, followVersion: 0,
            mutationVersion: 0, refreshOffset: 0, files: [], reacting: new Set(), saving: new Set(), quote: null, pin: null, canPin: false};
        current = state;
        root.replaceChildren();
        replies.replaceChildren();
        pinned.hidden = true;
        pinned.replaceChildren();
        quotePreview.hidden = true;
        quoteText.replaceChildren();
        older.hidden = true;
        form.hidden = true;
        follow.hidden = true;
        follow.disabled = false;
        submit.disabled = false;
        input.value = '';
        renderPendingFiles(state);
        status.textContent = uiText('thread_loading');
        dialog.showModal();
        load(state, 'initial');
        state.timer = setInterval(() => {
            if (document.visibilityState === 'visible') load(state, state.loaded ? 'later' : 'initial');
        }, 8000);
    }

    function openFromLocation() {
        const params = new URLSearchParams(location.search);
        const replyId = Number(params.get('reply'));
        openThread(Number(params.get('thread')), Number.isSafeInteger(replyId) && replyId > 0 ? replyId : null);
    }

    document.addEventListener('click', event => {
        const button = event.target.closest('button[data-thread-id]');
        if (button) openThread(Number(button.dataset.threadId), null, true);
    });

    older.addEventListener('click', () => {
        if (current && replies.firstElementChild) load(current, 'earlier');
    });
    follow.addEventListener('click', async () => {
        const state = current;
        if (!state || state.blocked || state.followingPending) return;
        const following = follow.getAttribute('aria-pressed') !== 'true';
        state.followingPending = true;
        state.followVersion += 1;
        follow.disabled = true;
        try {
            const result = await postForm(`/api/threads/${state.id}/follow`, {
                csrf_token: getCsrfToken(), following: following ? '1' : '0',
            }, {timeoutMs: 15000});
            if (current !== state || state.blocked) return;
            if (typeof result?.following === 'boolean') follow.setAttribute('aria-pressed', String(result.following));
            else status.textContent = uiActionError(result?.error, 'thread_follow_failed');
        } catch {
            if (current === state && !state.blocked) status.textContent = uiText('thread_follow_failed');
        } finally {
            state.followingPending = false;
            state.followVersion += 1;
            if (current === state) follow.disabled = false;
        }
    });
    input.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) return;
        event.preventDefault();
        if (!submit.disabled) form.requestSubmit();
    });
    form.querySelector('[data-thread-quote-clear]').addEventListener('click', () => selectQuote(null));

    form.addEventListener('submit', async event => {
        event.preventDefault();
        const state = current;
        const content = input.value.trim();
        if (!state || state.blocked || state.sending || state.upload || state.removing || (!content && !state.files.length)) return;
        const attachmentIds = state.files.map(file => file.id).join(',');
        const quoteId = state.quote?.id ?? null;
        if (state.pending?.content !== content || state.pending?.attachmentIds !== attachmentIds || state.pending?.quoteId !== quoteId) {
            state.pending = {content, attachmentIds, quoteId, key: crypto.randomUUID()};
        }
        state.sending = true;
        state.sendError = false;
        renderPendingFiles(state);
        status.textContent = '';
        try {
            const result = await postForm(`/api/threads/${state.id}`, {
                csrf_token: getCsrfToken(), content, client_key: state.pending.key, attachment_ids: attachmentIds,
                ...(quoteId ? { quoted_reply_id: quoteId } : {}),
            }, {timeoutMs: 15000});
            if (current !== state || state.blocked) return;
            if (!result?.reply) {
                state.sendError = true;
                status.textContent = uiActionError(result?.error, 'thread_send_failed');
                return;
            }
            if (!state.replyId) {
                addReply(result.reply);
                refreshThreadTimeline(state);
                history.scrollTop = history.scrollHeight;
            }
            showComposerQuote(state, null);
            if (input.value.trim() === content) input.value = '';
            state.files = [];
            state.pending = null;
            setThreadAttachmentsOpen(false);
            input.focus();
            load(state, 'later');
        } catch {
            if (current === state && !state.blocked) {
                state.sendError = true;
                status.textContent = uiText('thread_send_failed');
            }
        } finally {
            state.sending = false;
            if (current === state && !state.blocked) renderPendingFiles(state);
        }
    });
    history.addEventListener('scroll', () => queueVisibleThreadRead(current), {passive: true});
    document.addEventListener('visibilitychange', () => queueVisibleThreadRead(current));

    const isBackdrop = event => {
        if (event.target !== dialog) return false;
        const rect = dialog.getBoundingClientRect();
        return event.clientX < rect.left || event.clientX >= rect.right
            || event.clientY < rect.top || event.clientY >= rect.bottom;
    };
    let backdropPressed = false;
    dialog.addEventListener('pointerdown', event => { backdropPressed = isBackdrop(event); });
    dialog.addEventListener('click', event => {
        if (backdropPressed && isBackdrop(event)) dialog.close();
        if (!event.target.closest('.thread-message-palette, [data-reply-action="react"]')) closeThreadReactionPicker();
        backdropPressed = false;
    });
    dialog.querySelector('[data-thread-close]').addEventListener('click', () => dialog.close());
    dialog.querySelector('[data-thread-lightbox-close]').addEventListener('click', () => lightbox.close());
    lightbox.addEventListener('click', event => { if (event.target === lightbox) lightbox.close(); });
    lightbox.addEventListener('keydown', event => { if (event.key === 'Escape') event.stopPropagation(); });
    lightbox.addEventListener('close', () => {
        if (lightbox.open) return;
        lightboxImage.removeAttribute('src');
        queueVisibleThreadRead(current);
    });
    dialog.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        event.preventDefault();
        event.stopPropagation();
        if (closeThreadReactionPicker(true)) return;
        if (attachmentsDrawer && !attachmentsDrawer.hidden) {
            setThreadAttachmentsOpen(false);
            attachmentsToggle.focus();
            return;
        }
        dialog.close();
    });
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        const returnId = current?.returnFocus ? current.id : null;
        if (lightbox.open) lightbox.close();
        setThreadAttachmentsOpen(false);
        attachmentProgress.hidden = true;
        showThreadAttachmentError('');
        reset();
        if (returnId !== null) {
            document.querySelector(`#messages button[data-thread-id="${returnId}"]`)?.focus({preventScroll: true});
        }
    });
    registerRouteLifecycleHook('before', () => {
        if (dialog.open) dialog.close();
        reset();
    });
    registerRouteLifecycleHook('after', openFromLocation);
    queueMicrotask(openFromLocation);
}
