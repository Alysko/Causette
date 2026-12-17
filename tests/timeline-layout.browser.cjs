const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync } = require('node:fs');
const { resolve } = require('node:path');
const { after, before, test } = require('node:test');
const { chromium } = require('playwright');

const origin = 'https://causette-timeline.test';
const mount = '/mount';
const chatPath = `${mount}/c/1000-0000-0000-0001`;
const publicRoot = resolve(__dirname, '../public_html');
const author = { user_id: 2, user_number: '1000000000000002', username: 'Camille' };
const messages = [
    { ...author, id: 91, created_at: '2026-11-22 12:00:00', content: 'First message', thread_replies: 3, thread_unread: true,
        reactions: [{ reaction_code: '1F44D', count: 2, users: ['Camille', 'Morgan'] }] },
    { ...author, id: 92, created_at: '2026-11-22 12:00:30', content: 'Grouped message', thread_replies: 1 },
    { ...author, id: 93, created_at: '2026-11-22 12:00:40', content: 'Message without replies' },
];
const choices = ['Tea', 'Coffee with oat milk', 'W'.repeat(40)];
const poll = {
    id: 17, chat_id: 101, creator_user_id: 3, creator_username: 'Morgan', question: 'Choose a drink',
    status: 'active', expires_at: '2099-12-01 12:00:00', total_votes: 0,
    options: choices.map((option_text, index) => ({ id: index + 1, option_text, vote_count: 0 })),
};
const pollMessage = {
    id: 94, user_id: 3, user_number: '1000000000000003', username: 'Morgan',
    content: poll.question, created_at: '2026-11-22 12:01:00', poll,
};

let browser;
before(async () => { browser = await chromium.launch({ args: ['--disable-background-networking'] }); });
after(async () => { await browser.close(); });

async function open(page, language, { pinnedMessage = null, withPoll = true } = {}) {
    const html = execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-timeline', language,
    ], { encoding: 'utf8', input: JSON.stringify({
        messages: withPoll ? [...messages, pollMessage] : messages, active_poll: withPoll ? poll : null, pinned_message: pinnedMessage,
    }) });
    let timeline = null;
    const actions = [];
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || !url.pathname.startsWith(mount + '/')) return route.abort();
        if (url.pathname === chatPath) {
            const nonce = html.match(/nonce="([^"]+)"/)[1];
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html, headers: {
                'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; style-src 'self'`,
            } });
        }
        if (/^\/mount\/(assets|fonts)\//.test(url.pathname)) {
            const asset = resolve(publicRoot, '.' + url.pathname.slice(mount.length));
            if (existsSync(asset)) return route.fulfill({ path: asset });
        }
        if (url.pathname === `${mount}/api/messages/101`) return route.fulfill({ json: timeline ?? {} });
        if (url.pathname.endsWith('/poll/create')) {
            const payload = new URLSearchParams(route.request().postData());
            actions.push(`create:${payload.get('question')}`);
            timeline = { messages: [...messages, pollMessage], active_poll: poll };
            return route.fulfill({ json: { success: true, active_poll: poll } });
        }
        if (url.pathname === `${mount}/api/messages/pin`) {
            actions.push(new URLSearchParams(route.request().postData()).get('message_id'));
            return route.fulfill({ json: { success: true, pinned_message: pollMessage } });
        }
        if (url.pathname.endsWith('/poll/vote') || url.pathname.endsWith('/poll/expire')) {
            const action = url.pathname.endsWith('/vote') ? 'vote' : 'expire';
            const payload = new URLSearchParams(route.request().postData());
            actions.push(`${action}:${payload.get('poll_id')}`);
            const updated = action === 'vote' ? { ...poll, user_has_voted: true, user_voted_option_id: 1, total_votes: 1,
                options: [{ ...poll.options[0], vote_count: 1, voters: ['Camille'] }, ...poll.options.slice(1)] }
                : { ...timeline.pinned_message.poll, status: 'expired', expired_at: '2026-12-01 12:00:00' };
            const updatedMessage = { ...pollMessage, poll: updated };
            timeline = { messages: [...messages, updatedMessage], pinned_message: updatedMessage };
            return route.fulfill({ json: { success: true, active_poll: action === 'vote' ? updated : null } });
        }
        if (url.pathname.endsWith('/draft')) return route.fulfill({ json: { text: '', revision: 0 } });
        return route.fulfill({ json: { success: true, chats: [], notifications: [], call: null } });
    });
    page.setDefaultTimeout(3000);
    await page.goto(origin + chatPath);
    await timelineMessage(page, 91).waitFor();
    const refresh = async (nextMessages, activePoll, pin = null) => {
        timeline = { messages: nextMessages, active_poll: activePoll, pinned_message: pin };
        await page.evaluate(() => pollMessages());
    };
    return { refresh, actions };
}

