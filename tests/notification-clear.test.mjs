import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { createContext, runInContext } from 'node:vm';

const app = readFileSync(new URL('../public_html/assets/js/app.js', import.meta.url), 'utf8');
const notification = readFileSync(new URL('../public_html/assets/js/notification.js', import.meta.url), 'utf8');

function notificationFixture() {
    const clearButton = { disabled: false, classList: { add() {}, remove() {} } };
    const list = { innerHTML: '', querySelectorAll: () => [] };
    const mobileBadge = { textContent: '', classList: { add() {}, remove() {} } };
    const document = {
        title: '(1) Causette',
        addEventListener() {},
        getElementById: id => ({
            'notification-clear-all-btn': clearButton,
            'notification-history-list': list,
            'notification-history-count-mobile': mobileBadge,
        })[id] ?? null,
    };
    const requests = [];
    const removedPopups = [];
    const errors = [];
    const context = createContext({
        window: {
            CAUSETTE_BASE_PATH: '/community',
            CSRF_TOKEN: 'synthetic-token',
            CAUSETTE_UI: { labels: { failed_to_clear_notifications: 'Unable to clear notifications' } },
        },
        document, URLSearchParams,
        setTimeout: () => 1,
        clearTimeout() {},
        fetch: (url, options) => new Promise((resolve, reject) => requests.push({ url, options, resolve, reject })),
        removePopup: () => removedPopups.push(1),
    });
    runInContext(app.slice(0, app.indexOf('window.sendFriendRequest =')), context);
    runInContext(notification, context);
    context.window.refreshUtcTimestamps = undefined;
    context.showToast = (message, kind) => errors.push([message, kind]);
    runInContext(`
        toastHistory = [{ id: 1, metadata: { notificationId: 10 } }];
        toastHistoryNextId = 2;
        unreadNotificationCount = 1;
        activeToastPopups.set(1, { element: { remove: removePopup } });
        renderToastHistory();
    `, context);
    return { context, document, list, mobileBadge, clearButton, requests, errors, removedPopups };
}

const json = (data, status = 200) => ({
    ok: status >= 200 && status < 300,
    status,
    text: async () => JSON.stringify(data),
    json: async () => data,
});

for (const [failure, respond] of [
    ['rejected form', request => request.resolve(json({ success: false }, 419))],
    ['login redirect', request => request.resolve({ ok: true, text: async () => '<html>Sign in</html>' })],
    ['network failure', request => request.reject(new TypeError('Fixture offline'))],
]) {
    test(`clearing notifications preserves the inbox after a ${failure} and allows a retry`, async () => {
        const { context, document, list, mobileBadge, clearButton, requests, errors, removedPopups } = notificationFixture();
        const clearing = context.clearAllNotifications();
        assert.equal(clearButton.disabled, true);
        assert.equal(requests[0].url, '/community/api/notifications/clear');
        assert.equal(requests[0].options.body, 'csrf_token=synthetic-token');
        respond(requests[0]);
        await clearing;

        assert.match(list.innerHTML, /data-toast-id="1"/);
        assert.equal(document.title, '(1) Causette');
        assert.equal(mobileBadge.textContent, '1');
        assert.equal(clearButton.disabled, false);
        assert.deepEqual(errors, [['Unable to clear notifications', 'error']]);
        assert.deepEqual(removedPopups, []);

        const retry = context.clearAllNotifications();
        requests[1].resolve(json({ success: true }));
        await retry;

        assert.doesNotMatch(list.innerHTML, /data-toast-id=/);
        assert.equal(document.title, 'Causette');
        assert.equal(mobileBadge.textContent, '0');
        assert.equal(clearButton.disabled, false);
        assert.deepEqual(removedPopups, [1]);
    });
}

test('a poll started during a clear waits for confirmation and displays newly arrived notifications', async () => {
    const { context, list, mobileBadge, requests } = notificationFixture();
    const clearing = context.clearAllNotifications();
    const polling = context.fetchNotifications();
    assert.deepEqual(requests.map(request => request.url), ['/community/api/notifications/clear']);
    requests[0].resolve(json({ success: true }));
    await clearing;

    assert.equal(requests[1].url, '/community/notifications');
    requests[1].resolve(json({ notifications: [{ id: 11, read: 0 }], seen_ids: [11] }));
    await polling;

    assert.doesNotMatch(list.innerHTML, /data-toast-id="1"/);
    assert.match(list.innerHTML, /data-toast-id="2"/);
    assert.equal(mobileBadge.textContent, '1');
});

test('a clear waits for a pending inbox response before making the request', async () => {
    const { context, list, requests } = notificationFixture();
    const polling = context.fetchNotifications();
    const clearing = context.clearAllNotifications();
    assert.deepEqual(requests.map(request => request.url), ['/community/notifications']);
    requests[0].resolve(json({ notifications: [{ id: 11, read: 0 }], seen_ids: [11] }));
    await polling;
    await Promise.resolve();

    assert.equal(requests[1].url, '/community/api/notifications/clear');
    assert.match(list.innerHTML, /data-toast-id="2"/);
    requests[1].resolve(json({ success: true }));
    await clearing;

    assert.doesNotMatch(list.innerHTML, /data-toast-id=/);
});

test('a confirmed clear leaves feedback created while the request was pending', async () => {
    const { context, list, requests } = notificationFixture();
    const clearing = context.clearAllNotifications();
    runInContext(`
        toastHistory.unshift({ id: toastHistoryNextId++, message: 'Draft saved', kind: 'success' });
        renderToastHistory();
    `, context);
    requests[0].resolve(json({ success: true }));
    await clearing;

    assert.doesNotMatch(list.innerHTML, /data-toast-id="1"/);
    assert.match(list.innerHTML, /data-toast-id="2"/);
});
