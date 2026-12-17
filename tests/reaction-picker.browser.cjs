const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync } = require('node:fs');
const { resolve } = require('node:path');
const { after, before, test } = require('node:test');
const { chromium } = require('playwright');

const origin = 'https://causette-reactions.test';
const message = { id: 91, user_id: 3, username: 'Morgan', user_number: '1000000000000003',
    content: 'A message with a thread', created_at: '2026-12-01 09:00:00', thread_replies: 1 };
const reply = { id: 33, user_id: 4, author: 'Camille', content: 'A thread reply',
    created_at: '2026-12-01 09:01:00' };
const publicRoot = resolve(__dirname, '../public_html');
const start = new Date('2026-12-02T09:00:00Z');

let browser;
let html;
before(async () => {
    html = execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-timeline', 'en',
    ], { encoding: 'utf8', input: JSON.stringify({ messages: [message] }) });
    browser = await chromium.launch({ args: ['--disable-background-networking'] });
});
after(async () => { await browser?.close(); });

async function open(page) {
    let messageReaction = '';
    let replyReaction = '';
    const replyReactions = () => replyReaction
        ? [{ reaction_code: replyReaction, count: 1, reacted_by_current_user: true }] : [];
    await page.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin) return route.abort();
        if (url.pathname.includes('/c/')) {
            const mount = url.pathname.split('/c/')[0];
            const body = html.replaceAll('/mount', mount).replace(/(window\.CURRENT_USER_NUMBER = )"\d+"/,
                (_, prefix) => prefix + JSON.stringify(url.searchParams.get('account') ?? '1000000000000002'));
            const nonce = body.match(/nonce="([^"]+)"/)[1];
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body, headers: {
                'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; style-src 'self'`,
            } });
        }
        const assetPath = url.pathname.match(/\/(?:assets|fonts)\/.*/)?.[0];
        if (assetPath) {
            const asset = resolve(publicRoot, '.' + assetPath);
            if (existsSync(asset)) return route.fulfill({ path: asset });
        }
        if (url.pathname.endsWith('/api/threads/91')) {
            return route.fulfill({ json: { root: { ...message, author: message.username },
                replies: [{ ...reply, reactions: replyReactions() }], chat_id: 101, can_reply: true } });
        }
        if (url.pathname.endsWith('/api/threads/91/replies/33/reaction')) {
            const code = new URLSearchParams(request.postData()).get('reaction_code');
            if (code === '1F31F') return route.fulfill({ status: 400, json: { error: 'Rejected' } });
            replyReaction = code;
            return route.fulfill({ json: { reactions: replyReactions() } });
        }
        if (url.pathname.endsWith('/api/messages/react')) {
            const code = new URLSearchParams(request.postData()).get('reaction_code');
            if (code === '1F31F') return route.fulfill({ status: 400, json: { success: false } });
            messageReaction = messageReaction === code ? '' : code;
            return route.fulfill({ json: { success: true, action: messageReaction ? 'set' : 'removed' } });
        }
        if (url.pathname.endsWith('/api/messages/101')) return route.fulfill({ json: {} });
        if (url.pathname.endsWith('/draft')) return route.fulfill({ json: { text: '', revision: 0 } });
        return route.fulfill({ json: { success: true, chats: [], notifications: [], call: null } });
    });
    page.setDefaultTimeout(3000);
    await page.clock.setFixedTime(start);
    await navigate(page);
}

function navigate(page, mount = '/mount', account = '1000000000000002') {
    return page.goto(`${origin}${mount}/c/1000-0000-0000-0001?account=${account}`);
}

async function commonCodes(page) {
    const palette = page.locator('.reaction-palette:visible');
    assert.equal(await palette.getByRole('button', { name: 'Common', exact: true }).getAttribute('aria-pressed'), 'true');
    return palette.locator('.reaction-palette__option').evaluateAll(options => options.map(button => button.dataset.reactionCode));
}

function reactButton(page) {
    return page.locator('#messages [data-message-id="91"]').getByRole('button', { name: 'React', exact: true });
}

test('opening and reopening starts at Common, and search still spans categories', async () => {
    const page = await browser.newPage({ serviceWorkers: 'block', timezoneId: 'UTC' });
    try {
        await open(page);
        const trigger = reactButton(page);
        await trigger.press('Enter');
        const defaults = await page.evaluate(() => window.CAUSETTE_REACTION_GROUPS.common);
        assert.deepEqual(await commonCodes(page), defaults);
        const palette = page.locator('.reaction-palette:visible');
        const hands = palette.getByRole('button', { name: 'Hands', exact: true });
        await hands.click();
        assert.equal(await hands.getAttribute('aria-pressed'), 'true');
        assert.equal(await palette.locator('[data-reaction-code="1F44B"]').count(), 1);
        await palette.getByRole('searchbox').fill('2615');
        assert.equal(await palette.locator('[data-reaction-code="2615"]').count(), 1);
        await trigger.press('Enter');
        await trigger.press('Enter');
        assert.deepEqual(await commonCodes(page), defaults);
        assert.equal(await palette.getByRole('searchbox').inputValue(), '');
    } finally {
        await page.close();
    }
});

