const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync } = require('node:fs');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

const origin = 'https://causette-thread.test';
const mount = '/mount';
const chat = mount + '/c/1000-0000-0000-0001';
const publicRoot = resolve(__dirname, '../public_html');
const file = {
    id: 76, original_name: 'Thread notes <plain>.png', file_extension: 'png', mime_type: 'image/png',
    file_size: 2048, url: mount + '/a/1000000000000001/1000000000000076.png',
};
const pixel = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAACklEQVR4nGNgAAIAAAUAAXpeqz8AAAAASUVORK5CYII=', 'base64');
const root = { id: 91, author: 'Fixture', content: 'Original thread message', created_at: '2026-11-22 23:59:15' };
const reply = {
    ...root, id: 33, content: 'Reply with media', created_at: '2026-11-22 23:59:45', can_edit: true, can_delete: true,
    attachments: [file, { ...file, id: 77, original_name: 'Expired notes.png', url: '', is_deleted: true, delete_reason: 'expired' }],
    reactions: [],
};
const nextDay = { ...root, id: 34, author: 'Other', content: 'After local midnight', created_at: '2026-11-23 00:00:10',
    reactions: [{ reaction_code: '1F44D', count: 2 }] };
const checks = [];

function render(language, variant = '') {
    return execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-thread-dialogs', language, variant,
    ], { encoding: 'utf8' });
}

async function check(name, run) {
    try {
        await run();
    } catch (error) {
        checks.push(name + ': ' + error.message);
    }
}

async function assertInsetQuote(quote) {
    const appearance = await quote.evaluate(element => {
        const style = getComputedStyle(element);
        return {
            inset: parseFloat(style.borderInlineStartWidth),
            endBorder: style.borderInlineEndWidth,
            radius: style.borderRadius,
            background: style.backgroundColor,
            fontSize: parseFloat(style.fontSize),
            width: element.getBoundingClientRect().width,
            available: element.parentElement.getBoundingClientRect().width,
        };
    });
    assert.ok(appearance.inset >= 3, 'The quote has a distinct leading rule.');
    assert.ok(appearance.fontSize >= 15, 'The excerpt stays close to the size of the conversation text.');
    assert.equal(appearance.endBorder, '0px', 'The quote has no surrounding frame.');
    assert.equal(appearance.radius, '0px');
    assert.notEqual(appearance.background, 'rgba(0, 0, 0, 0)', 'The quote has a subtle background.');
    assert.ok(appearance.width < appearance.available, 'The background ends before the edge of the message.');
}

async function open(page, html, { threadResponse, readReply } = {}) {
    let removing = false;
    let pinned = null;
    let saved = false;
    const uploads = [];
    const sent = [];
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin || !url.pathname.startsWith(mount + '/')) return route.abort();
        if (url.pathname === chat) {
            const nonce = html.match(/nonce="([^"]+)"/)[1];
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html, headers: {
                'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; style-src 'self'`,
            } });
        }
        if (url.pathname.startsWith(mount + '/assets/')) {
            const asset = resolve(publicRoot, '.' + url.pathname.slice(mount.length));
            if (existsSync(asset)) return route.fulfill({ path: asset });
        }
        if (url.pathname === file.url) return route.fulfill({ contentType: 'image/png', body: pixel });
        if (url.pathname === mount + '/api/threads/91') {
            if (request.method() === 'POST') {
                const fields = Object.fromEntries(new URLSearchParams(request.postData()));
                sent.push(fields);
                return route.fulfill({ json: { reply: {
                    ...nextDay, id: 35, content: fields.content, quote: { id: reply.id, author: reply.author, content: reply.content },
                } } });
            }
            if (threadResponse) return threadResponse(route, url.searchParams);
            return route.fulfill({ json: {
                root, replies: [{ ...reply, saved }, nextDay], chat_id: 101, can_reply: true, can_pin: true,
                pinned_reply: pinned, pending_attachments: removing ? [] : [file],
            } });
        }
        if (url.pathname === mount + '/api/threads/91/pin') {
            const fields = new URLSearchParams(request.postData());
            assert.equal(fields.get('reply_id'), '33');
            pinned = fields.get('pinned') === '1' ? reply : null;
            return route.fulfill({ json: { pinned_reply: pinned } });
        }
        if (url.pathname === mount + '/api/threads/91/read') {
            readReply?.(Number(new URLSearchParams(request.postData()).get('reply_id')));
            return route.fulfill({ json: { success: true, thread_unread: false } });
        }
        if (url.pathname === mount + '/api/messages/saved') {
            const fields = new URLSearchParams(request.postData());
            assert.equal(fields.get('thread_reply_id'), '33');
            saved = fields.get('saved') === '1';
            return route.fulfill({ json: { saved } });
        }
        if (url.pathname === mount + '/api/attachments/delete') {
            removing = true;
            return route.fulfill({ json: { success: true } });
        }
        if (url.pathname === mount + '/api/attachments/upload') {
            uploads.push(request.postData());
            return route.fulfill({ json: { success: true, attachment: file } });
        }
        if (url.pathname.endsWith('/draft')) return route.fulfill({ json: { text: '', revision: 0 } });
        return route.fulfill({ json: { success: true, chats: [], notifications: [], call: null } });
    });
    page.setDefaultTimeout(2500);
    await page.goto(origin + chat);
    return { uploads, sent };
}

