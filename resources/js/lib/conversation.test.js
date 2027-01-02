import assert from 'node:assert/strict';
import test from 'node:test';
import { createConversation } from './conversation.js';

const ME = 1;
const message = (id, extra = {}) => ({ id, ref: `v1.${id}`, user: { id: 2 }, text: `m${id}`, document: {}, sealed: `s${id}`, reactions: [], ...extra });
const range = (from, to) => Array.from({ length: to - from + 1 }, (_, index) => message(from + index));
const ids = (timeline) => timeline.state.items.map((item) => item.id);

/** A server whose answers wait until the test lets them go. */
function setup() {
    const asked = [];
    const chat = createConversation({
        fetch: (params) => new Promise((resolve, reject) => { asked.push({ params, answer: (data) => resolve({ has_more: false, has_newer: false, synced_at: 'T1', ...data }), fail: reject }); }),
        reveal: async (item) => (item.closed ? { ...item, locked: true, document: null } : { ...item, locked: false }),
        viewerId: () => ME,
    });
    const next = async () => {
        while (!asked.length) await Promise.resolve();

        return asked.shift();
    };

    return { chat, asked, next };
}

async function opened(data) {
    const parts = setup();
    const done = parts.chat.show();
    (await parts.next()).answer(data);
    await done;

    return parts;
}

test('older and newer pages join without gaps or doubles', async () => {
    const { chat, next } = await opened({ messages: range(50, 60), has_more: true, has_newer: true });
    let done = chat.roots.older();
    chat.roots.older();
    let request = await next();
    assert.equal(request.params.before, 50);
    request.answer({ messages: range(40, 50), has_more: true });
    await done;
    assert.deepEqual(ids(chat.roots), range(40, 60).map((item) => item.id));

    // Reading old messages: a new one is not put under them. It comes when that part is loaded.
    chat.receive({ message: message(90) });
    assert.equal(ids(chat.roots).at(-1), 60);
    done = chat.roots.newer();
    request = await next();
    chat.receive({ message: message(91) });
    request.answer({ messages: range(61, 90), has_newer: false });
    await done;
    assert.deepEqual(ids(chat.roots).slice(-3), [89, 90, 91]);
});

test('a change to a message that is not loaded does not show up as the newest', async () => {
    const { chat } = await opened({ messages: range(50, 60), has_more: true });
    chat.receive({ event: 'message.updated', message: message(12) });
    assert.equal(ids(chat.roots).includes(12), false);
});

test('a message that was saved late takes its own place', async () => {
    const { chat } = await opened({ messages: [message(1), message(3)] });
    chat.receive({ message: message(5) });
    chat.receive({ message: message(4) });
    assert.deepEqual(ids(chat.roots), [1, 3, 4, 5]);
});

test('a message that comes live while the page loads is kept', async () => {
    const { chat, next } = setup();
    const done = chat.show();
    const request = await next();
    chat.receive({ message: message(4) });
    request.answer({ messages: range(1, 3) });
    await done;
    assert.deepEqual(ids(chat.roots), [1, 2, 3, 4]);
});

test('catching up brings what was missed, also around my own message', async () => {
    const { chat, next } = await opened({ messages: range(1, 3) });
    // Mine was saved after one from a teammate that never came live.
    chat.receive({ message: message(5, { user: { id: ME } }) }, { own: true });
    const done = chat.sync();
    const request = await next();
    assert.equal(request.params.since, 'T1');
    request.answer({ messages: [message(2, { deleted: true }), message(4), message(5, { user: { id: ME } })], synced_at: 'T2' });
    assert.deepEqual((await done).map((item) => item.id), [4]);
    assert.deepEqual(ids(chat.roots), [1, 2, 3, 4, 5]);
    assert.equal(chat.roots.find(2).document, null);

    chat.sync();
    assert.equal((await next()).params.since, 'T2');
});

test('an empty conversation hears its first message without a live line', async () => {
    const { chat, next } = await opened({ messages: [] });
    const done = chat.sync();
    (await next()).answer({ messages: [message(1)] });
    await done;
    assert.deepEqual(ids(chat.roots), [1]);
});

