const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync } = require('node:fs');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

const origin = 'https://causette-design.test';
const mount = '/mount';
const chatPath = `${mount}/c/1000-0000-0000-0001`;
const secondChatPath = `${mount}/c/1000-0000-0000-0002`;
const publicRoot = resolve(__dirname, '../public_html');

function render(style, view, language, documents = false) {
    return execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-interface', ...(style ? [style] : []),
        ...(view ? [view] : []), ...(language ? [language] : []), ...(documents ? ['documents-enabled'] : []),
    ], { encoding: 'utf8' });
}

function serveHtml(route, body) {
    const nonce = body.match(/nonce="([^"]+)"/)[1];
    return route.fulfill({ contentType: 'text/html; charset=utf-8', body, headers: {
        'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; style-src 'self'`,
    } });
}

async function open(page, html, fragment, extraChats = []) {
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || !url.pathname.startsWith(`${mount}/`)) return route.abort();
        if (url.pathname === chatPath || url.pathname === secondChatPath) return serveHtml(route, url.pathname === chatPath ? html : fragment);
        if (/^\/mount\/(assets|fonts)\//.test(url.pathname)) {
            const file = resolve(publicRoot, `.${url.pathname.slice(mount.length)}`);
            if (existsSync(file)) return route.fulfill({ path: file });
        }
        if (url.pathname.endsWith('/draft')) return route.fulfill({ json: { text: '', revision: 0 } });
        if (url.pathname === `${mount}/api/chats/sidebar-custom`) {
            return route.fulfill({ json: { chat_numbers: [
                '1000000000000004', '1000000000000002', '1000000000000005', '1000000000000001',
            ] } });
        }
        if (url.pathname === `${mount}/api/chats`) return route.fulfill({ json: { chats: [
            { id: 104, chat_number: '1000000000000004', chat_title: 'Camille', type: 'personal', last_message_at: '2026-11-25 16:00:00' },
            { id: 105, chat_number: '1000000000000005', chat_title: 'Morgan', type: 'personal', created_at: '2026-12-01 11:00:00', manually_unread: true },
            { id: 101, chat_number: '1000000000000001', chat_title: 'Weekend at the coast', type: 'group', unread_count: 0, last_message: 'I’ll bring the prints when we meet next week.' },
            { id: 102, chat_number: '1000000000000002', chat_title: 'Reading group', type: 'group', unread_count: 2, last_message: 'Next meeting on Thursday.', last_message_at: '2026-11-18 17:00:00' },
            { id: 103, chat_number: '1000000000000003', chat_title: 'Family recipes', type: 'group', unread_count: 0, last_message: 'Let’s try it with pears.', last_message_at: '2026-11-15 17:00:00', last_activity_at: '2026-12-02 07:00:00' },
            ...extraChats,
        ] } });
        return route.fulfill({ json: { success: true, chats: [], notifications: [], call: null } });
    });
    await page.goto(origin + chatPath);
    await page.locator('#chat-sidebar-list [data-sidebar-chat-number]').first().waitFor({ state: 'attached' });
}

async function checkSidebarSections(page) {
    const sidebar = page.locator('#chat-sidebar-list');
    const sections = sidebar.locator('[data-sidebar-chat-section]');
    const group = sections.filter({ has: page.locator('[data-tour-stop="group-chats"]') });
    const privateChats = sections.filter({ has: page.locator('[data-tour-stop="private-chats"]') });
    const visibleModes = () => sidebar.locator('[data-sidebar-chat-section]:visible')
        .evaluateAll(rows => rows.map(row => row.dataset.sidebarChatSection));
    const rowIds = section => section.locator('[data-sidebar-chat-number]')
        .evaluateAll(rows => rows.map(row => Number(row.dataset.sidebarChatNumber.slice(-2))));
    const select = mode => page.locator(`[data-chat-sidebar-mode="${mode}"]`).click();

    assert.deepEqual(await visibleModes(), ['group', 'personal']);
    assert.deepEqual(await rowIds(group), [3, 2, 1]);
    assert.deepEqual(await rowIds(privateChats), [5, 4]);
    assert.equal(await group.locator('[data-app-action="create-group-chat"]').count(), 1);
    await select('unread');
    assert.deepEqual(await visibleModes(), ['group', 'personal']);
    assert.deepEqual(await rowIds(group), [2]);
    assert.deepEqual(await rowIds(privateChats), [5]);
    await select('group');
    assert.deepEqual(await visibleModes(), ['group']);
    await select('pm');
    assert.deepEqual(await visibleModes(), ['personal']);
    await select('custom');
    assert.deepEqual(await visibleModes(), ['group', 'personal']);
    assert.deepEqual(await rowIds(group), [2, 1]);
    assert.deepEqual(await rowIds(privateChats), [4, 5]);
    await page.locator('html').evaluate(node => { node.dataset.unreadGrouping = 'separate'; });
    await select('all');
    assert.deepEqual(await rowIds(group), [2, 3, 1]);
    assert.deepEqual(await rowIds(privateChats), [5, 4]);
    assert.equal(await group.locator('.sidebar-unread-heading').count(), 2);
    assert.equal(await privateChats.locator('.sidebar-unread-heading').count(), 2);
}