async function checkChangingHistory(browser) {
    const page = await browser.newPage({ timezoneId: 'UTC' });
    await page.clock.install();
    const olderReply = { ...reply, id: 11, content: 'Old pinned reply', attachments: [] };
    const middle = { ...nextDay, id: 20, content: 'Reply between windows' };
    let removeQuote = false;
    await open(page, render('en'), { threadResponse: (route, query) => {
        const target = query.has('reply');
        const after = query.get('after');
        return route.fulfill({ json: {
            root, chat_id: 101, can_reply: true, can_pin: true, pinned_reply: olderReply,
            replies: target ? [olderReply] : after === '11' ? [middle, nextDay] : after === null ? [reply, nextDay] : [],
            refreshed: [olderReply, reply, middle, nextDay].filter(item => (
                query.get('refresh')?.split(',').includes(String(item.id)) && !(removeQuote && item.id === middle.id)
            )),
        } });
    } });
    const thread = page.locator('#message-thread');
    await page.locator('.message-thread-badge[data-thread-id="91"]').click();
    await thread.getByText('Reply with media').waitFor();
    await thread.locator('.thread-pin-link').click();
    await thread.locator('[data-thread-reply="11"][aria-current="true"]').waitFor();
    await page.clock.fastForward(8001);
    const entry = thread.locator('[data-thread-reply="20"]');
    await entry.waitFor();
    await entry.locator('[data-reply-action="quote"]').click();
    const composer = thread.locator('#message-thread-input');
    await composer.fill('Draft remains');
    removeQuote = true;
    await page.clock.fastForward(8001);
    await entry.waitFor({ state: 'detached' });
    assert.equal(await thread.locator('[data-thread-quote-preview]').isVisible(), false);
    assert.equal(await composer.inputValue(), 'Draft remains');
    await page.close();
}

