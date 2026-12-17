import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import vm from 'node:vm';

class Element {
    constructor(tag) {
        this.tagName = tag;
        this.children = [];
        this.dataset = {};
    }

    append(...children) {
        this.children.push(...children);
    }

    setAttribute(name, value) {
        this[name] = value;
    }
}

const script = new URL('../public_html/assets/js/link-previews.js', import.meta.url);
assert.ok(existsSync(script), 'The browser must render stored conversation previews.');
const scope = vm.createContext({
    URL,
    document: { createElement: tag => new Element(tag), addEventListener() {} },
    uiText: key => key,
});
vm.runInContext(readFileSync(script, 'utf8'), scope);

const preview = {
    url: 'https://news.example.org/article',
    title: '<em>Untrusted title</em>',
    description: 'Résumé',
    image: 'data:image/svg+xml,test',
    youtube: 'untrusted/path',
};
const card = scope.createLinkPreview(preview, 7, null, true);
const [anchor, remove] = card.children;
assert.equal(anchor.href, preview.url);
assert.equal(anchor.children.length, 1, 'External image and unrecognized video data must be ignored.');
assert.equal(anchor.children[0].children[1].textContent, preview.title);
assert.equal(remove.dataset.previewRemove, '/api/messages/7/link-preview/remove');
assert.equal(scope.createLinkPreview(preview, 7, 8, false).children.length, 1);
assert.equal(scope.createLinkPreview({...preview, url: 'javascript:alert(0)'}, 7, null, true), null);
const video = scope.createLinkPreview({...preview, youtube: 'abcdefghijk'}, 7, 8, true);
assert.equal(video.children[1].dataset.previewPlay, 'abcdefghijk');
assert.equal(video.children[2].dataset.previewRemove, '/api/threads/7/replies/8/link-preview/remove');

assert.deepEqual(
    Array.from(scope.messageLinkMatches('See (https://news.example.org/a_(b)).'), part => part.url),
    ['https://news.example.org/a_(b)'],
);