async function checkCompactSidebar(browser, style, screenshots) {
    const html = render(style, 'chat', 'fr');
    const extraChats = ['group', 'personal'].flatMap((type, section) => Array.from({ length: 60 }, (_, index) => {
        const id = 200 + section * 60 + index;
        return { id, chat_number: `1000000000000${id}`, chat_title: `Fixture ${id}`, type };
    }));
    const viewports = [
        { width: 3840, height: 2160 }, { width: 2560, height: 1440 },
        { width: 2048, height: 1080 }, { width: 1300, height: 1200 }, { width: 1280, height: 1024 },
        { width: 430, height: 932 }, { width: 320, height: 568, minListHeight: 264 },
        { width: 667, height: 375, minListHeight: 110 },
    ];
    for (const { width, height, minListHeight = height / 2 } of viewports) {
        const viewport = { width, height };
        const mobile = viewport.width < 1024;
        const screen = `${style} ${viewport.width}x${viewport.height}`;
        const page = await browser.newPage({ viewport, timezoneId: 'UTC', isMobile: mobile, hasTouch: mobile, serviceWorkers: 'block' });
        page.setDefaultTimeout(5000);
        try {
            await open(page, html, html, extraChats);
            if (mobile) await page.locator('#sidebar-toggle-mobile').click();
            const sidebar = page.locator('#app-sidebar');
            const brand = await sidebar.locator('#app-brand').boundingBox();
            const actions = [
                [sidebar.getByRole('button', { name: 'Rechercher', exact: true }), 'Rechercher'],
                [sidebar.getByRole('button', { name: 'Messages enregistrés', exact: true }), 'Messages enregistrés'],
                [sidebar.getByRole('link', { name: 'Fils suivis', exact: true }), 'Fils suivis', '/followed-threads'],
            ];
            const positions = [];
            for (const [action, label, href] of actions) {
                assert.equal(await action.getAttribute('title'), label, `${screen}: each shortcut needs a hover label`);
                assert.equal((await action.innerText()).trim(), '', `${screen}: shortcuts show only icons`);
                assert.equal(await action.locator('i[aria-hidden="true"]').isVisible(), true);
                if (href) assert.equal(await action.getAttribute('href'), mount + href);
                positions.push(await action.boundingBox());
            }
            assert.ok(positions[0].y >= brand.y + brand.height, `${screen}: shortcuts are below Causette`);
            assert.ok(positions.every((box, index) => box.y === positions[0].y
                && (index === 0 || box.x >= positions[index - 1].x + positions[index - 1].width)
                && (mobile ? box.width >= 44 && box.height >= 44 : box.height <= 36)), `${screen}: shortcuts fit one row`);
            const filterRows = await sidebar.locator('[data-chat-sidebar-mode]').evaluateAll(buttons =>
                new Set(buttons.map(button => button.getBoundingClientRect().top)).size);
            assert.equal(filterRows, 1, `${screen}: filters leave the rest of the sidebar to the lists`);

            const list = sidebar.locator('#chat-sidebar-list');
            const group = list.locator('#sidebar-group-chats [data-sidebar-chat-number]');
            const privateChats = list.locator('#sidebar-private-chats [data-sidebar-chat-number]');
            assert.doesNotMatch(await list.textContent(), /Next meeting on Thursday|aucun message pour le moment/i);
            const footer = sidebar.locator('.sidebar-account');
            const account = footer.locator('#account-menu > summary');
            assert.equal(await account.getByText('fixture', { exact: true }).isVisible(), true);
            assert.doesNotMatch(await account.innerText(), /1000-?0000-?0000-?0002/,
                `${screen}: the account summary omits the user number`);
            const footerBox = await footer.boundingBox();
            const listBox = await list.boundingBox();
            assert.ok(footerBox.height <= (mobile ? 100 : 82), `${screen}: the account footer is compact (${footerBox.height}px)`);
            assert.ok(listBox.height >= minListHeight && listBox.y + listBox.height <= footerBox.y,
                `${screen}: the list has room to scroll (${listBox.height}px) and does not overlap the footer`);
            assert.ok(footerBox.y + footerBox.height <= viewport.height + 1, `${screen}: footer stays on-screen`);
            assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), viewport.width);
            assert.ok(await list.evaluate(node => node.scrollHeight > node.clientHeight), `${screen}: long lists scroll independently`);

            for (const rows of [group, privateChats]) {
                const first = await rows.nth(0).boundingBox();
                const second = await rows.nth(1).boundingBox();
                assert.ok(first.height <= (mobile ? 44 : 34), `${screen}: one line per conversation`);
                assert.ok(second.y - (first.y + first.height) <= 2, `${screen}: rows have minimal spacing`);
            }
            assert.equal(await group.nth(1).getByText('2', { exact: true }).count(), 1);
            assert.equal(await privateChats.first().getByRole('img', { name: 'Conversation marquée comme non lue' }).count(), 1);
            if (screenshots) await sidebar.screenshot({ path: resolve(screenshots, `compact-${style}-${viewport.width}x${viewport.height}.png`) });

            const [switcher] = actions[0];
            if (mobile) await switcher.tap();
            else await switcher.press('Enter');
            await page.getByRole('dialog', { name: 'Rechercher' }).waitFor();
            await page.keyboard.press('Escape');
            await sidebar.locator('[data-chat-sidebar-mode="pm"]').click();
            await privateChats.last().scrollIntoViewIfNeeded();
            const last = await privateChats.last().boundingBox();
            assert.ok(last.y >= listBox.y && last.y + last.height <= listBox.y + listBox.height + 1,
                `${screen}: the last private conversation remains reachable`);
            await account.click();
            const menu = footer.locator('#account-menu[open]');
            const profile = menu.getByRole('link', { name: 'Voir le profil', exact: true });
            const signOut = menu.locator('form[method="post"]').getByRole('button', { name: 'Se déconnecter', exact: true });
            assert.equal(await profile.getAttribute('href'), mount + '/u/1000-0000-0000-0002');
            for (const action of [profile, signOut]) {
                const box = await action.boundingBox();
                assert.ok(box && box.y >= 0 && box.y + box.height <= viewport.height);
                const padding = await action.evaluate(element => {
                    const { paddingTop, paddingBottom } = getComputedStyle(element);
                    return [parseFloat(paddingTop), parseFloat(paddingBottom)];
                });
                assert.ok(padding.every(value => value <= 8),
                    `${screen}: each account action has compact vertical padding (${padding.join(', ')}px)`);
            }
            await page.keyboard.press('Escape');
            await footer.locator('#status-menu-toggle').click();
            const online = await footer.locator('#status-menu [data-status-choice="online"]').boundingBox();
            assert.ok(online && online.y >= 0 && online.y + online.height <= viewport.height);
            console.log(`Compact sidebar passed at ${screen}.`);
        } finally {
            await page.close();
        }
    }
}