function timelineMessage(page, id) {
    return page.locator(`#messages > [data-message-id="${id}"]`);
}

for (const language of ['en', 'fr']) {
    const dynamic = language === 'fr';
    test(`${dynamic ? 'refreshed' : 'PHP-rendered'} timeline shows reactions at the timestamp and React first in the actions`, async () => {
        const page = await browser.newPage({ viewport: { width: 1200, height: 800 }, timezoneId: 'UTC', serviceWorkers: 'block' });
        try {
            const { refresh } = await open(page, language, { withPoll: false });
            if (dynamic) await refresh(messages.map(message => ({ ...message, id: message.id + 100 })), poll);
            const id = dynamic ? 191 : 91;
            const first = timelineMessage(page, id);
            const grouped = timelineMessage(page, id + 1);
            const label = dynamic ? 'Réagir' : 'React';
            const trigger = first.getByRole('button', { name: label, exact: true });
            const badge = first.locator('.js-reaction-badge');
            const time = first.locator('[data-timeline-time]');
            const thread = first.getByRole('button', {
                name: dynamic ? 'Ouvrir le fil (3, réponses non lues)' : 'Open thread (3, unread replies)', exact: true,
            });
            const [reactionBox, timeBox, threadBox] = await Promise.all([
                badge.boundingBox(), time.boundingBox(), thread.boundingBox(),
            ]);
            assert.deepEqual({
                reactionBesideTimestamp: reactionBox.x >= timeBox.x + timeBox.width
                    && reactionBox.y < timeBox.y + timeBox.height && reactionBox.y + reactionBox.height > timeBox.y,
                threadBelowTimestamp: threadBox.y >= timeBox.y + timeBox.height && Math.abs(threadBox.x - timeBox.x) < 1,
            }, { reactionBesideTimestamp: true, threadBelowTimestamp: true });
            assert.equal(await thread.getAttribute('data-thread-unread'), 'true');
            assert.equal(await trigger.evaluate(button => button === button.closest('.message-body-actions')?.firstElementChild), true);

            assert.equal(await grouped.locator('[data-timeline-time]').isVisible(), false);
            const groupedReaction = grouped.getByRole('button', { name: label, exact: true });
            await groupedReaction.focus();
            await groupedReaction.press('Enter');
            await grouped.locator('.js-reaction-picker .reaction-palette').waitFor({ state: 'visible' });
            await groupedReaction.click();
            assert.equal(await grouped.locator('.js-reaction-picker').isVisible(), false);
            assert.equal(await timelineMessage(page, id + 2).locator('.message-thread-trigger').count(), 1);
        } finally {
            await page.close();
        }
    });
}

