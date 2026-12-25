import assert from 'node:assert/strict';
import test from 'node:test';
import { createOutbox, refusal } from './outbox.js';

const offline = () => Object.assign(new Error('Network Error'), { request: {} });
const answered = (status, data = { message: 'No.' }) => Object.assign(new Error(String(status)), { request: {}, response: { status, data } });
const item = (id, channelId = 1) => ({ id, channelId });

function setup({ stored = [], answers = {} } = {}) {
    let saved = JSON.stringify(stored);
    const sent = [];
    const refusals = [];
    const box = createOutbox({
        storage: { read: () => JSON.parse(saved), write: (items) => { saved = JSON.stringify(items); } },
        mine: (entry) => entry.slug !== 'other',
        async deliver(entry) {
            sent.push(entry.id);
            await Promise.resolve();
            const problem = answers[entry.id]?.shift();
            if (problem) throw problem;

            return { id: entry.id };
        },
        delivered: async () => {},
        refused: (entry) => refusals.push(entry.id),
    });

    return { box, sent, refusals, saved: () => JSON.parse(saved), save: (items) => { saved = JSON.stringify(items); } };
}

test('messages go out in the order they were written and then leave the list', async () => {
    const { box, sent, saved } = setup();
    box.add(item('a'));
    const done = box.flush();
    box.add(item('b'));
    box.flush();
    await done;
    assert.deepEqual(sent, ['a', 'b']);
    assert.deepEqual(saved(), []);
    assert.equal(box.state.sending, null);
});

test('without a connection everything waits, survives a reload, and goes out later', async () => {
    const first = setup({ answers: { a: [offline()] } });
    first.box.add(item('a'));
    first.box.add(item('b'));
    await assert.rejects(first.box.flush());
    assert.deepEqual(first.sent, ['a']);

    const next = setup({ stored: first.saved() });
    await next.box.flush();
    assert.deepEqual(next.sent, ['a', 'b']);
});

test('a message that may have arrived is known as tried, also after a reload', async () => {
    const { box, saved } = setup({ answers: { a: [offline()] } });
    box.add(item('a'));
    box.add(item('b'));
    await assert.rejects(box.flush());
    assert.deepEqual(saved().map((entry) => Boolean(entry.tried)), [true, false]);
});

test('a refused message says why, and does not hold up the ones after it', async () => {
    const { box, sent, refusals } = setup({ answers: { a: [answered(422, { message: 'Bad.', errors: { sealed: ['Too long.'] } })] } });
    box.add(item('a'));
    box.add(item('b'));
    await box.flush();
    assert.deepEqual(sent, ['a', 'b']);
    assert.deepEqual(refusals, ['a']);
    assert.equal(box.state.items[0].error, 'Too long.');

    await box.flush();
    assert.equal(sent.length, 2);
    box.retry('a');
    await box.flush();
    assert.deepEqual(box.state.items, []);
});

test('a conversation that has to wait holds up only its own messages', async () => {
    const { box, sent } = setup({ answers: { a: [new Error('Still waiting for a key.')] } });
    box.add(item('a', 1));
    box.add(item('b', 1));
    box.add(item('c', 2));
    await assert.rejects(box.flush());
    assert.deepEqual(sent, ['a', 'c']);
    assert.deepEqual(box.state.items.map((entry) => entry.id), ['a', 'b']);
});

test('what was deleted in another tab is not sent, and another workspace waits its turn', async () => {
    const { box, sent, save } = setup();
    box.add(item('a'));
    save([{ ...item('z'), slug: 'other' }]);
    await box.flush();
    assert.deepEqual(sent, []);
    assert.deepEqual(box.state.items.map((entry) => entry.id), ['z']);
});

test('only an answer from SmackChat itself is final', () => {
    assert.equal(refusal(answered(403)), 'No.');
    assert.equal(refusal(answered(403, '<html>captcha</html>')), '');
    assert.equal(refusal(answered(429)), '');
    assert.equal(refusal(answered(500)), '');
    assert.equal(refusal(answered(401)), '');
    assert.equal(refusal(offline()), '');
});
