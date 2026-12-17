const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync, readFileSync } = require('node:fs');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

const origin = 'https://causette-friendship.test';
const mount = '/mount';
const publicRoot = resolve(__dirname, '../public_html');
const cases = [
    ['dashboard', 'en', 'missing', 'off'],
    ['dashboard', 'fr', 'current', 'current', 'success', 'friendship_scope_saved'],
    ['settings-member', 'en', 'future', 'future', 'error', 'friendship_scope_invalid'],
    ['settings-member', 'fr', 'off', 'off'],
];
const icons = { off: 'fa-link-slash', current: 'fa-user-group', future: 'fa-user-plus' };

function render([view, language, scope, , kind, flash]) {
    if (process.env.CAUSETTE_FRIENDSHIP_FIXTURES) {
        return readFileSync(resolve(process.env.CAUSETTE_FRIENDSHIP_FIXTURES, `${view}-${language}.html`), 'utf8');
    }
    return execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-interface', 'modern', view, language,
        'documents-disabled', scope, ...(kind ? [kind, flash] : []),
    ], { encoding: 'utf8' });
}

(async () => {
    const browser = await chromium.launch();
    try {
        for (const fixture of cases) {
            const [view, language, , selected, kind] = fixture;
            const source = view === 'dashboard' ? 'dashboard' : 'settings';
            const path = source === 'dashboard' ? '/' : '/settings';
            const french = language === 'fr';
            const mobile = view === 'settings-member';
            const context = await browser.newContext({
                viewport: { width: 360, height: 740 }, isMobile: mobile, hasTouch: mobile, serviceWorkers: 'block', timezoneId: 'UTC',
            });
            let html = render(fixture);
            const pageUrl = origin + mount + path;
            await context.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== origin || !url.pathname.startsWith(mount + '/')) return route.abort();
                const assetPath = url.pathname.slice(mount.length);
                if (assetPath === '/friends/scope' && route.request().method() === 'POST') {
                    const scope = new URLSearchParams(route.request().postData()).get('scope');
                    html = render([view, language, scope, scope]);
                    return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
                }
                if (assetPath === path) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
                if (/^\/(assets|fonts)\//.test(assetPath)) {
                    const asset = resolve(publicRoot, '.' + assetPath);
                    if (existsSync(asset)) return route.fulfill({ path: asset });
                }
                return route.fulfill({ status: 404 });
            });
            const page = await context.newPage();
            await page.goto(pageUrl);
            const disclosure = page.locator('details#friendship-scope');
            const form = page.locator(`form[action="${mount}/friends/scope"]`);
            assert.equal(await form.count(), 1, `${view} must render the friendship scope POST form`);
            assert.equal(await form.isVisible(), false, 'Only the current-mode icon is visible before editing');
            const summary = disclosure.locator('summary');
            const names = french ? ['Désactivé', 'Membres actuels', 'Membres actuels et futurs']
                : ['Off', 'Current members', 'Current and future members'];
            const label = names[Object.keys(icons).indexOf(selected)];
            assert.ok(await summary.locator('.' + icons[selected]).isVisible());
            assert.ok((await summary.getAttribute('aria-label')).includes(label));
            const tooltip = summary.locator('.friendship-scope-tooltip');
            if (!mobile) {
                await summary.hover();
                await tooltip.waitFor();
                assert.ok((await tooltip.innerText()).includes(label));
                await summary.press('Enter');
            } else {
                await summary.tap();
            }
            assert.equal(await form.getAttribute('method').then(method => method.toLowerCase()), 'post');
            const choices = form.getByRole('radio');
            assert.deepEqual(await choices.evaluateAll(radios => radios.map(radio => radio.value)), ['off', 'current', 'future']);
            assert.equal(await form.locator(':checked').count(), 1);
            assert.equal(await form.locator(':checked').inputValue(), selected);
            for (const name of names) {
                assert.equal(await form.getByRole('radio', { name, exact: true }).count(), 1);
            }
            assert.match(await form.innerText(), french ? /Chaque membre peut supprimer/i : /Either member can remove/i);
            assert.match(await form.innerText(), french ? /uniquement par votre réglage/i : /created solely by your setting/i);
            assert.match(await form.innerText(), french ? /ajoutées manuellement sont conservées/i : /added manually stay in place/i);
            if (kind) {
                const toast = page.locator('#page-toast');
                assert.equal(await toast.getAttribute('data-toast-kind'), kind);
                assert.equal(await toast.getAttribute('data-toast-message'), kind === 'success'
                    ? 'Réglage des amitiés automatiques enregistré.' : 'Choose a valid automatic friendship option.');
            }
            const submit = form.getByRole('button', { name: french ? 'Enregistrer' : 'Save', exact: true });
            assert.ok(await submit.isVisible(), 'Opening the icon reveals the choices');
            assert.ok(await form.evaluate(element => {
                const bounds = element.getBoundingClientRect();
                return bounds.left >= 0 && bounds.right <= window.innerWidth && element.scrollWidth <= element.clientWidth;
            }), `${view} (${language}) fits the mobile viewport`);
            await form.locator('input[value="current"]').check();
            assert.deepEqual(await form.evaluate(element => Object.fromEntries(new FormData(element))), {
                csrf_token: 'view-fixture', origin: source, scope: 'current',
            });
            await Promise.all([page.waitForNavigation(), submit.click()]);
            assert.equal(await form.isVisible(), false, 'Saving collapses the choices again');
            assert.ok(await summary.locator('.fa-user-group').isVisible(), 'The saved mode is visible on the icon');
            await context.close();
        }
        console.log('Friendship scope renders, localizes and fits mobile in both views.');
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