test('messages and thread replies learn from confirmed additions only', async () => {
    const page = await browser.newPage({ serviceWorkers: 'block', timezoneId: 'UTC' });
    try {
        await open(page);
        const trigger = reactButton(page);
        await trigger.press('Enter');
        const palette = page.locator('.reaction-palette:visible');
        await palette.getByRole('searchbox').fill('2615');
        await palette.locator('[data-reaction-code="2615"]').click();
        await palette.waitFor({ state: 'hidden' });
        await trigger.press('Enter');
        assert.equal((await commonCodes(page))[0], '2615');
        await trigger.press('Enter');

        await page.locator('[data-thread-id="91"]').press('Enter');
        const entry = page.locator('[data-thread-reply="33"]');
        const replyTrigger = entry.getByRole('button', { name: 'React', exact: true });
        await replyTrigger.press('Enter');
        assert.equal((await commonCodes(page))[0], '2615');
        await palette.getByRole('button', { name: 'Hands', exact: true }).click();
        await page.keyboard.press('Escape');
        await replyTrigger.press('Enter');
        assert.equal((await commonCodes(page))[0], '2615');
        await palette.getByRole('searchbox').fill('1F44B');
        await palette.locator('[data-reaction-code="1F44B"]').click();
        await entry.locator('.message-thread-reactions [aria-pressed="true"]').waitFor();
        await replyTrigger.press('Enter');
        const choices = await commonCodes(page);
        assert.deepEqual(choices.slice(0, 2), ['1F44B', '2615']);
        await palette.locator('[data-reaction-code="1F44B"]').click();
        await entry.locator('.message-thread-reactions [aria-pressed="true"]').waitFor({ state: 'detached' });
        await replyTrigger.press('Enter');
        await palette.getByRole('searchbox').fill('1F31F');
        await palette.locator('[data-reaction-code="1F31F"]').click();
        await page.locator('[data-thread-status]').getByText(/Unable to update/i).waitFor();
        await page.keyboard.press('Escape');

        await page.evaluate(async () => {
            await reactToMessage(91, '2615');
            await reactToMessage(91, '1F31F');
        });
        await trigger.press('Enter');
        assert.deepEqual(await commonCodes(page), choices);
    } finally {
        await page.close();
    }
});

test('the list favors recent repeats, expires, and is scoped to the browser account and mount', async () => {
    const page = await browser.newPage({ serviceWorkers: 'block', timezoneId: 'UTC' });
    try {
        await open(page);
        const defaults = await page.evaluate(() => window.CAUSETTE_REACTION_GROUPS.common);
        const codes = await page.evaluate(async () => {
            const recent = window.CAUSETTE_REACTION_GROUPS.faces.slice(0, 18);
            for (const code of recent) await reactToMessage(91, code);
            return recent;
        });
        const trigger = reactButton(page);
        await trigger.press('Enter');
        const first = await commonCodes(page);
        assert.equal(first.length, defaults.length);
        assert.equal(new Set(first).size, first.length);
        assert.equal(first[0], codes.at(-1));
        assert.equal(first.includes(codes[0]), false);
        assert.ok(first.some(code => defaults.includes(code)));
        const storedCount = await page.evaluate(() => {
            const key = Object.keys(localStorage).find(key => key.startsWith('causette.reaction-usage.'));
            return JSON.parse(localStorage.getItem(key)).length;
        });
        assert.equal(storedCount, 12);

        const favorite = codes.at(-2);
        await page.evaluate(async code => {
            await reactToMessage(91, code);
            await reactToMessage(91, code);
            await reactToMessage(91, code);
            await reactToMessage(91, '2615');
        }, favorite);
        await trigger.press('Enter');
        assert.equal((await commonCodes(page))[0], favorite);

        await navigate(page, '/mount', '1000000000000009');
        await trigger.press('Enter');
        assert.deepEqual(await commonCodes(page), defaults);
        await navigate(page, '/another');
        await trigger.press('Enter');
        assert.deepEqual(await commonCodes(page), defaults);
        await navigate(page);
        await trigger.press('Enter');
        assert.equal((await commonCodes(page))[0], favorite);

        await page.clock.setFixedTime(new Date('2026-12-07T09:00:00Z'));
        await page.evaluate(async code => {
            await reactToMessage(91, code);
            await reactToMessage(91, '1F44B');
        }, favorite);
        await trigger.press('Enter');
        assert.equal((await commonCodes(page))[0], '1F44B', 'A new use after several days should not earn a repeat bonus');
        await page.clock.setFixedTime(new Date('2027-01-15T09:00:00Z'));
        await navigate(page);
        await trigger.press('Enter');
        assert.deepEqual(await commonCodes(page), defaults);
    } finally {
        await page.close();
    }
});
