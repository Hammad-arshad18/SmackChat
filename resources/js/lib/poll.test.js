import assert from 'node:assert/strict';
import test from 'node:test';
import { createPoll, retryWait, spread } from './poll.js';

const settle = async () => { for (let i = 0; i < 5; i += 1) await Promise.resolve(); };

async function countPasses(t, run, wait, minutes) {
    t.mock.timers.enable({ apis: ['setTimeout', 'Date'] });
    t.mock.method(Math, 'random', () => 0);
    let passes = 0;
    const poll = createPoll(async () => { passes += 1; await run(passes); }, wait);
    poll.start();
    for (let second = 0; second < minutes * 60; second += 1) {
        t.mock.timers.tick(1000);
        await settle();
    }
    poll.stop();

    return passes;
}

test('a failing server is asked less and less, not more', async (t) => {
    const passes = await countPasses(t, async () => { throw new Error('500'); }, () => 1000, 10);
    assert.ok(passes <= 9, `${passes} tries in ten minutes`);
});

test('it goes back to its own pace once the server answers', async (t) => {
    const passes = await countPasses(t, async (pass) => { if (pass <= 2) throw new Error('500'); }, () => 10000, 5);
    assert.ok(passes >= 27, `${passes} passes in five minutes`);
});

test('it keeps its pace when all is well', async (t) => {
    assert.equal(await countPasses(t, async () => {}, () => 60000, 10), 10);
});

test('a null wait asks nothing', async (t) => {
    assert.equal(await countPasses(t, async () => {}, () => null, 10), 0);
});

test('one slow answer never stacks up requests', async (t) => {
    assert.equal(await countPasses(t, () => new Promise(() => {}), () => 1000, 5), 1);
});

test('the wait doubles, has a ceiling, and obeys Retry-After', () => {
    assert.deepEqual([1, 2, 3].map((failures) => retryWait(failures)), [5000, 10000, 20000]);
    assert.equal(retryWait(40), 300000);
    assert.equal(retryWait(1, { response: { headers: { 'retry-after': '60' } } }), 60000);
    assert.equal(retryWait(1, { response: { headers: { 'retry-after': 'soon' } } }), 5000);
});

test('people are spread out, never early', () => {
    assert.equal(spread(1000, () => 0), 1000);
    assert.equal(spread(1000, () => 1), 1200);
});
