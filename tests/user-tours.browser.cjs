const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync } = require('node:fs');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

const origin = 'https://causette-help.test';
const mount = '/mount';
const publicRoot = resolve(__dirname, '../public_html');

function render(view, language = 'en', documents = false, style = 'modern') {
    return execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-interface', style, view, language,
        ...(documents ? ['documents-enabled'] : []),
    ], { encoding: 'utf8' });
}

async function serveFixture(context, views) {
    await context.route('**/*', route => {
        const url = new URL(route.request().url());
        if (url.origin !== origin || !url.pathname.startsWith(mount + '/')) return route.abort();
        const path = url.pathname.slice(mount.length);
        const html = views[path];
        if (html) {
            const nonce = html.match(/nonce="([^"]+)"/)[1];
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html, headers: {
                'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; style-src 'self'`,
            } });
        }
        if (/^\/(assets|fonts)\//.test(path)) {
            const file = resolve(publicRoot, '.' + path);
            if (existsSync(file)) return route.fulfill({ path: file });
            return route.fulfill({ status: 404 });
        }
        return route.fulfill({ json: { success: true, chats: [], notifications: [], call: null } });
    });
}

async function assertSpotlight(page, control) {
    const target = await control.boundingBox();
    const focus = await page.locator('.user-tour-spotlight').boundingBox();
    assert.ok(target && focus && Math.abs(target.y - focus.y) <= 5 && Math.abs(target.x - focus.x) <= 5,
        'The tour highlights the relevant control');
}

