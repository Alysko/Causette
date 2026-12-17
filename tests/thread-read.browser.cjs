const assert = require('node:assert/strict');
const { chromium } = require('playwright');

// The disposable fixture starts with three members of chat 101 and no replies to message 13.
const origin = 'https://localhost:49357';
const conversation = `${origin}/c/1000-0000-0000-0101`;
const messageId = 13;
const password = 'Fixture-only-Walkthrough-2026!';
const firstReply = 'The first reply\nfrom Morgan';
const attachmentName = 'thread-fixture.png';
const attachment = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAAFklEQVQImWNUaS1mYGBgYmBgYGBgAAANKwEgWEq+JwAAAABJRU5ErkJggg==', 'base64');

async function login(browser, username, errors, locale = 'en-US') {
    const context = await browser.newContext({
        ignoreHTTPSErrors: true,
        locale,
        timezoneId: 'UTC',
        serviceWorkers: 'block',
        viewport: { width: 1140, height: 760 },
    });
    await context.route('**/*', route =>
        new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    page.on('pageerror', error => errors.push(`${username}: ${error.message}`));
    assert.equal((await page.goto(`${origin}/login`)).status(), 200);
    const form = page.locator('form:has(#login-identifier)');
    await form.locator('#login-identifier').fill(username);
    await form.locator('#login-password').fill(password);
    await form.locator('#remember_me').setChecked(false);
    await Promise.all([page.waitForURL(`${origin}/`), form.locator('button[type=submit]').click()]);
    assert.equal((await page.goto(conversation)).status(), 200);
    assert.equal(await page.locator('html').getAttribute('lang'), locale.slice(0, 2));
    await page.locator(`#messages [data-message-id="${messageId}"]`).waitFor();
    return page;
}

function dialog(page) {
    return page.locator('#message-thread');
}

async function openThread(page) {
    const trigger = page.locator(`button[data-thread-id="${messageId}"]`);
    await page.locator(`#messages [data-message-id="${messageId}"]`).hover();
    await trigger.click();
    await dialog(page).locator('[data-thread-form]').waitFor();
}

async function closeThread(page) {
    await dialog(page).locator('[data-thread-close]').click();
    await dialog(page).waitFor({ state: 'hidden' });
}

async function sendReply(page, text, byEnter = false) {
    const form = dialog(page).locator('[data-thread-form]');
    const input = form.locator('textarea');
    if (byEnter) {
        const [first, second] = text.split('\n');
        await input.fill(first);
        await input.press('Shift+Enter');
        assert.equal(await input.inputValue(), `${first}\n`, 'Shift+Enter inserts a newline without submitting');
        await input.pressSequentially(second);
        assert.equal(await input.inputValue(), text);
    } else if (text) {
        await input.fill(text);
    }
    const [response] = await Promise.all([
        page.waitForResponse(result => new URL(result.url()).pathname === `/api/threads/${messageId}`
            && result.request().method() === 'POST'),
        byEnter ? input.press('Enter') : form.getByRole('button', { name: /^(Send|Envoyer)$/ }).click(),
    ]);
    assert.equal(response.status(), 200, 'The fixture submitted a real thread reply');
    const { reply } = await response.json();
    if (text) assert.equal(reply.content, text);
    await dialog(page).locator(`[data-thread-reply="${reply.id}"]`).waitFor();
    return reply.id;
}

async function badge(page, count, unread, audience) {
    await page.mouse.move(8, 8);
    const status = page.locator(`.message-thread-badge[data-thread-id="${messageId}"][data-thread-unread="${unread}"]`);
    const number = status.getByText(String(count), { exact: true });
    await number.waitFor().catch(() => {
        throw new Error(`${audience} must see a badge of ${count} repl${count === 1 ? 'y' : 'ies'} with unread=${unread}`);
    });
    const french = (await page.locator('html').getAttribute('lang')) === 'fr';
    const label = french
        ? `Ouvrir le fil (${count}${unread ? ', réponses non lues' : ''})`
        : `Open thread (${count}${unread ? ', unread replies' : ''})`;
    assert.equal(await status.getAttribute('aria-label'), label);
    assert.equal(await status.evaluate(button => {
        for (let element = button; element; element = element.parentElement) {
            if (getComputedStyle(element).opacity === '0') return false;
        }
        return true;
    }), true, 'The badge is visible without hovering over the message');
}

async function read(page, count, audience) {
    const reading = page.waitForResponse(result => new URL(result.url()).pathname === `/api/threads/${messageId}/read`
        && result.request().method() === 'POST');
    await openThread(page);
    assert.equal((await reading).status(), 200, `${audience} recorded the visible replies as read`);
    await closeThread(page);
    await badge(page, count, false, audience);
}

async function checkReplyIcons(page, replyId) {
    const reply = dialog(page).locator(`[data-thread-reply="${replyId}"]`);
    await reply.hover();
    for (const [action, label] of [['react', 'React'], ['edit', 'Edit'], ['delete', 'Delete']]) {
        const button = reply.getByRole('button', { name: label, exact: true });
        assert.equal(await button.getAttribute('data-reply-action'), action);
        await button.locator('i').waitFor();
    }
}

async function checkBackdrop(page) {
    const thread = dialog(page);
    await thread.locator('h2').click();
    assert.equal(await thread.isVisible(), true, 'Clicking inside the thread keeps it open');
    const panel = await thread.boundingBox();
    const outsideX = panel.x > 20 ? panel.x - 12 : panel.x + panel.width + 12;
    assert.ok(outsideX >= 0 && outsideX < page.viewportSize().width, 'The click is on the desktop backdrop');
    await page.mouse.click(outsideX, panel.y + panel.height / 2);
    await thread.waitFor({ state: 'hidden' });
}

async function sendAttachment(page) {
    const thread = dialog(page);
    const toggle = thread.locator('[data-thread-attachments-toggle]');
    const picker = thread.locator('[data-thread-attachment-picker]');
    assert.equal(await picker.isVisible(), false, 'The browser-native file picker is visually hidden');
    const drawer = thread.locator('#thread-attachments-drawer');
    assert.equal(await drawer.isVisible(), false, 'The attachment drawer starts closed');
    await toggle.locator('.fa-paperclip').waitFor();
    await toggle.click();
    await drawer.waitFor();
    assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
    const [chooser] = await Promise.all([
        page.waitForEvent('filechooser'),
        drawer.locator('[data-thread-select-files]').click(),
    ]);
    await chooser.setFiles({ name: attachmentName, mimeType: 'image/png', buffer: attachment });
    const pending = thread.locator('[data-thread-pending-attachments] .message-thread-attachment').filter({ hasText: attachmentName });
    await pending.waitFor();
    await pending.locator('img').evaluate(element => element.decode());
    return sendReply(page);
}

async function run() {
    const browser = await chromium.launch({ args: ['--disable-background-networking'] });
    try {
        const errors = [];
        const author = await login(browser, 'jamie', errors, 'fr-FR');
        const participant = await login(browser, 'morgan', errors);
        const unrelated = await login(browser, 'alex', errors);
        for (const page of [author, participant, unrelated]) {
            await page.locator(`.message-thread-trigger[data-thread-id="${messageId}"]`).waitFor();
            assert.equal(await page.locator(`.message-thread-badge[data-thread-id="${messageId}"]`).count(), 0);
        }

        await openThread(participant);
        const ownReply = await sendReply(participant, firstReply, true);
        await closeThread(participant);
        await Promise.all([
            badge(author, 1, true, 'The root author'),
            badge(participant, 1, false, 'The sender'),
            badge(unrelated, 1, false, 'The unrelated group member'),
        ]);
        await read(author, 1, 'The root author');
        await author.reload();
        await badge(author, 1, false, 'The root author after a reload');

        await openThread(unrelated);
        const follow = dialog(unrelated).locator('[data-thread-follow]');
        await follow.click();
        await dialog(unrelated).locator('[data-thread-follow][aria-pressed=true]').waitFor();
        await closeThread(unrelated);

        for (const [count, replyText] of [[2, 'The first reply from the root author'], [3, 'A later reply after Morgan read the thread']]) {
            await openThread(author);
            await sendReply(author, replyText);
            await closeThread(author);
            await Promise.all([
                badge(participant, count, true, 'The earlier replier'),
                badge(author, count, false, 'The sender'),
                badge(unrelated, count, false, 'The group member who only followed the thread'),
            ]);
            await read(participant, count, 'The earlier replier');
        }

        await openThread(participant);
        await checkReplyIcons(participant, ownReply);
        const fileReply = await sendAttachment(participant);
        await closeThread(participant);
        await badge(author, 4, true, 'The root author after an attachment reply');
        await openThread(author);
        const image = dialog(author).locator(`[data-thread-reply="${fileReply}"] .message-thread-attachment img`);
        await image.waitFor();
        assert.equal(await image.getAttribute('alt'), attachmentName);
        await image.evaluate(element => element.decode());
        assert.ok(await image.evaluate(element => element.naturalWidth > 0), 'The recipient can see the attachment preview');
        await checkBackdrop(author);
        assert.deepEqual(errors, [], 'Thread screens did not report uncaught browser errors');
    } finally {
        await browser.close();
    }
    console.log('Thread badges, repeat unread delivery, reply icons, and attachment submission verified in the disposable browser fixture.');
}

if (process.env.CAUSETTE_THREAD_READ_BROWSER_FIXTURE !== '1') {
    throw new Error('Run only against the disposable thread read browser fixture.');
}
run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