async function checkShortSidebar(browser, style) {
    const html = render(style, 'chat', 'fr', true);
    const page = await browser.newPage({ viewport: { width: 667, height: 375 }, timezoneId: 'UTC', isMobile: true, hasTouch: true, serviceWorkers: 'block' });
    page.setDefaultTimeout(5000);
    try {
        await open(page, html, html);
        await page.locator('#sidebar-toggle-mobile').click();
        await page.locator('[data-chat-sidebar-mode="custom"]').click();
        const list = page.locator('#chat-sidebar-list');
        const chat = list.getByRole('link', { name: /Camille/ });
        for (const availableHeight of [375, 300]) {
            await page.evaluate(height => document.documentElement.style.setProperty('--app-vh', `${height}px`), availableHeight);
            assert.ok((await list.boundingBox()).height >= 110, `${style}: Favorites remain usable at ${availableHeight}px with Documents enabled`);
            await chat.scrollIntoViewIfNeeded();
            const box = await chat.boundingBox();
            assert.ok(box.y >= 0 && box.y + box.height <= availableHeight, `${style}: a favorite private conversation can be reached`);
        }
        await page.locator('#documents-sidebar-link').scrollIntoViewIfNeeded();
        const account = page.locator('#account-menu > summary');
        await account.click();
        await page.locator('#account-menu form button').focus();
        assert.equal(await page.locator('#account-menu form button').evaluate(button => button === document.activeElement), true);
    } finally {
        await page.close();
    }
}