test('too many changes load the conversation again', async () => {
    const { chat, next } = await opened({ messages: range(1, 3) });
    const done = chat.sync();
    (await next()).answer({ messages: [], reset: true });
    const again = await next();
    assert.equal(again.params.since, undefined);
    again.answer({ messages: range(400, 410), has_more: true });
    await done;
    assert.equal(ids(chat.roots)[0], 400);
});

test('a reload that fails after too many changes is asked for again', async () => {
    const { chat, next } = await opened({ messages: range(1, 3) });
    const done = chat.sync();
    (await next()).answer({ messages: [], reset: true, synced_at: 'T9' });
    (await next()).fail(new Error('offline'));
    await assert.rejects(done);
    chat.sync();
    assert.equal((await next()).params.since, 'T1');
});

test('a slow answer for one thread does not fill the next', async () => {
    const { chat, next } = await opened({ messages: range(1, 3) });
    const first = chat.openThread(chat.roots.find(1));
    const slow = await next();
    const second = chat.openThread(chat.roots.find(2));
    (await next()).answer({ messages: [message(20, { parent_id: 2 })] });
    await second;
    slow.answer({ messages: [message(10, { parent_id: 1 })] });
    await first;
    assert.deepEqual(ids(chat.state.thread.timeline), [20]);

    chat.receive({ message: message(21, { parent_id: 2 }), parent: { id: 2, reply_count: 2, last_reply_at: 'x' } });
    chat.receive({ message: message(22, { parent_id: 1 }), parent: { id: 1, reply_count: 2, last_reply_at: 'x' } });
    assert.deepEqual(ids(chat.state.thread.timeline), [20, 21]);
    assert.equal(chat.roots.find(1).reply_count, 2);
    assert.equal(chat.state.thread.parent.reply_count, 2);
});

test('jumping elsewhere drops the page that was on its way', async () => {
    const { chat, next } = await opened({ messages: range(50, 60), has_more: true });
    const page = chat.roots.older();
    const slow = await next();
    const jump = chat.show({ focus: 'v1.5' });
    (await next()).answer({ messages: range(1, 10), has_newer: true });
    await jump;
    slow.answer({ messages: range(40, 49) });
    await page;
    assert.deepEqual(ids(chat.roots), range(1, 10).map((item) => item.id));
    assert.equal(chat.roots.state.loadingOlder, false);
});

test('a page that fails can be asked for again', async () => {
    const { chat, next } = await opened({ messages: range(5, 6), has_more: true });
    const page = chat.roots.older();
    (await next()).fail(new Error('offline'));
    await page;
    assert.equal(chat.roots.state.olderFailed, true);
    assert.equal(chat.roots.state.loadingOlder, false);
});

test('my own reactions stay mine whoever changed the message', async () => {
    const { chat } = await opened({ messages: [message(1, { reactions: [{ emoji: '👍', count: 1, mine: true }] })] });
    chat.receive({ event: 'message.updated', message: message(1, { sealed: 'new', text: 'edited', reactions: [{ emoji: '👍', count: 1, mine: false }] }) });
    assert.equal(chat.roots.find(1).reactions[0].mine, true);
    assert.equal(chat.roots.find(1).text, 'edited');
    chat.receive({ event: 'message.reacted', actor_id: ME, message: message(1, { sealed: 'new', reactions: [] }) });
    assert.deepEqual(chat.roots.find(1).reactions, []);
});

test('an edit this device cannot open does not show the old words', async () => {
    const { chat } = await opened({ messages: [message(1)] });
    chat.receive({ message: message(1, { sealed: 'new', document: null, text: '', locked: true }) });
    assert.equal(chat.roots.find(1).text, '');
    assert.equal(chat.roots.find(1).locked, true);
});