(async () => {
    const browser = await chromium.launch();
    try {
        const context = await browser.newContext({ serviceWorkers: 'block', timezoneId: 'UTC' });
        await serveFixture(context, {
            '/settings': render('settings-member'),
            '/': render('dashboard'),
        });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(origin + mount + '/');
        const invitation = page.getByRole('button', { name: 'Explore Causette' });
        await invitation.waitFor();
        assert.match(await invitation.locator('i').evaluate(icon => getComputedStyle(icon).animationName), /pulse/);
        assert.equal(await page.locator('#user-tour').isVisible(), false, 'The tour requires an explicit start');
        await page.getByRole('button', { name: 'Not now' }).click();
        await page.reload();
        assert.equal(await invitation.isVisible(), false, 'Dismissal survives reload');

        await page.goto(origin + mount + '/settings');
        const help = page.getByRole('region', { name: 'Help' });
        await help.waitFor({ timeout: 3000 });
        const guidePage = context.waitForEvent('page');
        await help.getByRole('link', { name: 'User guide' }).click();
        const guide = await guidePage;
        await guide.getByRole('heading', { name: 'Causette User Guide', exact: true }).waitFor();
        assert.equal(await guide.getByRole('link', { name: 'Back to Settings' }).evaluate(link => new URL(link.href).pathname), mount + '/settings');
        assert.equal(await help.getByRole('button', { name: 'Explore Documents' }).count(), 0);
        await help.getByRole('button', { name: 'Explore Causette' }).click();
        const tour = page.getByRole('dialog', { name: 'Your sidebar' });
        await tour.waitFor();
        assert.equal(new URL(page.url()).pathname, mount + '/');
        assert.ok(await tour.getByRole('heading').evaluate(heading => heading === document.activeElement));
        assert.match(await page.locator('#user-tour-description').textContent(), /Conversations.*PM/i);
        await assertSpotlight(page, page.locator('#chat-sidebar-mode-toggle'));
        await tour.getByRole('button', { name: 'Next' }).click();
        await page.getByRole('dialog', { name: 'Conversations' }).getByRole('button', { name: 'Back' }).click();
        await tour.waitFor();
        const desktopTour = page.locator('#user-tour');
        for (const title of ['Conversations', 'Private messages (PM)', 'Saved messages', 'Followed threads', 'Your friends', 'Posts', 'Find a message', 'Your notifications', 'Your status', 'Find the tours again']) {
            await desktopTour.getByRole('button', { name: 'Next' }).click();
            await desktopTour.getByRole('heading', { name: title }).waitFor();
            if (title === 'Your status') {
                assert.match(await page.locator('#user-tour-description').textContent(), /blue dot means Away.*automatically.*3 minutes/);
                await assertSpotlight(page, page.locator('#status-menu-toggle'));
            }
        }
        assert.match(await page.locator('#user-tour-description').textContent(), /Settings → Help.*other tours/);
        await page.keyboard.press('Escape');
        await desktopTour.waitFor({ state: 'hidden' });
        await page.waitForFunction(() => document.activeElement?.hasAttribute('data-tour-return'));
        assert.deepEqual(errors, []);
        const mobile = await browser.newContext({
            viewport: { width: 390, height: 720 }, isMobile: true, hasTouch: true,
            reducedMotion: 'reduce', serviceWorkers: 'block', timezoneId: 'UTC',
        });
        await serveFixture(mobile, {
            '/': render('dashboard', 'fr', true, 'classic'),
            '/settings': render('settings-member', 'fr', true, 'classic'),
            '/documents': render('documents', 'fr', true, 'classic'),
        });
        const phone = await mobile.newPage();
        phone.setDefaultTimeout(8000);
        await phone.goto(origin + mount + '/');
        const overview = phone.getByRole('button', { name: 'Découvrir Causette' });
        await overview.waitFor();
        assert.equal(await overview.locator('i').evaluate(icon => getComputedStyle(icon).animationName), 'none');
        await overview.click();
        const mobileTour = phone.getByRole('dialog', { name: 'La barre de gauche' });
        await mobileTour.waitFor();
        await assertSpotlight(phone, phone.locator('#chat-sidebar-mode-toggle'));
        const mobileDialog = phone.locator('#user-tour');
        for (const [heading, sectionTitle, explanation] of [
            ['Conversations', 'Conversations', /à plusieurs.*famille/i],
            ['Messages privés (MP)', 'MP', /à deux.*une seule personne/i],
        ]) {
            await mobileDialog.getByRole('button', { name: 'Suivant' }).click();
            await mobileDialog.getByRole('heading', { name: heading, exact: true }).waitFor();
            assert.match(await phone.locator('#user-tour-description').textContent(), explanation);
            await assertSpotlight(phone, phone.locator('#app-sidebar').getByRole('heading', { name: sectionTitle, exact: true }));
        }
        for (const [name, role] of [['Messages enregistrés', 'button'], ['Fils suivis', 'link']]) {
            await mobileDialog.getByRole('button', { name: 'Suivant' }).click();
            await mobileDialog.getByRole('heading', { name }).waitFor();
            await assertSpotlight(phone, phone.locator('#app-sidebar').getByRole(role, { name }));
        }
        await mobileDialog.getByRole('button', { name: 'Suivant' }).click();
        assert.equal(await phone.locator('#app-sidebar').isVisible(), false, 'The tour restores the rest of the page after the sidebar steps');
        for (const name of ['Publications', 'Retrouver un message', 'Vos notifications', 'Votre statut', 'Retrouver les visites guidées']) {
            await mobileDialog.getByRole('button', { name: 'Suivant' }).click();
            await mobileDialog.getByRole('heading', { name }).waitFor();
            if (name === 'Publications') {
                assert.match(await phone.locator('#user-tour-description').textContent(), /annonce.*Nouvelle publication.*membres du site/i);
                await assertSpotlight(phone, phone.locator('[data-app-action="new-post"]').first());
            }
            if (name === 'Votre statut') {
                assert.match(await phone.locator('#user-tour-description').textContent(), /point bleu.*En pause.*automatiquement.*3 minutes/);
                await assertSpotlight(phone, phone.locator('#status-menu-toggle'));
            }
        }
        assert.match(await phone.locator('#user-tour-description').textContent(), /Paramètres → Aide.*autres visites/);
        await mobileDialog.getByRole('button', { name: 'Terminer' }).click();
        await phone.goto(origin + mount + '/documents');
        const documentsInvite = phone.getByRole('button', { name: 'Découvrir les documents' });
        await documentsInvite.waitFor();
        await documentsInvite.click();
        const documentsTour = phone.getByRole('dialog', { name: 'Ajouter des fichiers' });
        await documentsTour.waitFor();
        const dialog = phone.locator('#user-tour');
        const upload = await phone.locator('#documents-upload summary').boundingBox();
        const uploadSpotlight = await phone.locator('.user-tour-spotlight').boundingBox();
        assert.ok(Math.abs(upload.y - uploadSpotlight.y) <= 5, 'The spotlight tracks the control after the invitation disappears');
        for (const title of ['Choisir une liste de fichiers', 'Retrouver un fichier', 'Ranger les fichiers partagés']) {
            await dialog.getByRole('button', { name: 'Suivant' }).click();
            await dialog.getByRole('heading', { name: title }).waitFor();
        }
        await dialog.getByRole('button', { name: 'Terminer' }).click();
        await phone.reload();
        assert.equal(await documentsInvite.isVisible(), false);
        await phone.goto(origin + mount + '/settings');
        const frenchHelp = phone.getByRole('region', { name: 'Aide' });
        const frenchGuidePage = mobile.waitForEvent('page');
        await frenchHelp.getByRole('link', { name: 'Guide d’utilisation' }).click();
        const frenchGuide = await frenchGuidePage;
        assert.equal(new URL(frenchGuide.url()).pathname, mount + '/assets/help/user-guide-fr.html');
        assert.equal(await frenchGuide.locator('html').getAttribute('lang'), 'fr');
        for (const image of await frenchGuide.locator('figure img').all()) {
            await image.scrollIntoViewIfNeeded();
            assert.ok(await image.evaluate(img => img.decode().then(() => img.naturalWidth > 0)));
        }
        await frenchGuide.getByRole('link', { name: 'English' }).click();
        await frenchGuide.getByRole('heading', { name: 'Causette User Guide', exact: true }).waitFor();
        await frenchGuide.close();
        await phone.evaluate(() => localStorage.setItem('prologue.sidebar.chatMode', 'pm'));
        await phone.reload();
        await frenchHelp.getByRole('button', { name: 'Découvrir Causette' }).click();
        await mobileTour.waitFor();
        await mobileDialog.getByRole('button', { name: 'Suivant' }).click();
        await mobileDialog.getByRole('heading', { name: 'Conversations', exact: true }).waitFor();
        await phone.locator('#sidebar-group-chats').waitFor({ state: 'hidden' });
        await assertSpotlight(phone, phone.locator('[data-chat-sidebar-mode="group"]'));
        await phone.keyboard.press('Escape');
        await mobileDialog.waitFor({ state: 'hidden' });
        await phone.locator('#app-sidebar').waitFor({ state: 'hidden' });
        await phone.goBack();
        await frenchHelp.getByRole('button', { name: 'Découvrir les documents' }).click();
        await documentsTour.waitFor();
        assert.equal(new URL(phone.url()).pathname, mount + '/documents');
        for (const figure of await guide.locator('figure img').all()) {
            await figure.scrollIntoViewIfNeeded();
            assert.ok(await figure.evaluate(img => img.decode().then(() => img.naturalWidth > 0)));
        }
        await context.close();
        await mobile.close();
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
