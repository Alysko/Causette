const assert = require('node:assert/strict');
const { chromium } = require('playwright');

const bootstrapToken = process.env.CAUSETTE_PREPROD_BOOTSTRAP_TOKEN;
const administrator = process.env.CAUSETTE_PREPROD_ADMIN_USERNAME ?? 'preprod';
const administratorEmail = process.env.CAUSETTE_PREPROD_ADMIN_EMAIL ?? 'preprod@example.test';
const password = process.env.CAUSETTE_PREPROD_ADMIN_PASSWORD;

function localEndpoint() {
    const url = new URL(process.env.CAUSETTE_PREPROD_URL ?? 'https://causette.localhost:39443');
    const loopback = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname) || url.hostname.endsWith('.localhost');
    assert.ok(url.protocol === 'https:' && loopback && !url.username && !url.password && !url.search && !url.hash,
        'Use a local HTTPS origin without credentials, query, or fragment');
    return url.href.replace(/\/$/, '');
}

async function submit(page, endpoint, form, expectedStatus) {
    const [response] = await Promise.all([
        page.waitForResponse(result => result.url() === endpoint && result.request().method() === 'POST'),
        form.locator('button[type=submit]').click(),
    ]);
    if (response.status() !== expectedStatus) {
        const alert = await page.getByRole('alert').first().textContent({ timeout: 1000 }).catch(() => null);
        throw new Error(`POST ${new URL(endpoint).pathname} returned ${response.status()}${alert ? ` (${alert.trim()})` : ''}`);
    }
}

async function install(page, base) {
    const endpoint = `${base}/install`;
    const status = (await page.goto(endpoint)).status();
    if (status === 404 && !bootstrapToken) {
        console.log('The installer is closed on the existing local instance.');
        return;
    }
    assert.equal(status, 200, 'The local installer is open for first-run setup');
    assert.match(bootstrapToken ?? '', /^[A-Za-z0-9_-]{48,128}$/, 'Provide the local setup token');
    const operator = page.locator('form:has(input[name=stage][value=authorize])');
    const account = page.locator('form:has(input[name=stage][value=install])');
    assert.equal(await account.count(), 0, 'Administrator creation requires operator authorization');
    await operator.locator('#bootstrap-token').fill(bootstrapToken);
    await submit(page, endpoint, operator, 200);
    await account.locator('#admin-username').fill(administrator);
    await account.locator('#admin-email').fill(administratorEmail);
    await account.locator('#admin-password').fill(password);
    await submit(page, endpoint, account, 200);
    await page.locator('main a[href$="/login"]').waitFor();
    assert.equal((await page.goto(endpoint)).status(), 404, 'Setup closes after installation');
    console.log('Browser setup authorized the operator, created the administrator, and closed the installer.');
}

async function login(page, base) {
    const endpoint = `${base}/login`;
    assert.equal((await page.goto(endpoint)).status(), 200);
    const form = page.locator('form:has(#login-identifier)');
    await form.locator('#login-identifier').fill(administrator);
    await form.locator('#login-password').fill(password);
    await form.locator('#remember_me').setChecked(false);
    await submit(page, endpoint, form, 302);
    await page.waitForURL(`${base}/`);
    const settings = await page.goto(`${base}/settings`);
    assert.equal(settings.status(), 200);
    await page.locator('#settings-administration').waitFor();
    console.log('A fresh browser session signed in and opened administrator settings.');
}

async function checkDocuments(page, base, enable) {
    if (enable) {
        await page.locator('[data-modal-open="cp-documents-modal"]').click();
        const activate = page.locator('#cp-documents-modal form:has(input[name=documents_enabled][value="1"])');
        if (await activate.count()) {
            await submit(page, `${base}/admin/documents`, activate, 302);
            await page.waitForURL(`${base}/settings`);
        }
    }
    await page.locator('#settings-help').waitFor();
    await page.locator('button[data-tour-open="documents"]').waitFor();
    assert.equal((await page.goto(`${base}/documents`)).status(), 200);
    await page.locator('#documents-title').waitFor();
    assert.equal((await page.goto(`${base}/settings`)).status(), 200);
    console.log('Documents is enabled and its tour is available in Settings.');
}

async function checkGuide(page, base) {
    const link = page.locator('a[href$="/assets/help/user-guide.html"], a[href$="/assets/help/user-guide-fr.html"]');
    const [guide] = await Promise.all([page.waitForEvent('popup'), link.click()]);
    await guide.waitForLoadState();
    try {
        for (const language of ['en', 'fr']) {
            const html = guide.locator('html');
            const active = await html.getAttribute('lang');
            if (active !== language) {
                await guide.locator(`a[hreflang="${language}"]`).click();
                await guide.waitForURL(`${base}/assets/help/user-guide${language === 'fr' ? '-fr' : ''}.html`);
            }
            assert.equal(await html.getAttribute('lang'), language);
            const screenshots = await guide.locator('main img').evaluateAll(async images => {
                for (const image of images) {
                    image.loading = 'eager';
                    await image.decode();
                }
                return images.filter(image => image.naturalWidth > 0).length;
            });
            assert.equal(screenshots, 3, 'All three guide screenshots load');
        }
        await guide.locator('header a[href$="/settings"]').click();
        await guide.waitForURL(`${base}/settings`);
        await guide.locator('#settings-help').waitFor();
        console.log('Both user guides, their screenshots, and their Settings links work.');
    } finally {
        await guide.close();
    }
}

async function run() {
    const base = localEndpoint();
    assert.ok(password, 'Set CAUSETTE_PREPROD_ADMIN_PASSWORD for the local administrator');
    const browser = await chromium.launch({ args: ['--disable-background-networking', '--no-proxy-server'] });
    const errors = [];
    const freshContext = async () => {
        const context = await browser.newContext({
            ignoreHTTPSErrors: true,
            locale: 'en-US',
            timezoneId: 'UTC',
            serviceWorkers: 'block',
        });
        await context.route('**/*', route => new URL(route.request().url()).origin === new URL(base).origin
            ? route.continue() : route.abort());
        context.on('page', opened => opened.on('pageerror', failure => errors.push(failure.message)));
        return context;
    };
    try {
        const setup = await freshContext();
        await install(await setup.newPage(), base);
        await setup.close();
        const session = await freshContext();
        const privateConfiguration = await session.request.head(`${base}/storage/causette.json`, { maxRedirects: 0 });
        assert.ok([403, 404].includes(privateConfiguration.status()), 'Private configuration is unavailable over HTTPS');
        console.log(`The public URL for private configuration returned HTTP ${privateConfiguration.status()}.`);
        const page = await session.newPage();
        await login(page, base);
        const enable = process.env.CAUSETTE_PREPROD_ENABLE_DOCUMENTS === '1';
        if (enable || process.env.CAUSETTE_PREPROD_REQUIRE_DOCUMENTS === '1') {
            await checkDocuments(page, base, enable);
        }
        await checkGuide(page, base);
        assert.deepEqual(errors, [], 'Browser pages render without uncaught errors');
    } finally {
        await browser.close();
    }
}

run().catch(error => {
    let report = String(error.stack ?? error);
    for (const secret of [bootstrapToken, password].filter(Boolean)) {
        report = report.replaceAll(secret, '[redacted]');
    }
    console.error(report);
    process.exitCode = 1;
});