test('losing access empties the conversation', async () => {
    const { chat, next } = await opened({ messages: range(1, 3) });
    const done = chat.sync();
    (await next()).fail(Object.assign(new Error('no'), { response: { status: 403 } }));
    await assert.rejects(done);
    assert.deepEqual(ids(chat.roots), []);
    assert.equal(chat.roots.state.failed, true);
});

test('coming back shows where reading stopped', async () => {
    const { chat } = await opened({ messages: range(1, 3), first_unread_id: 2 });
    assert.equal(chat.state.firstUnreadId, 2);
    assert.equal(chat.markRead(), true);
    assert.equal(chat.markRead(), false);
    chat.reopen();
    assert.equal(chat.state.firstUnreadId, null);
    chat.receive({ message: message(4, { user: { id: ME } }) }, { own: true });
    chat.receive({ message: message(5) });
    chat.reopen();
    assert.equal(chat.state.firstUnreadId, 5);
});

test('receipts follow the server and what is told live', async () => {
    const at = (id) => ({ seen: [{ user_id: 2, message_id: id }], hidden: [] });
    const { chat, next } = await opened({ messages: range(1, 3), receipts: at(1) });
    const done = chat.sync();
    chat.receiveRead({ user_id: 2, message_id: 3 });
    // Written before the live one.
    (await next()).answer({ messages: [], receipts: at(2) });
    await done;
    assert.equal(chat.state.receipts.seen[0].message_id, 3);

    assert.equal(chat.readTo(), 0);
    chat.markRead();
    assert.equal(chat.readTo(), 3);
});

test('messages open once their key is here, and none that came meanwhile is lost', async () => {
    const { chat } = await opened({ messages: [message(1, { closed: true }), message(2)] });
    assert.equal(chat.locked(), true);
    chat.roots.state.items[0].closed = false;
    const done = chat.unlock();
    chat.receive({ message: message(3) });
    await done;
    assert.equal(chat.locked(), false);
    assert.deepEqual(ids(chat.roots), [1, 2, 3]);
});

test('a vote told live keeps what this person chose', async () => {
    const poll = (votes, mine, extra = {}) => ({ results_shown: true, voters: votes, options: [{ key: 'a', votes, mine }], ...extra });
    const { chat } = await opened({ messages: [message(1, { poll: poll(1, true) })] });

    chat.receive({ event: 'poll.changed', message: message(1, { poll: poll(2, null) }) });
    assert.deepEqual(chat.find(1).poll.options, [{ key: 'a', votes: 2, mine: true, text: undefined }]);

    // Their own answer is taken as it is, also when it takes the vote back.
    chat.receive({ message: message(1, { poll: poll(1, false) }) }, { own: true });
    assert.equal(chat.find(1).poll.options[0].mine, false);
    chat.receive({ event: 'message.updated', message: message(1, { deleted: true, poll: null }) });
    assert.equal(chat.find(1).poll, null);
});

test('a period is read to its beginning and leaves the screen as it is', async () => {
    const { chat, asked, next } = await opened({ messages: range(50, 60), has_more: true });
    const done = chat.period({ from: 'A', to: 'B' });
    let request = await next();
    assert.deepEqual(request.params, { from: 'A', to: 'B', peek: 1 });
    request.answer({ messages: range(20, 29), has_more: true });
    request = await next();
    assert.deepEqual(request.params, { from: 'A', to: 'B', peek: 1, before: 20 });
    request.answer({ messages: range(15, 19) });
    const { messages, more } = await done;
    assert.deepEqual([messages.map((item) => item.id), more], [range(15, 29).map((item) => item.id), false]);
    assert.deepEqual(ids(chat.roots), range(50, 60).map((item) => item.id));

    const enough = chat.period({ from_id: 1 }, { most: 5 });
    (await next()).answer({ messages: range(30, 36), has_more: true });
    assert.equal((await enough).more, true);

    let gone = false;
    const left = chat.period({ from_id: 1 }, { stopped: () => gone });
    gone = true;
    (await next()).answer({ messages: range(30, 36), has_more: true });
    await left;
    assert.equal(asked.length, 0);
});
