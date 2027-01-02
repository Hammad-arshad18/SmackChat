import assert from 'node:assert/strict';
import test from 'node:test';
import { canForward, forwardOf, forwardTargets, makeForward, noteBlocks, originalOf, placeOf, withNote } from './forward.js';

const words = (text) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] });
const general = { id: 1, slug: 'general', type: 'public', label: 'general' };
const secret = { id: 2, slug: 'board', type: 'private', label: 'board' };
const message = { id: 7, ref: 'v1.seven', parent_ref: null, created_at: '2027-01-02T08:00:00Z', user: { id: 3, name: 'Grace' }, document: words('The plan is ready') };

test('a forward says who wrote it, where and when, and keeps the words', () => {
    const forward = forwardOf(makeForward({ message, channel: general, note: 'Have a look' }));

    assert.deepEqual(forward.user, { id: 3, name: 'Grace' });
    assert.equal(forward.at, message.created_at);
    assert.equal(forward.channel.name, 'general');
    assert.deepEqual(forward.note, words('Have a look'));
    assert.deepEqual(forward.body, message.document);
});

test('an app that does not know forwards still shows whose words they are', () => {
    const { content } = makeForward({ message, channel: general });

    assert.equal(content.length, 1);
    assert.equal(content[0].type, 'blockquote');
    assert.equal(content[0].content[0].content[0].text, 'Forwarded from Grace');
});

test('a closed conversation is not named to the people who get the forward', () => {
    const document = makeForward({ message, channel: secret });
    assert.doesNotMatch(JSON.stringify(document), /board/);

    const forward = forwardOf(document);
    assert.equal(placeOf(forward, [general]), 'a private channel');
    assert.equal(originalOf(forward, [general]), null);
    assert.equal(placeOf(forward, [general, secret]), '#board');
    assert.deepEqual(originalOf(forward, [secret]), { slug: 'board', query: { m: 'v1.seven' } });
});

test('a reply leads back into its thread', () => {
    const forward = forwardOf(makeForward({ message: { ...message, parent_ref: 'v1.parent' }, channel: general }));
    assert.deepEqual(originalOf(forward, [general]).query, { m: 'v1.parent', reply: 'v1.seven' });
});

test('passed on again without a word it is still of the first writer, with a word it is a new message', () => {
    const first = makeForward({ message, channel: secret });
    const again = forwardOf(makeForward({ message: { ...message, user: { id: 4, name: 'Lin' }, document: first }, channel: general, note: 'Look' }));
    assert.equal(again.user.name, 'Grace');
    assert.deepEqual(again.body, message.document);
    assert.deepEqual(again.note, words('Look'));

    const noted = makeForward({ message, channel: general, note: 'Mine' });
    const wrapped = forwardOf(makeForward({ message: { ...message, user: { id: 4, name: 'Lin' }, document: noted }, channel: general }));
    assert.equal(wrapped.user.name, 'Lin');
    assert.match(JSON.stringify(wrapped.body), /Mine.*Forwarded from Grace.*The plan is ready/);
});

test('a message of files alone has no words in its card', () => {
    const forward = forwardOf(makeForward({ message: { ...message, document: { type: 'doc', content: [{ type: 'paragraph' }] } }, channel: general }));
    assert.equal(forward.body, null);
});

test('a poll is passed on as what it asked', () => {
    const poll = { ...message, document: { ...words('x'), poll: { question: 'Lunch?', options: [{ key: 'a', text: 'Pizza' }] } }, poll: { voters: 4, options: [{ key: 'a', votes: 4 }] } };
    const body = JSON.stringify(forwardOf(makeForward({ message: poll, channel: general })).body);
    assert.match(body, /Lunch\?.*Pizza/);
    assert.doesNotMatch(body, /votes|voters/);
});

test('the words above a forward can change, what was forwarded cannot', () => {
    const document = makeForward({ message, channel: general, note: 'Old' });
    const changed = forwardOf(withNote(document, words('New')));
    assert.deepEqual(changed.note, words('New'));
    assert.deepEqual(changed.body, message.document);
    assert.equal(forwardOf(withNote(document, { type: 'doc', content: [{ type: 'paragraph' }] })).note, null);
});

test('what another app sent as a forward is not trusted', () => {
    assert.equal(forwardOf(null), null);
    assert.equal(forwardOf(message.document), null);
    assert.equal(forwardOf({ ...words('x'), forwarded: { user: { name: 'Grace' } } }), null);
    const odd = forwardOf({ forwarded: { user: 5, at: 'soon', channel: null, message: 12 }, content: [{ type: 'blockquote', content: [] }] });
    assert.deepEqual([odd.user, odd.at, odd.message, odd.channel], [{ id: null, name: 'Someone' }, null, null, { id: null, type: '', name: null }]);
});

test('a note keeps its lines and its links', () => {
    const [first, second] = noteBlocks('See https://example.com/a.\nThanks\n\nBye');
    assert.equal(first.content[1].text, 'https://example.com/a');
    assert.equal(first.content[1].marks[0].attrs.href, 'https://example.com/a');
    assert.equal(first.content[3].type, 'hardBreak');
    assert.equal(second.content[0].text, 'Bye');
    assert.deepEqual(noteBlocks('  \n\n '), []);
});

test('a deleted message, or one without its key, is not forwarded', () => {
    assert.equal(canForward(message), true);
    assert.equal(canForward({ ...message, deleted: true }), false);
    assert.equal(canForward({ ...message, document: null }), false);
});

test('targets are where the person can send, the last used first, then colleagues without a conversation', () => {
    const members = [{ id: 1, name: 'Me' }, { id: 3, name: 'Grace' }, { id: 4, name: 'Lin' }];
    const channels = [
        { ...general, last_at: '2027-01-01' },
        { ...secret, can_post: false, last_at: '2027-01-02' },
        { id: 5, type: 'dm', label: 'Grace', people: [{ id: 3 }], last_at: '2027-01-02' },
        { id: 6, type: 'dm', label: 'Gone', people: [{ id: 9 }], last_at: '2027-01-02' },
    ];
    assert.deepEqual(forwardTargets(channels, members, 1).map((target) => target.key), ['person-3', 'channel-1', 'person-4']);
    // A failed forward keeps its choice, also when the conversation was made meanwhile.
    assert.equal(forwardTargets([{ id: 8, type: 'dm', label: 'Lin', people: [{ id: 4 }] }], members, 1)[0].key, 'person-4');
});
