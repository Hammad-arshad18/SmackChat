import assert from 'node:assert/strict';
import test from 'node:test';
import { mergeReceipts, moveReceipt, readersOf, receiptLabels } from './receipts.js';

const ME = 1;
const mine = (id, extra = {}) => ({ id, user: { id: ME }, ...extra });
const theirs = (id) => ({ id, user: { id: 2 } });
const places = (seen, hidden = []) => ({ seen: Object.entries(seen).map(([id, at]) => ({ user_id: Number(id), message_id: at })), hidden });

test('a direct message says Sent, then Seen', () => {
    const messages = [mine(1), mine(2), mine(3)];
    assert.deepEqual(receiptLabels(places({ 2: null }), messages, ME, true), { 3: 'Sent' });
    assert.deepEqual(receiptLabels(places({ 2: 2 }), messages, ME, true), { 2: 'Seen', 3: 'Sent' });
    assert.deepEqual(receiptLabels(places({ 2: 3 }), messages, ME, true), { 3: 'Seen' });
});

test('an answered message does not say Sent', () => {
    assert.deepEqual(receiptLabels(places({ 2: null }), [mine(1), theirs(2)], ME, true), {});
});

test('a channel counts who saw the newest message', () => {
    const messages = [mine(5), theirs(6), mine(7, { deleted: true })];
    assert.deepEqual(receiptLabels(places({ 2: 5, 3: 9, 4: 4 }), messages, ME, false), { 5: 'Seen by 2' });
    assert.deepEqual(receiptLabels(places({ 2: 5, 3: 9 }), messages, ME, false), { 5: 'Seen by everyone' });
    // Someone who does not share may not have seen it.
    assert.deepEqual(receiptLabels(places({ 2: 5, 3: 9 }, [4]), messages, ME, false), { 5: 'Seen by 2' });
});

test('nothing is said when either side does not share', () => {
    assert.deepEqual(receiptLabels(null, [mine(1)], ME, true), {});
    assert.deepEqual(receiptLabels(places({}, [2]), [mine(1)], ME, true), {});
});

test('the people around a message', () => {
    assert.deepEqual(readersOf(places({ 2: 5, 3: null }, [4]), 5), { seen: [2], waiting: [3], hidden: [4] });
    assert.deepEqual(readersOf(null, 5), { seen: [], waiting: [], hidden: [] });
});

test('a place never goes back, and only known people have one', () => {
    let receipts = moveReceipt(places({ 2: 3 }), { user_id: 2, message_id: 8 });
    receipts = mergeReceipts(receipts, places({ 2: 4 }));
    assert.equal(receipts.seen[0].message_id, 8);
    assert.equal(moveReceipt(receipts, { user_id: 9, message_id: 9 }), receipts);
    assert.equal(moveReceipt(null, { user_id: 2, message_id: 9 }), null);
    // Turned off since.
    assert.deepEqual(mergeReceipts(receipts, places({}, [2])), { seen: [], hidden: [2] });
});
