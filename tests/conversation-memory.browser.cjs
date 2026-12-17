const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync } = require('node:fs');
const { resolve } = require('node:path');
const { after, before, test } = require('node:test');
const { chromium } = require('playwright');

const origin = 'https://causette-memory.test';
const mount = '/mount';
const chat = `${mount}/c/1000-0000-0000-0001`;
const nextChat = `${mount}/c/1000-0000-0000-0002`;
const dashboard = `${mount}/`;
const publicRoot = resolve(__dirname, '../public_html');
const fixtures = new Map();
let browser;

before(async () => {
    for (const [view, route] of [['chat', chat], ['fragment', nextChat], ['dashboard', dashboard]]) {
        fixtures.set(route, execFileSync(process.env.PHP_BINARY || 'php', [
            resolve(__dirname, 'chat-bootstrap.test.php'), '--render-interface', 'modern', view, 'en',
        ], { encoding: 'utf8' }));
    }
    browser = await chromium.launch({ args: ['--disable-background-networking'] });
});

after(async () => { await browser?.close(); });

async function open(page) {
    page.setDefaultTimeout(5000);
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || !url.pathname.startsWith(`${mount}/`)) return route.abort();
        const body = fixtures.get(url.pathname);
        if (body) {
            const nonce = body.match(/nonce="([^"]+)"/)[1];
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body, headers: {
                'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; style-src 'self'`,
            } });
        }
        if (/^\/mount\/(assets|fonts)\//.test(url.pathname)) {
            const file = resolve(publicRoot, `.${url.pathname.slice(mount.length)}`);
            if (existsSync(file)) return route.fulfill({ path: file });
        }
        if (url.pathname.endsWith('/draft')) return route.fulfill({ json: { text: '', revision: 0 } });
        return route.fulfill({ json: { success: true, chats: [], notifications: [], call: null } });
    });
    await page.goto(origin + chat);
    await page.locator('#emoji-toggle').waitFor();
}

async function memory(session) {
    await session.send('HeapProfiler.collectGarbage');
    const { documents, nodes, jsEventListeners: listeners } = await session.send('Memory.getDOMCounters');
    const { usedSize } = await session.send('Runtime.getHeapUsage');
    return { documents, nodes, listeners, heapBytes: Math.round(usedSize) };
}

test('closing the emoji drawer releases its nodes and preserves the catalog on reopen', async () => {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 }, timezoneId: 'UTC', serviceWorkers: 'block' });
    try {
        await open(page);
        const session = await page.context().newCDPSession(page);
        const buttons = page.locator('#emoji-grid [data-emoji]');
        await page.locator('#emoji-toggle').click();
        const optionCount = await buttons.count();
        const opened = await memory(session);
        await page.keyboard.press('Escape');
        const closed = await memory(session);
        console.log('Emoji drawer memory', { optionCount, opened, closed });
        assert.ok(optionCount > 50);
        assert.equal(await buttons.count(), 0);

        await page.locator('#emoji-toggle').click();
        assert.equal(await buttons.count(), optionCount);
        await page.locator('#emoji-search').fill('1F44B');
        assert.equal(await buttons.count(), 1);
        await page.locator('#attachments-toggle').click();
        assert.equal(await buttons.count(), 0);
    } finally {
        await page.close();
    }
});

test('repeated navigation releases detached conversation views', async () => {
    const page = await browser.newPage({ viewport: { width: 1200, height: 800 }, timezoneId: 'UTC', serviceWorkers: 'block' });
    try {
        await open(page);
        const session = await page.context().newCDPSession(page);
        const beforeSwaps = await memory(session);
        const swaps = 12;
        await page.evaluate(() => { window.fixtureChatReferences = []; });
        for (let index = 0; index < swaps; index++) {
            const target = index % 2 === 0 ? nextChat : chat;
            assert.equal(await page.evaluate(async path => {
                window.fixtureChatReferences.push(new WeakRef(document.getElementById('chat-view')));
                return await navigateApp(path);
            }, target), true);
            await page.locator('#chat-view').waitFor();
            await page.waitForURL(origin + target);
        }
        const afterSwaps = await memory(session);
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        const settled = await memory(session);
        const retained = await page.evaluate(() => window.fixtureChatReferences.map((reference, index) => reference.deref() ? index : null).filter(index => index !== null));
        console.log('Conversation navigation memory', { swaps, beforeSwaps, afterSwaps, settled, retained });
        assert.deepEqual(retained, []);
        assert.equal(settled.listeners, beforeSwaps.listeners);

        await page.locator('#emoji-toggle').click();
        await page.locator('#emoji-search').waitFor();
        await page.keyboard.press('Escape');
        await page.locator('#emoji-search').waitFor({ state: 'hidden' });
        assert.equal(await page.evaluate(async path => {
            window.fixtureChatReferences.push(new WeakRef(document.getElementById('chat-view')));
            return await navigateApp(path);
        }, dashboard), true);
        await page.locator('#chat-view').waitFor({ state: 'detached' });
        await memory(session);
        assert.equal(await page.evaluate(() => window.fixtureChatReferences.some(reference => reference.deref())), false);
    } finally {
        await page.close();
    }
});