async function checkSettings(page) {
    const settingsPath = `${mount}/settings`;
    const savedStyles = [];
    const pages = { classic: render('classic', 'settings-admin'), modern: render('modern', 'settings-admin') };
    assert.ok(!render('modern', 'settings-member').includes('id="cp-interface-modal"'), 'The site setting is available only in the administrator view');
    await page.route(url => url.pathname === settingsPath, (route) => serveHtml(route, pages[savedStyles.at(-1) ?? 'classic']));
    await page.route(url => url.pathname === `${mount}/admin/interface`, async (route) => {
        const values = new URLSearchParams(route.request().postData());
        assert.equal(route.request().method(), 'POST');
        assert.equal(values.get('csrf_token'), 'view-fixture');
        savedStyles.push(values.get('interface_style'));
        await serveHtml(route, pages[savedStyles.at(-1)]);
    });
    await page.goto(origin + settingsPath);
    await page.locator('[data-modal-open="cp-username-modal"]').click();
    const usernameModal = page.locator('#cp-username-modal');
    assert.equal(await usernameModal.getByText('User #1000-0000-0000-0002', { exact: true }).isVisible(), true,
        'Username settings show the signed-in user number');
    await page.keyboard.press('Escape');
    const launcher = page.locator('[data-modal-open="cp-interface-modal"]');
    const selector = page.locator('#interface-style');
    await launcher.focus();
    await launcher.press('Enter');
    await page.waitForFunction(() => document.activeElement?.id === 'interface-style');
    await page.keyboard.press('Tab');
    await page.keyboard.press('Tab');
    assert.ok(await page.locator('#cp-interface-modal button[aria-label]').evaluate(button => button === document.activeElement));
    await page.keyboard.press('Escape');
    assert.equal(await selector.isVisible(), false);
    assert.ok(await launcher.evaluate(button => button === document.activeElement));
    for (const [before, after] of [['classic', 'modern'], ['modern', 'classic']]) {
        await launcher.click();
        assert.equal(await selector.inputValue(), before);
        await selector.selectOption(after);
        await Promise.all([
            page.waitForNavigation(),
            page.locator('#cp-interface-modal button[type="submit"]').click(),
        ]);
        assert.equal(await page.locator('link[href*="interface-modern.css"]').count(), after === 'modern' ? 1 : 0);
    }
    assert.deepEqual(savedStyles, ['modern', 'classic']);
}

async function checkMobile(page, width, screenshots) {
    const composer = page.locator('#message-composer-controls');
    const fields = await composer.evaluate(element => [...element.children].map(child => {
        const { x, y, width, height } = child.getBoundingClientRect();
        return { x, y, width, height };
    }));
    assert.ok(fields.length >= 3);
    assert.equal(new Set(fields.map(field => field.y)).size, 1, 'Composer stays on one row');
    assert.ok(fields.every(field => field.width >= 44 && field.height >= 44 && field.x + field.width <= width));
    assert.ok(fields.at(-2).width >= 128, 'The message input keeps usable writing space');
    assert.equal(await page.locator('#message-input').evaluate(node => getComputedStyle(node).fontSize), '16px');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), width);

    const topBar = page.locator('#mobile-top-bar');
    assert.ok((await topBar.boundingBox()).height <= 56, 'Navigation leaves room for messages');
    const toggle = page.locator('#sidebar-toggle-mobile');
    await toggle.click();
    assert.equal(await toggle.getAttribute('aria-expanded'), 'true');
    const sidebar = page.locator('#app-sidebar');
    assert.ok((await sidebar.boundingBox()).width >= width * 0.9);
    if (screenshots && width === 390) await page.screenshot({ path: resolve(screenshots, 'mobile-conversations.png') });
    await page.locator('#sidebar-close-mobile').click();
    assert.equal(await toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(await page.evaluate(() => document.activeElement.id), 'sidebar-toggle-mobile');

    const menuToggle = page.locator('#chat-header-menu-toggle');
    await menuToggle.click();
    assert.equal(await menuToggle.getAttribute('aria-expanded'), 'true');
    await menuToggle.click();

    // The layout viewport can retain its original size while the keyboard reduces the visual viewport.
    await page.evaluate(() => document.documentElement.style.setProperty('--app-vh', '300px'));
    const send = await composer.locator('button[type="submit"]').boundingBox();
    assert.ok(send.y + send.height <= 300, 'Send remains above the on-screen keyboard');
    const attachments = page.locator('#attachments-drawer');
    await page.locator('#attachments-toggle').click();
    assert.ok(await attachments.isVisible());
    const attachmentPicker = await page.locator('#attachments-select-button').boundingBox();
    assert.ok(attachmentPicker.y >= 0 && attachmentPicker.y + attachmentPicker.height <= 300);
    await page.locator('#attachments-toggle').click();
}