async function checkReadAfterSending(browser) {
    const page = await browser.newPage({ timezoneId: 'UTC', viewport: { width: 1200, height: 900 } });
    const acknowledged = [];
    const catchUp = Promise.withResolvers();
    await open(page, render('en'), {
        async threadResponse(route, query) {
            const after = query.get('after');
            const thread = { root, chat_id: 101, can_reply: true, tracks_read: true };
            const first = { ...reply, content: 'First loaded reply', attachments: [] };
            if (after === null) return route.fulfill({ json: { ...thread, replies: [first] } });

            await catchUp.promise;
            const later = after === '33' ? [nextDay, { ...nextDay, id: 35, content: 'My new reply' }] : [];
            return route.fulfill({ json: { ...thread, replies: later, refreshed: [first] } });
        },
        readReply: id => acknowledged.push(id),
    });

    try {
        const dialog = page.locator('#message-thread');
        const history = dialog.locator('.message-thread-history');
        const waitForRead = () => page.waitForResponse(response => new URL(response.url()).pathname === mount + '/api/threads/91/read');
        await Promise.all([waitForRead(), page.locator('.message-thread-badge[data-thread-id="91"]').click()]);
        assert.deepEqual(acknowledged, [33]);

        const input = dialog.locator('#message-thread-input');
        await input.fill('My new reply');
        const [request] = await Promise.all([
            page.waitForRequest(request => request.method() === 'GET'
                && new URL(request.url()).pathname === mount + '/api/threads/91'),
            input.press('Enter'),
        ]);
        await dialog.getByText('My new reply').waitFor();
        assert.equal(new URL(request.url()).searchParams.get('after'), '33', 'The catch-up request starts after the last loaded reply');
        assert.equal(await dialog.locator('[data-thread-reply="34"]').count(), 0);
        await history.evaluate(element => new Promise(resolve => {
            element.dispatchEvent(new Event('scroll'));
            requestAnimationFrame(() => requestAnimationFrame(resolve));
        }));
        // A request sent from the animation frame must reach the fixture before this assertion.
        await page.waitForTimeout(100);
        assert.deepEqual(acknowledged, [33], 'Sending a reply must not acknowledge replies missing from the timeline');

        const read = waitForRead();
        catchUp.resolve();
        await dialog.locator('[data-thread-reply="34"]').waitFor();
        await read;
        assert.deepEqual(acknowledged, [33, 35]);
    } finally {
        catchUp.resolve();
        await page.close();
    }
}

