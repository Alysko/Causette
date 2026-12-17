const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const { existsSync } = require('node:fs');
const { resolve } = require('node:path');
const { chromium } = require('playwright');

const origin = 'https://causette-call-tour.test';
const settingsUrl = `${origin}/mount/settings`;
const publicRoot = resolve(__dirname, '../public_html');

function renderSettings(language, theme) {
    return execFileSync(process.env.PHP_BINARY || 'php', [
        resolve(__dirname, 'chat-bootstrap.test.php'), '--render-interface', theme, 'settings-member', language,
    ], { encoding: 'utf8' });
}

async function checkTour(browser, { mobile, language, help, label, next, back, finish, headings }) {
    const context = await browser.newContext({
        viewport: mobile ? { width: 360, height: 640 } : { width: 1280, height: 800 },
        isMobile: mobile, hasTouch: mobile, serviceWorkers: 'block', timezoneId: 'UTC',
    });
    const html = renderSettings(language, mobile ? 'classic' : 'modern');
    const nonce = html.match(/nonce="([^"]+)"/)[1];
    const mutations = [];
    await context.route('**/*', route => {
        const request = route.request();
        const url = new URL(request.url());
        if (url.origin !== origin || !url.pathname.startsWith('/mount/')) return route.abort();
        if (url.href === settingsUrl) {
            return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html, headers: {
                'Content-Security-Policy': `default-src 'self'; script-src 'self' 'nonce-${nonce}'; style-src 'self'`,
            } });
        }
        const localAsset = url.pathname.match(/^\/mount(\/(?:assets|fonts)\/.*)$/)?.[1];
        if (localAsset) {
            const file = resolve(publicRoot, `.${localAsset}`);
            return existsSync(file) ? route.fulfill({ path: file }) : route.fulfill({ status: 404 });
        }
        if (request.method() !== 'GET' && /\/api\/calls\/|\/settings\/call-video/.test(url.pathname)) {
            mutations.push(`${request.method()} ${url.pathname}`);
        }
        return route.fulfill({ json: { success: true, chats: [], notifications: [], call: null } });
    });
    await context.addInitScript(() => {
        window.mediaRequests = [];
        for (const name of ['getUserMedia', 'getDisplayMedia']) {
            Object.defineProperty(navigator.mediaDevices, name, {
                value: () => {
                    window.mediaRequests.push(name);
                    return Promise.reject(new Error('Media is unavailable in this test'));
                },
            });
        }
    });

    try {
        const page = await context.newPage();
        page.setDefaultTimeout(5000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(settingsUrl);
        assert.equal(await page.locator('#start-voice-call-button').count(), 0, 'Settings has no active conversation');
        const tour = page.locator('#user-tour');
        assert.equal(await tour.isVisible(), false, 'The tour starts on request');
        const launcher = page.getByRole('region', { name: help }).getByRole('button', { name: label });
        await launcher.click();
        assert.equal(page.url(), settingsUrl, 'The tour works on Settings without navigating to a conversation');

        for (const [index, title] of headings.entries()) {
            if (index > 0) await tour.getByRole('button', { name: next }).click();
            const heading = tour.getByRole('heading', { name: title, exact: true });
            await heading.waitFor();
            assert.ok(await heading.evaluate(item => item === document.activeElement));
            const example = tour.locator('.user-tour-example');
            if (index < headings.length - 1) {
                await example.waitFor();
                assert.equal(await example.locator('a, button, input, [tabindex], [data-app-action]').count(), 0);
                await example.click();
                assert.equal(await heading.isVisible(), true);
                const card = await tour.locator('.user-tour-card').boundingBox();
                const windowSize = page.viewportSize();
                assert.ok(card.x >= 0 && card.y >= 0 && card.x + card.width <= windowSize.width
                    && card.y + card.height <= windowSize.height, 'The example and its controls fit in the viewport');
            } else {
                assert.equal(await example.count(), 0);
                const target = await page.locator('[data-tour-stop="call-video-settings"]').boundingBox();
                const spotlight = await tour.locator('.user-tour-spotlight').boundingBox();
                assert.ok(target && spotlight && Math.abs(target.y - spotlight.y) <= 5 && Math.abs(target.x - spotlight.x) <= 5,
                    'The last step highlights the real video-quality preference');
            }
        }

        await tour.getByRole('button', { name: back }).click();
        await tour.getByRole('heading', { name: headings.at(-2), exact: true }).waitFor();
        await tour.getByRole('button', { name: next }).click();
        await tour.getByRole('button', { name: finish }).click();
        await tour.waitFor({ state: 'hidden' });
        await page.waitForFunction(() => document.activeElement?.getAttribute('data-tour-open') === 'calls');
        await launcher.click();
        await tour.getByRole('heading', { name: headings[0], exact: true }).waitFor();
        await page.keyboard.press('Escape');
        await tour.waitFor({ state: 'hidden' });
        assert.equal(await page.locator('#call-overlay').isVisible(), false);
        assert.deepEqual(await page.evaluate(() => window.mediaRequests), []);
        assert.deepEqual(mutations, []);
        assert.deepEqual(errors, []);
    } finally {
        await context.close();
    }
}

(async () => {
    const browser = await chromium.launch();
    try {
        await checkTour(browser, {
            mobile: false, language: 'en', help: 'Help', label: 'Explore audio and video calls',
            next: 'Next', back: 'Back', finish: 'Finish',
            headings: ['Start a call', 'Answer or join a call', 'Microphone and camera', 'Share your screen',
                'Adjust an ongoing call', 'Set your default video quality'],
        });
        await checkTour(browser, {
            mobile: true, language: 'fr', help: 'Aide', label: 'Découvrir les appels audio et vidéo',
            next: 'Suivant', back: 'Précédent', finish: 'Terminer',
            headings: ['Lancer un appel', 'Répondre ou rejoindre un appel', 'Microphone et caméra', 'Partager votre écran',
                'Régler un appel en cours', 'Choisir la qualité vidéo par défaut'],
        });
    } finally {
        await browser.close();
    }
})().catch(error => {
    console.error(error);
    process.exitCode = 1;
});