test('timeline updates preserve an open reaction picker and its keyboard focus', async () => {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 }, timezoneId: 'UTC', serviceWorkers: 'block' });
    try {
        const { refresh } = await open(page, 'en', { withPoll: false });
        const message = timelineMessage(page, 91);
        const trigger = message.getByRole('button', { name: 'React', exact: true });
        await trigger.press('Enter');
        const palette = message.locator('.reaction-palette');
        const hands = palette.getByRole('button', { name: 'Hands', exact: true });
        const search = palette.getByRole('searchbox');
        await hands.click();
        await search.fill('1F44B');
        await search.press('Shift+ArrowLeft');

        const newMessage = { ...messages[2], id: 95, content: 'Arrived while searching' };
        await refresh([...messages, newMessage]);
        await timelineMessage(page, 95).getByText(newMessage.content, { exact: true }).waitFor();
        assert.deepEqual(await search.evaluate(input => ({
            query: input.value,
            focused: document.activeElement === input,
            selection: [input.selectionStart, input.selectionEnd],
        })), { query: '1F44B', focused: true, selection: [4, 5] });
        assert.equal(await hands.getAttribute('aria-pressed'), 'true');
        const result = palette.locator('[data-reaction-code="1F44B"]');
        await result.focus();
        await refresh([...messages, { ...newMessage, content: 'Edited while choosing' }]);
        assert.equal(await result.evaluate(button => document.activeElement === button), true);

        await refresh(messages.slice(1));
        assert.equal(await page.locator('#messages .reaction-palette:visible').count(), 0);
        await refresh(messages);
        assert.equal(await page.locator('#messages .reaction-palette:visible').count(), 0);
        await trigger.press('Enter');
        assert.equal(await palette.getByRole('button', { name: 'Common', exact: true }).getAttribute('aria-pressed'), 'true');
        assert.equal(await search.inputValue(), '');
        await refresh([...messages, newMessage]);
        assert.equal(await trigger.evaluate(button => document.activeElement === button), true);
    } finally {
        await page.close();
    }
});

for (const width of [1200, 360, 240]) {
    test(`active poll fits its options at ${width}px`, async () => {
        const page = await browser.newPage({
            viewport: { width, height: 800 }, isMobile: width < 500, hasTouch: width < 500, serviceWorkers: 'block',
        });
        try {
            const { refresh } = await open(page, 'en');
            await page.evaluate(() => document.fonts.ready);
            const options = timelineMessage(page, 94).locator('[data-poll-vote-option-id]');
            const measure = () => options.evaluateAll((buttons, viewportWidth) => buttons.map(button => {
                const row = button.firstElementChild;
                const label = row.firstElementChild;
                const count = row.lastElementChild;
                return {
                    width: button.getBoundingClientRect().width,
                    available: button.closest(viewportWidth < 500 ? '.chat-poll-card' : '.message-body').clientWidth,
                    overflow: label.scrollWidth > label.clientWidth || button.scrollWidth > button.clientWidth,
                    labelHeight: label.getBoundingClientRect().height,
                    countInside: count.getBoundingClientRect().right <= button.getBoundingClientRect().right,
                };
            }), width);
            const sizes = await measure();
            assert.equal(sizes.length, choices.length, 'the poll is rendered inside its timeline message');
            assert.equal(new Set(sizes.map(option => option.width)).size, 1, 'all options have the same width');
            if (width >= 500) {
                assert.ok(sizes[0].width + 20 < sizes[0].available, 'desktop options fit their contents');
                const smallerPoll = { ...poll, options: poll.options.slice(0, 2) };
                await refresh([...messages, { ...pollMessage, poll: smallerPoll }], smallerPoll);
                const smaller = await measure();
                assert.ok(smaller[0].width < sizes[0].width, 'the longest option determines the width after a refresh');
                assert.equal(smaller[0].width, smaller[1].width);
            } else {
                assert.ok(sizes.every(option => Math.abs(option.width - option.available) <= 1), 'phone options fill the available width');
                assert.ok(sizes.every(option => !option.overflow && option.countInside), 'labels and vote counts stay inside their options');
                assert.ok(sizes[2].labelHeight > sizes[0].labelHeight, 'an unbroken label wraps');
            }
            assert.equal(await options.first().isEnabled(), true);
            assert.match(await options.first().getAttribute('aria-label'), /Tea.*0/);
        } finally {
            await page.close();
        }
    });
}