async function checkComposerGutters(page, style, width) {
    const gutters = await page.locator('#message-form').evaluate(async form => {
        await document.fonts.ready;
        const row = form.querySelector('#message-composer-controls');
        const send = row.querySelector('button[type="submit"]').getBoundingClientRect();
        const buttons = [...row.querySelectorAll('button')].map(button => button.getBoundingClientRect());
        const left = Math.min(...buttons.filter(button => Math.abs(button.y - send.y) < 1).map(button => button.left));
        const bounds = form.getBoundingClientRect();
        const label = row.querySelector('.message-send-label').getBoundingClientRect();
        return { left: left - bounds.left, right: bounds.right - send.right, labelLeft: label.left - send.left, labelRight: send.right - label.right };
    });
    assert.ok(gutters.left > 0 && Math.abs(gutters.left - gutters.right) <= 1,
        `${style} at ${width}px: composer should have equal side gutters (${gutters.left}px left, ${gutters.right}px right)`);
    if (style === 'Classic') {
        assert.ok(gutters.labelLeft >= 4 && gutters.labelRight >= 4 && Math.abs(gutters.labelLeft - gutters.labelRight) <= 1,
            `${style} at ${width}px: Send label should fit and be centered (${gutters.labelLeft}px left, ${gutters.labelRight}px right)`);
    } else {
        assert.equal(await page.locator('#message-composer-controls button[type="submit"]')
            .evaluate(button => getComputedStyle(button).paddingInlineStart), '0px');
    }
}

