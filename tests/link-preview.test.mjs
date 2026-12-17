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

    addEventListener() {}

    showModal() {
        this.open = true;
    }
}

const script = new URL('../public_html/assets/js/link-previews.js', import.meta.url);
assert.ok(existsSync(script), 'The browser must render stored conversation previews.');
const chat = new Element('main');
const scope = vm.createContext({
    URL,
    document: { createElement: tag => new Element(tag), getElementById: () => chat, addEventListener() {} },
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
const videoPreview = { ...preview, url: 'https://www.youtube.com/watch?v=abcdefghijk', youtube: 'abcdefghijk' };
const video = scope.createLinkPreview(videoPreview, 7, 8, true);
const [siteLabel, videoTitle] = video.children[0].children[0].children;
assert.equal(siteLabel.textContent, 'YouTube');
assert.equal(videoTitle.tagName, 'strong');
assert.equal(videoTitle.textContent, videoPreview.title);
const untitled = scope.createLinkPreview({ ...videoPreview, title: '' }, 7, null, false);
assert.equal(untitled.children[0].children[0].children[1].textContent, 'youtube_video_title');
assert.equal(video.children[1].dataset.previewPlay, 'abcdefghijk');
assert.equal(video.children[2].dataset.previewRemove, '/api/threads/7/replies/8/link-preview/remove');

scope.openLinkPreviewVideo({ dataset: { previewPlay: 'abcdefghijk' } });
const [dialog] = chat.children;
assert.ok(dialog.open, 'The video control opens the embedded player.');
const [controls, frame] = dialog.children;
const fallback = controls.children.find(child => child.tagName === 'a');
assert.equal(fallback?.href, 'https://www.youtube.com/watch?v=abcdefghijk',
    'The player must offer a direct YouTube link even when the embed requires sign-in.');
assert.equal(fallback.target, '_blank');
assert.equal(fallback.rel, 'noopener noreferrer');
assert.equal(frame.src, 'https://www.youtube-nocookie.com/embed/abcdefghijk');
scope.openLinkPreviewVideo({ dataset: { previewPlay: 'bad/path?x=' } });
assert.equal(chat.children.length, 1, 'An invalid video identifier must never create a player or an external link.');

assert.deepEqual(
    Array.from(scope.messageLinkMatches('See (https://news.example.org/a_(b)).'), part => part.url),
    ['https://news.example.org/a_(b)'],
);
