import assert from 'node:assert/strict';
import test from 'node:test';
import { readJsonLines } from './jsonLines.js';

const stream = (bytes, size) => new ReadableStream({
    start(controller) {
        for (let at = 0; at < bytes.length; at += size) controller.enqueue(bytes.slice(at, at + size));
        controller.close();
    },
});

test('lines arrive whole, however the network cuts them', async () => {
    const events = [{ type: 'text', text: 'Zoë 👋' }, { type: 'text', text: 'a\nb' }, { type: 'done' }];
    const bytes = new TextEncoder().encode(events.map((event) => JSON.stringify(event)).join('\n'));

    for (const size of [1, 3, 7, 1000]) {
        const seen = [];
        await readJsonLines(stream(bytes, size), (event) => seen.push(event));
        assert.deepEqual(seen, events);
    }
});
