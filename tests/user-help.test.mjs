import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const root = new URL('../public_html/', import.meta.url);
const read = path => readFileSync(new URL(path, root), 'utf8');

for (const [language, suffix, alternate] of [['en', '', '-fr'], ['fr', '-fr', '']]) {
    test(`the ${language} guide ships with local illustrations and working navigation`, () => {
        const guide = new URL(`assets/help/user-guide${suffix}.html`, root);
        const html = readFileSync(guide, 'utf8');
        assert.ok(html.includes(`<html lang="${language}">`));
        assert.ok(html.includes(`href="user-guide${alternate}.html"`), 'The guide links to its other language');
        const anchors = new Set([...html.matchAll(/\bid="([^"]+)"/g)].map(([, id]) => id));
        for (const [, id] of html.matchAll(/href="#([^"]+)"/g)) {
            assert.ok(anchors.has(id), `Missing guide section: ${id}`);
        }
        const accountSection = html.match(/<section id="settings">([\s\S]+?)<\/section>/)?.[1] ?? '';
        assert.match(accountSection, language === 'fr'
            ? /point bleu.*En pause.*automatiquement.*3 minutes.*1 heure/s
            : /blue dot.*Away.*automatically.*3 minutes.*1 hour/s);

        const screenshots = new Set();
        for (const [, attributes] of html.matchAll(/<img\b([^>]+)>/g)) {
            const path = attributes.match(/\bsrc="([^"]+)"/)?.[1];
            assert.match(path ?? '', /^[a-z-]+\.png$/);
            assert.match(attributes, /\balt="[^"]+"/);
            const image = readFileSync(new URL(path, guide));
            assert.equal(image.subarray(0, 8).toString('hex'), '89504e470d0a1a0a', path);
            assert.match(attributes, new RegExp(`\\bwidth="${image.readUInt32BE(16)}"`), path);
            assert.match(attributes, new RegExp(`\\bheight="${image.readUInt32BE(20)}"`), path);
            screenshots.add(path);
        }
        assert.deepEqual([...screenshots].sort(), ['conversations', 'documents', 'settings'].map(name => name + suffix + '.png'));
        assert.match(html, /href="user-guide\.css"/);
        assert.ok(readFileSync(new URL('user-guide.css', guide), 'utf8').trim());
    });
}

test('the guide and tours point to controls on the covered application pages', () => {
    const views = ['dashboard', 'documents', 'layouts/main'].map(view => read(`app/views/${view}.php`));
    const steps = read('app/views/partials/user-tour-invitation.php');
    const stops = new Set(views.flatMap(view => [...view.matchAll(/data-tour-stop="([^"]+)"/g)].map(([, name]) => name)));
    const lists = [...steps.matchAll(/\[((?:'[a-z-]+',\s*)*'[a-z-]+')\]/g)].map(([, list]) => [...list.matchAll(/'([^']+)'/g)].map(([, name]) => name));
    assert.equal(lists.length, 2);
    assert.ok(lists.flat().includes('presence'), 'The guided tour explains the status indicator.');
    for (const name of lists.flat()) {
        assert.ok(stops.has(name), `Missing interface control for tour stop: ${name}`);
        for (const locale of ['en', 'fr']) {
            const catalog = read(`app/locales/${locale}/tour.php`);
            for (const field of ['title', 'body']) {
                assert.ok(catalog.includes(`'${name.replaceAll('-', '_')}_${field}'`), `Missing ${locale} text for ${name}`);
            }
        }
    }
    assert.match(read('app/views/settings.php'), /base_url\('\/assets\/help\/' \. \$userGuide\)/);
});