async function run() {
    const browser = await chromium.launch({ args: ['--disable-background-networking'] });
    try {
        for (const language of ['en', 'fr']) {
            const page = await browser.newPage(language === 'fr'
                ? { timezoneId: 'UTC', viewport: { width: 360, height: 680 }, isMobile: true, hasTouch: true }
                : { timezoneId: 'UTC', viewport: { width: 1200, height: 800 } });
            const { uploads, sent } = await open(page, render(language));
            await check(language + ' compact timeline quote and composer preview', async () => {
                const timelineQuote = page.locator('[data-message-id="93"]').getByText('A short quote', { exact: true }).locator('..');
                await assertInsetQuote(timelineQuote);
                await timelineQuote.click();
                await page.waitForFunction(() => document.querySelector('[data-message-id="91"]').style.backgroundColor !== '');
                const main = page.locator('[data-message-id="93"] > div').nth(1);
                await main.evaluate(element => element.prepend(document.createRange().createContextualFragment(
                    renderQuotedMessageBlock({ quoted_content: 'A new quote', quoted_username: 'fixture', quoted_message_id: 92 })
                )));
                const refreshedQuote = main.locator('[data-quoted-message-id="92"]');
                await assertInsetQuote(refreshedQuote);
                await refreshedQuote.locator('.message-quote-excerpt').evaluate(excerpt => {
                    excerpt.textContent = 'A longer quoted message stays narrower than its container. '.repeat(12);
                });
                await assertInsetQuote(refreshedQuote);
                await refreshedQuote.evaluate(element => element.remove());

                const original = page.locator('[data-message-id="91"]');
                if (language === 'en') await original.hover();
                await original.locator('.js-quote-link').click();
                const preview = page.locator('#quote-preview');
                await assertInsetQuote(preview);
                assert.equal(await preview.evaluate(element => getComputedStyle(element).position), 'static',
                    'The draft stays inside the composer rather than obscuring the conversation.');
                assert.ok((await preview.boundingBox()).y < (await page.locator('#message-input').boundingBox()).y);
                await page.locator('#quote-preview-cancel').click();
                await preview.waitFor({ state: 'hidden' });
            });
            await check(language + ' timeline badge', async () => {
                const badge = page.locator('.message-meta .message-thread-badge[data-thread-id="91"]');
                assert.equal(await badge.count(), 1);
                assert.equal(await badge.textContent(), '3');
                assert.equal(await badge.getAttribute('data-thread-unread'), 'true');
                assert.match(await badge.getAttribute('aria-label'), language === 'fr' ? /non lue/ : /unread/i);
                const opacity = await badge.evaluate(button => getComputedStyle(button).opacity);
                assert.equal(opacity, '1');
                assert.ok((await badge.boundingBox()).height >= 24);
                const readBadge = page.locator('.message-thread-badge[data-thread-id="92"]');
                assert.equal(await readBadge.textContent(), '1');
                assert.equal(await readBadge.getAttribute('data-thread-unread'), 'false');
                assert.equal(await page.locator('.message-thread-trigger[data-thread-id="93"]').count(), 1);
                assert.equal(await page.locator('.message-thread-badge[data-thread-id="93"]').count(), 0);
            });
            const thread = page.locator('#message-thread');
            const badge = page.locator('.message-meta .message-thread-badge[data-thread-id="91"]');
            if (await badge.count()) {
                await badge.click();
            } else {
                await page.locator('button[data-thread-id="91"]').press('Enter');
            }
            await thread.getByText('Reply with media').waitFor();
            const entry = thread.locator('[data-thread-reply="33"]');
            await check(language + ' timeline timestamp grouping', async () => {
                const sameDay = entry.locator('[data-timeline-time]');
                assert.equal(await sameDay.getAttribute('data-previous-utc'), root.created_at);
                assert.equal(await sameDay.isVisible(), false, 'A reply within one minute uses the normal compact rule');
                const midnight = thread.locator('[data-thread-reply="34"] [data-timeline-time]');
                await midnight.waitFor();
                assert.equal(await midnight.textContent(), await page.evaluate(
                    ([date, previous]) => formatTimelineTimestamp(date, previous), [nextDay.created_at, reply.created_at],
                ));
            });

            await check(language + ' reply action icons', async () => {
                const actions = language === 'fr'
                    ? { react: ['Réagir', 'face-smile'], edit: ['Modifier', 'pen'], delete: ['Supprimer', 'trash'] }
                    : { react: ['React', 'face-smile'], edit: ['Edit', 'pen'], delete: ['Delete', 'trash'] };
                for (const [action, [label, icon]] of Object.entries(actions)) {
                    const button = entry.locator(`[data-reply-action="${action}"]`);
                    assert.equal(await button.getAttribute('aria-label'), label);
                    assert.equal(await button.getAttribute('title'), label);
                    assert.equal(await button.locator(`.fa-solid.fa-${icon}[aria-hidden="true"]`).count(), 1);
                    assert.equal(await button.textContent(), '');
                    assert.ok((await button.boundingBox()).height >= 24);
                }
                const trigger = entry.locator('[data-reply-action="react"]');
                assert.equal(await trigger.evaluate(button => button === button.closest('.message-body-actions')?.firstElementChild), true);
                const reacted = thread.locator('[data-thread-reply="34"]');
                const date = await reacted.locator('[data-timeline-time]').boundingBox();
                const badge = await reacted.locator('.message-thread-reactions button').boundingBox();
                assert.ok(badge.x >= date.x + date.width && badge.y < date.y + date.height && badge.y + badge.height > date.y);
                await trigger.press('Enter');
                const picker = entry.locator('.reaction-palette');
                await picker.waitFor();
                await page.keyboard.press('Escape');
                assert.equal(await picker.isVisible(), false);
                assert.equal(await trigger.evaluate(button => button === document.activeElement), true);
            });
            await check(language + ' submitted attachment card', async () => {
                const card = thread.locator('[data-thread-reply="33"] .message-thread-attachment').filter({ hasText: file.original_name });
                assert.equal(await card.count(), 1);
                assert.equal(await card.locator('img').getAttribute('alt'), file.original_name);
                assert.match(await card.locator('a[download]').getAttribute('href'), /download=1/);
                const expired = thread.locator('[data-thread-reply="33"] .message-thread-attachment').filter({ hasText: 'Expired notes.png' });
                assert.equal(await expired.locator('a, img, video').count(), 0);
                await card.locator('button').click();
                await thread.locator('dialog[open] img').waitFor();
                await page.keyboard.press('Escape');
                assert.equal(await thread.isVisible(), true);
                assert.equal(await thread.locator('dialog[open]').count(), 0);
            });
            await check(language + ' pending attachment drawer', async () => {
                const toggle = thread.locator('[data-thread-attachments-toggle]');
                const drawer = thread.locator('#thread-attachments-drawer');
                assert.equal(await toggle.count(), 1);
                assert.equal(await toggle.getAttribute('aria-expanded'), 'false');
                assert.equal(await drawer.isVisible(), false);
                await toggle.click();
                assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
                const select = drawer.locator('[data-thread-select-files]');
                await select.waitFor();
                const pending = drawer.locator('.message-thread-attachment').filter({ hasText: file.original_name });
                assert.equal(await pending.count(), 1);
                assert.equal(await pending.locator('img').getAttribute('alt'), file.original_name);
                await pending.locator('button:has(.fa-trash)').click();
                await pending.waitFor({ state: 'detached' });
                const [chooser] = await Promise.all([page.waitForEvent('filechooser'), select.click()]);
                await chooser.setFiles({ name: 'thread-notes.png', mimeType: 'image/png', buffer: pixel });
                await pending.waitFor();
                assert.equal(uploads.length, 1);
                assert.match(uploads[0], /name="thread_root_id"\r?\n\r?\n91/);
                await toggle.press('Escape');
                assert.equal(await drawer.isVisible(), false);
                assert.equal(await thread.isVisible(), true);
            });
            await check(language + ' reply quote, pin and bookmark', async () => {
                assert.equal(await entry.locator('button[data-thread-id]').count(), 0);
                await entry.locator('[data-reply-action="pin"]').click();
                await thread.locator('[data-thread-pinned]').getByText('Reply with media').waitFor();
                await entry.locator('[data-reply-action="pin"]').click();
                await thread.locator('[data-thread-pinned]').waitFor({ state: 'hidden' });
                const save = entry.locator('[data-reply-action="save"]');
                await save.click();
                await entry.locator('[data-reply-action="save"][aria-pressed="true"] .fa-solid.fa-bookmark').waitFor();
                await entry.locator('[data-reply-action="quote"]').click();
                await thread.locator('[data-thread-quote-preview]').getByText('Reply with media').waitFor();
                await assertInsetQuote(thread.locator('[data-thread-quote-preview]'));
                const composer = thread.locator('#message-thread-input');
                await composer.fill('A quoted reply');
                await composer.press('Enter');
                assert.equal(sent.at(-1)?.quoted_reply_id, '33');
                await thread.locator('[data-thread-reply="35"]').getByText('A quoted reply').waitFor();
                await thread.locator('[data-thread-quote-preview]').waitFor({ state: 'hidden' });
                await assertInsetQuote(thread.locator('[data-thread-reply="35"] .thread-message-quote'));
                await thread.locator('[data-thread-reply="35"] [data-thread-jump="33"]').press('Enter');
                assert.equal(await entry.getAttribute('aria-current'), 'true');
            });
            if (language === 'en') {
                await check('desktop backdrop closes the thread', async () => {
                    await page.mouse.click(100, 100);
                    await thread.waitFor({ state: 'hidden' });
                });
            }
            await page.close();
        }
        const preview = await browser.newPage({ timezoneId: 'UTC' });
        await open(preview, render('en', 'preview'));
        assert.equal(await preview.locator('#messages button[data-thread-id]').count(), 0, 'Public preview omits thread controls');
        const disabled = await browser.newPage({ timezoneId: 'UTC' });
        const errors = [];
        disabled.on('pageerror', error => errors.push(error.message));
        await open(disabled, render('en', 'attachments-disabled'));
        const badge = disabled.locator('.message-thread-badge[data-thread-id="91"]');
        const thread = disabled.locator('#message-thread');
        await badge.click();
        await thread.getByText('Reply with media').waitFor();
        await thread.locator('[data-thread-attachments-toggle]').click();
        assert.equal(await thread.locator('[data-thread-attachment-picker]').count(), 0);
        assert.equal(await thread.locator('[data-thread-pending-attachments]').isVisible(), true);
        await thread.locator('[data-thread-close]').click();
        await thread.waitFor({ state: 'hidden' });
        await badge.click();
        await thread.getByText('Reply with media').waitFor();
        assert.equal(await thread.locator('#thread-attachments-drawer').isVisible(), false);
        assert.deepEqual(errors, []);
        await checkChangingHistory(browser);
        await checkReadAfterSending(browser);
    } finally {
        await browser.close();
    }
    assert.deepEqual(checks, []);
    console.log('Thread presentation and read acknowledgements passed in the browser fixture.');
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