async function checkSidebarSearch(browser, mobile) {
    const dashboard = render('modern', 'dashboard', 'en');
    assert.doesNotMatch(dashboard, /<a[^>]*href="\/mount\/search"/, 'The dashboard has no duplicate global search link');
    const page = await browser.newPage({
        viewport: mobile ? { width: 390, height: 760 } : { width: 1280, height: 900 },
        isMobile: mobile, hasTouch: mobile, serviceWorkers: 'block', timezoneId: 'UTC',
    });
    page.setDefaultTimeout(5000);
    try {
        await open(page, render('modern', 'chat', 'en'), render('modern', 'fragment', 'en'));
        let saved = true;
        const row = { message_id: 91, chat_title: 'Weekend at the coast', chat_type_normalized: 'group',
            chat_number_formatted: '1000-0000-0000-0001', sender_username: 'camille' };
        await page.route('**/api/messages/search?*', route => {
            const params = new URL(route.request().url()).searchParams;
            const savedOnly = params.get('saved') === '1';
            const second = params.get('page') === '2';
            return route.fulfill({ json: {
                messages: !savedOnly || saved ? [{ ...row, content: savedOnly
                    ? (second ? 'Another bookmark' : 'Saved photos') : 'Matching photos' }] : [],
                total_pages: savedOnly && saved ? 2 : 1, page: second ? 2 : 1,
            } });
        });
        await page.route('**/api/messages/saved', route => {
            saved = new URLSearchParams(route.request().postData()).get('saved') === '1';
            return route.fulfill({ json: { saved } });
        });
        await page.route('**/api/users/search?*', route => {
            const query = new URL(route.request().url()).searchParams.get('q').toLowerCase();
            return route.fulfill({ json: { users: [
                { id: 3, username: 'Morgan', user_number: '1000000000000003', friendship_status: 'accepted',
                    personal_chat_number: '1000-0000-0000-0002' },
                { id: 4, username: 'Morgana', user_number: '1000000000000004', friendship_status: null },
            ].filter(user => user.username.toLowerCase().startsWith(query)) } });
        });
        await page.route('**/api/posts/search?*', route => route.fulfill({ json: { posts: [
            { post_id: 7, content: 'Photos from our trip', author_user_number_formatted: '1000-0000-0000-0003' },
        ] } }));
        await page.route('**/friends/request', route => route.fulfill({ json: { success: true } }));
        if (mobile) await page.locator('#sidebar-toggle-mobile').click();
        const sidebar = page.locator('#app-sidebar');
        const searchButton = sidebar.getByRole('button', { name: 'Search', exact: true });
        await searchButton.click();
        const search = page.getByRole('dialog', { name: 'Search', exact: true });
        await search.getByRole('link', { name: 'Weekend at the coast' }).waitFor();
        await search.getByRole('button', { name: 'Users', exact: true }).click();
        const users = search.locator('[data-search-panel="users"]');
        const userInput = users.getByRole('searchbox');
        await userInput.press('M');
        await users.getByText('Morgan', { exact: true }).waitFor();
        await userInput.fill('Morgana');
        await users.getByText('Morgan', { exact: true }).waitFor({ state: 'hidden' });
        await users.getByText('Morgana', { exact: true }).waitFor();
        await userInput.clear();
        await users.getByText('Morgana', { exact: true }).waitFor({ state: 'hidden' });

        for (const [mode, query, result] of [
            ['Messages', 'photos', 'Matching photos'],
            ['Posts', 'photos', 'Photos from our trip'], ['Saved messages', 'photos', 'Saved photos'],
        ]) {
            await search.getByRole('button', { name: mode, exact: true }).click();
            await search.getByRole('searchbox').fill(query);
            await search.getByRole('searchbox').press('Enter');
            await search.locator('[data-search-panel]:visible').getByText(result, { exact: true }).waitFor();
        }
        await page.keyboard.press('Escape');
        await search.waitFor({ state: 'hidden' });
        assert.equal(await searchButton.evaluate(node => node === document.activeElement), true);
        await searchButton.click();
        await search.getByRole('button', { name: 'Saved messages' }).click();
        assert.equal(await search.getByText('Saved photos', { exact: true }).count(), 0, 'Reopening requires a fresh search');
        await page.keyboard.press('Escape');

        const bookmark = sidebar.getByRole('button', { name: 'Saved messages' });
        await bookmark.locator('.fa-solid.fa-bookmark').waitFor();
        await bookmark.click();
        const savedList = page.getByRole('dialog', { name: 'Saved messages' });
        assert.equal(await savedList.getByRole('searchbox').count(), 0);
        await savedList.getByText('Saved photos').waitFor();
        await savedList.getByRole('button', { name: 'Next' }).click();
        await savedList.getByText('Another bookmark').waitFor();
        await savedList.getByRole('button', { name: 'Previous' }).click();
        await savedList.getByText('Saved photos').waitFor();
        await savedList.getByRole('button', { name: 'Close' }).click();
        if (mobile) await page.keyboard.press('Escape');
        const messageBookmark = page.locator('[data-app-action="toggle-saved-message"][data-message-key="91"]');
        await messageBookmark.evaluate(node => node.click());
        await messageBookmark.locator('i.fa-regular').waitFor({ state: 'attached' });
        if (mobile) await page.locator('#sidebar-toggle-mobile').click();
        await bookmark.locator('.fa-regular.fa-bookmark').waitFor();
        await bookmark.click();
        await savedList.getByText('You have no saved messages.').waitFor();
        await savedList.getByRole('button', { name: 'Close' }).click();

        await sidebar.getByRole('button', { name: 'New PM' }).click();
        const newMessage = page.getByRole('dialog', { name: 'New PM' });
        await newMessage.getByRole('searchbox').press('M');
        const friendRequest = newMessage.getByRole('button', { name: 'Add friend' });
        await friendRequest.click();
        await newMessage.getByRole('status').getByText('Friend request sent').waitFor();
        assert.equal(await friendRequest.isDisabled(), true);
        await newMessage.getByRole('link', { name: 'Private message' }).click();
        await page.waitForURL(origin + secondChatPath);
        await newMessage.waitFor({ state: 'hidden' });
        if (mobile) assert.equal(await sidebar.evaluate(node => node.classList.contains('mobile-open')), false);
        if (mobile) await page.locator('#sidebar-toggle-mobile').click();
        await searchButton.click();
        await page.goBack();
        await page.waitForURL(origin + chatPath);
        await search.waitFor({ state: 'hidden' });
    } finally {
        await page.close();
    }
}