test('creating a poll adds it to the timeline and pin, vote and expiry update both copies', async () => {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 }, timezoneId: 'UTC', serviceWorkers: 'block' });
    try {
        const { actions } = await open(page, 'en', { withPoll: false });
        const message = timelineMessage(page, 94);
        const inline = message.locator('[data-chat-poll]');
        const pinned = page.locator('#pinned-message-banner [data-chat-poll]');
        const votes = '[data-poll-vote-option-id]';
        await page.locator('#chat-header-menu-toggle').click();
        await page.locator('[data-chat-action="create-poll"]').click();
        await page.locator('#create-poll-question').fill(poll.question);
        await page.locator('#create-poll-option-1').fill(choices[0]);
        await page.locator('#create-poll-option-2').fill(choices[1]);
        await page.locator('#create-poll-add-option').click();
        await page.locator('#create-poll-option-3').fill(choices[2]);
        await page.locator('#create-poll-submit').click();
        await inline.locator(votes).first().waitFor();
        assert.deepEqual({ inline: await inline.count(), top: await page.locator('#active-poll-banner:visible').count(),
            pinned: await pinned.count() }, { inline: 1, top: 0, pinned: 0 });

        await message.hover();
        await message.getByRole('button', { name: 'Pin', exact: true }).click();
        await pinned.locator(votes).first().waitFor();
        assert.equal(await pinned.locator(votes).count(), choices.length);
        await pinned.locator(votes).first().click();
        await inline.getByRole('button', { name: 'Tea (1 vote)', exact: true }).waitFor();
        assert.equal(await pinned.getByRole('button', { name: 'Tea (1 vote)', exact: true }).isEnabled(), false);

        await inline.getByRole('button', { name: 'Expire poll', exact: true }).click();
        await pinned.getByText('Poll expired', { exact: true }).waitFor();
        assert.equal(await inline.locator(votes).first().isEnabled(), false);
        assert.deepEqual(actions, [`create:${poll.question}`, '94', 'vote:17', 'expire:17']);
    } finally {
        await page.close();
    }
});

for (const width of [1200, 360]) {
    test(`poll results show readable counts and shares at ${width}px`, async () => {
        const page = await browser.newPage({
            viewport: { width, height: 800 }, timezoneId: 'UTC',
            isMobile: width < 500, hasTouch: width < 500, serviceWorkers: 'block',
        });
        try {
            const result = {
                ...poll, user_has_voted: true, user_voted_option_id: 2, total_votes: 4,
                options: poll.options.map((option, index) => ({ ...option, vote_count: [3, 1, 0][index] })),
            };
            const { refresh } = await open(page, 'en');
            const resultMessage = { ...pollMessage, id: 95, poll: result };
            await refresh([...messages, resultMessage], result);
            const options = timelineMessage(page, 95).locator('[data-poll-vote-option-id]');
            const counts = await options.evaluateAll(rows => rows.map(row => ({
                count: row.querySelector('.chat-poll-option-count')?.textContent,
                share: row.querySelector('.chat-poll-option-share')?.textContent ?? null,
                meter: row.querySelector('progress')?.position ?? null,
                overflows: row.scrollWidth > row.clientWidth,
                disabled: row.disabled,
            })));
            assert.deepEqual(counts, [
                { count: '3', share: '75%', meter: .75, overflows: false, disabled: true },
                { count: '1', share: '25%', meter: .25, overflows: false, disabled: true },
                { count: '0', share: '0%', meter: 0, overflows: false, disabled: true },
            ]);
        } finally {
            await page.close();
        }
    });
}

test('poll hover actions follow the content with the ordinary message gap', async () => {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 }, timezoneId: 'UTC', serviceWorkers: 'block' });
    try {
        const { refresh } = await open(page, 'en');
        const shortPoll = { ...poll, options: poll.options.slice(0, 2) };
        const ordinary = timelineMessage(page, 93);
        const measure = async (message, contentSelector, visibleSelector = contentSelector) => {
            await message.locator(visibleSelector).hover();
            const actions = message.locator('.message-body-actions');
            await page.waitForFunction(element => getComputedStyle(element).opacity === '1', await actions.elementHandle());
            const [bodyBox, contentBox, actionBox] = await Promise.all([
                message.locator('.message-body').boundingBox(), message.locator(contentSelector).boundingBox(), actions.boundingBox(),
            ]);
            return {
                gap: Math.round(actionBox.x - contentBox.x - contentBox.width),
                top: actionBox.y - contentBox.y,
                followsContent: bodyBox.x + bodyBox.width - actionBox.x - actionBox.width > 20,
            };
        };
        const expected = await measure(ordinary, '.message-text');
        assert.deepEqual(await measure(timelineMessage(page, 94), '.chat-poll-card', '.chat-poll-options'), expected);

        await refresh([...messages, { ...pollMessage, id: 95, poll: shortPoll }], shortPoll);
        assert.deepEqual(await measure(timelineMessage(page, 95), '.chat-poll-card', '.chat-poll-options'), expected);
    } finally {
        await page.close();
    }
});