async function run() {
    const modern = render('modern');
    const fragment = render('modern', 'fragment');
    assert.ok(/<link rel="stylesheet" href="\/mount\/assets\/css\/interface-modern\.css\?v=[a-f0-9]+">/.test(modern), 'Modern has a mounted and versioned stylesheet');
    assert.ok(!fragment.includes('interface-modern.css'), 'The conversation fragment reuses the loaded stylesheet');
    for (const style of [undefined, 'classic', 'invalid']) {
        assert.doesNotMatch(render(style), /interface-modern\.css/);
    }

    const browser = await chromium.launch({ args: ['--disable-background-networking'] });
    const screenshots = process.env.CAUSETTE_INTERFACE_SCREENSHOTS;
    try {
        await checkSidebarSearch(browser, false);
        await checkSidebarSearch(browser, true);
        await checkShortSidebar(browser, 'classic');
        await checkShortSidebar(browser, 'modern');
        await checkCompactSidebar(browser, 'classic', screenshots);
        await checkCompactSidebar(browser, 'modern', screenshots);
        const classicFrench = render('classic', 'chat', 'fr');
        for (const width of [320, 390, 430, 450]) {
            const page = await browser.newPage({ timezoneId: 'UTC', viewport: { width, height: 760 }, isMobile: true, hasTouch: true });
            await open(page, classicFrench, classicFrench);
            await checkComposerGutters(page, 'Classic', width);
            await page.locator('body').evaluate(body => body.classList.add('app-font-large'));
            await checkComposerGutters(page, 'Classic', width);
            await page.close();
        }
        for (const width of [320, 390, 430]) {
            const page = await browser.newPage({ timezoneId: 'UTC', viewport: { width, height: 760 }, isMobile: true, hasTouch: true });
            page.setDefaultTimeout(5000);
            await open(page, modern, fragment);
            if (screenshots && width === 390) await page.screenshot({ path: resolve(screenshots, 'mobile.png') });
            await checkMobile(page, width, screenshots);
            await checkComposerGutters(page, 'Modern', width);
            await page.close();
        }
        const page = await browser.newPage({ timezoneId: 'UTC', viewport: { width: 1440, height: 900 }, reducedMotion: 'reduce' });
        await open(page, modern, fragment);
        await checkSidebarSections(page);
        const header = page.locator('.chat-view-header');
        assert.equal(await header.evaluate(node => getComputedStyle(node).fontWeight), '650');
        assert.equal(await page.locator('#sidebar-close-mobile').isVisible(), false);
        assert.equal(await page.locator('.message-send-icon').isVisible(), false);
        await page.locator(`[data-sidebar-chat-number="1000000000000002"]`).click();
        await page.waitForFunction(() => document.getElementById('chat-title')?.textContent === 'Reading group');
        assert.equal(new URL(page.url()).pathname, secondChatPath);
        assert.equal(await page.locator('link[href*="interface-modern.css"]').count(), 1);
        const surfaces = new Set();
        for (const theme of ['dark', 'light', 'colorblind']) {
            await page.locator('html').evaluate((node, value) => {
                node.dataset.themePreference = value;
                window.dispatchEvent(new Event('causette:theme-preference'));
            }, theme);
            surfaces.add(await page.locator('#message-form button[type="submit"]').evaluate(node => getComputedStyle(node).backgroundColor));
            if (theme === 'light') {
                assert.equal(await page.locator('#app-brand').evaluate(node => getComputedStyle(node).color), 'rgb(15, 23, 42)');
            }
            if (screenshots && theme !== 'colorblind') await page.screenshot({ path: resolve(screenshots, `desktop-${theme}.png`) });
        }
        assert.equal(surfaces.size, 3, 'Modern primary action follows the three theme palettes');
        await page.setViewportSize({ width: 390, height: 760 });
        await checkSettings(page);
    } finally {
        await browser.close();
    }
    console.log('The optional interface fits mobile and desktop, including a reduced visual viewport.');
}

run().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
