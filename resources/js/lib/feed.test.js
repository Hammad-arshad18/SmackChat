import assert from 'node:assert/strict';
import test from 'node:test';
import { applyReaction, documentKind, documentText, feedDigest, feedPollWait, fitWithin, frameRatio, gridLayout, inDays, insertMention, isLong, isShort, mentionQuery, mentionsIn, mergeFeed, POST_AI_ACTIONS, postBlock, postTitle, reactedBy, refreshDelay, scheduleChoices, scheduleLabel, textParts, textToDocument, toLocalField, withOlder, withPost } from './feed.js';

const post = (id, more = {}) => ({ id, pinned_at: null, ...more });
const ids = (posts) => posts.map((item) => item.id);

test('a changed post is replaced where it stands and a removed one is dropped', () => {
    const page = [post(9), post(8), post(7)];
    const { posts, fresh } = mergeFeed(page, { changed: [post(8, { text: 'edited' })], removed: [7] });

    assert.deepEqual(ids(posts), [9, 8]);
    assert.equal(posts[1].text, 'edited');
    assert.deepEqual(fresh, []);
});

test('a newer post is held back, and an older one waits for its page', () => {
    const page = [post(9), post(8)];
    const { posts, fresh } = mergeFeed(page, { changed: [post(11), post(10), post(3)] });

    assert.deepEqual(ids(posts), [9, 8]);
    assert.deepEqual(ids(fresh), [11, 10]);
    // With every post on the page, an older one that changed has a place. A newer one is still held back.
    const whole = mergeFeed(page, { changed: [post(3), post(12)] }, true);
    assert.deepEqual(ids(whole.posts), [9, 8, 3]);
    assert.deepEqual(ids(whole.fresh), [12]);
});

test('a pinned post stands first and goes back to its place when it is unpinned', () => {
    const page = [post(9), post(8), post(7)];
    const pinned = mergeFeed(page, { changed: [post(7, { pinned_at: '2026-12-28T10:00:00Z' }), post(2, { pinned_at: '2026-12-28T11:00:00Z' })] }).posts;

    assert.deepEqual(ids(pinned), [2, 7, 9, 8]);
    // Unpinned and older than what is loaded: it comes with its own page later.
    assert.deepEqual(ids(mergeFeed(pinned, { changed: [post(7)] }).posts), [2, 9, 8]);
    assert.deepEqual(ids(mergeFeed(pinned, { changed: [post(2)] }).posts), [7, 9, 8]);
    // Within what is loaded, or with all of it loaded, it goes back to its place.
    assert.deepEqual(ids(mergeFeed([post(8, { pinned_at: '2026-12-28T10:00:00Z' }), post(9), post(7)], { changed: [post(8)] }).posts), [9, 8, 7]);
    assert.deepEqual(ids(mergeFeed(pinned, { changed: [post(7)] }, true).posts), [2, 9, 8, 7]);
});

test('a removed post is not shown even when the same answer has it', () => {
    assert.deepEqual(ids(mergeFeed([post(5)], { changed: [post(5), post(6)], removed: [5, 6] }).posts), []);
    assert.deepEqual(mergeFeed([], { changed: [post(4)] }).fresh.length, 1);
});

test('older pages and single posts are added once', () => {
    assert.deepEqual(ids(withOlder([post(9), post(8)], [post(8), post(7)])), [9, 8, 7]);
    assert.deepEqual(ids(withPost([post(9), post(8)], post(10))), [10, 9, 8]);
    assert.equal(withPost([post(9)], post(9, { text: 'x' }))[0].text, 'x');
});

test('a reaction is counted once however often it is tapped', () => {
    let list = applyReaction([], '👍', true, 7);
    assert.deepEqual(list, [{ emoji: '👍', count: 1, mine: true, user_ids: [7] }]);
    assert.deepEqual(applyReaction(list, '👍', true, 7), list);

    list = applyReaction([{ emoji: '👍', count: 2, mine: false, user_ids: [1, 2] }], '👍', true, 7);
    assert.deepEqual(list, [{ emoji: '👍', count: 3, mine: true, user_ids: [1, 2, 7] }]);
    assert.deepEqual(applyReaction(list, '👍', false, 7), [{ emoji: '👍', count: 2, mine: false, user_ids: [1, 2] }]);
    assert.deepEqual(applyReaction([{ emoji: '🎉', count: 1, mine: true, user_ids: [7] }], '🎉', false, 7), []);
    assert.deepEqual(applyReaction([], '🎉', false, 7), []);
});

test('pictures stand together by how many there are', () => {
    assert.deepEqual(gridLayout(1), { kind: 'one', shown: 1, more: 0 });
    assert.deepEqual(gridLayout(3), { kind: 'three', shown: 3, more: 0 });
    assert.deepEqual(gridLayout(9), { kind: 'four', shown: 4, more: 5 });
    assert.equal(gridLayout(0).kind, 'none');
    assert.equal(frameRatio(4000, 500), 16 / 9);
    assert.equal(frameRatio(500, 4000), 4 / 5);
    assert.equal(frameRatio(0, 0), 4 / 3);
    assert.deepEqual(fitWithin(4000, 3000, 2000), { width: 2000, height: 1500 });
    assert.deepEqual(fitWithin(300, 200, 2000), { width: 300, height: 200 });
});

test('a caption names people by their whole name', () => {
    const people = [{ id: 1, name: 'Ann' }, { id: 2, name: 'Ann Lee' }];

    assert.deepEqual(textParts('Thanks @Ann Lee and @Ann!', people), [
        { text: 'Thanks ' }, { text: '@Ann Lee', mention: 2 }, { text: ' and ' }, { text: '@Ann', mention: 1 }, { text: '!' },
    ]);
    assert.deepEqual(textParts('mail me @ home', people), [{ text: 'mail me @ home' }]);
    assert.deepEqual(textParts('', people), []);
    assert.deepEqual(textParts('<b>bold</b>', []), [{ text: '<b>bold</b>' }]);
});

test('a name is offered while it is being typed after an at sign', () => {
    assert.deepEqual(mentionQuery('Hi @Gra', 7), { from: 3, query: 'Gra' });
    assert.deepEqual(mentionQuery('@', 1), { from: 0, query: '' });
    assert.equal(mentionQuery('mail@home', 9), null);
    assert.equal(mentionQuery('Hi @Grace\nnext', 14), null);
    assert.equal(mentionQuery('no sign here', 5), null);
    assert.deepEqual(insertMention('Hi @Gra there', 7, 3, 'Grace Hopper'), { text: 'Hi @Grace Hopper  there', caret: 17 });

    const picked = [{ id: 1, name: 'Ann' }, { id: 1, name: 'Ann' }, { id: 2, name: 'Bo' }];
    assert.deepEqual(mentionsIn('Hello @Ann', picked), [{ id: 1, name: 'Ann' }]);
});

test('open pages do not all ask at once', () => {
    // Longer than the second in which the server says a burst once.
    assert.equal(refreshDelay(5, 0), 1200);
    assert.equal(refreshDelay(5, 1), 2000);
    assert.equal(refreshDelay(100, 1), 5200);
    assert.equal(refreshDelay(5000, 1), 11200);
    assert.equal(refreshDelay(undefined, 1), 11200);
});

test('an open feed looks often only while nothing arrives live', () => {
    assert.equal(feedPollWait(true, false), 120000);
    assert.equal(feedPollWait(false, false), 10000);
    assert.equal(feedPollWait(true, true), null);
    assert.equal(feedPollWait(false, true), null);
});

test('a post is words, files, or both, and is sent once every file is uploaded', () => {
    assert.equal(postBlock([], 10), 'Write something, or add a picture or a document.');
    assert.equal(postBlock([], 10, true), '');
    assert.equal(postBlock([{ status: 'uploading' }], 10, true), 'Wait for the files to finish uploading.');
    assert.equal(postBlock([{ status: 'failed' }, { status: 'done' }], 10), 'Remove the file that failed, or try it again.');
    assert.equal(postBlock([{ status: 'done' }, { status: 'done' }], 1), 'A post takes 1 files at most.');
    assert.equal(postBlock([{ status: 'done' }], 10), '');
});

test('what an AI wrote becomes a document, and a document becomes text again', () => {
    const people = [{ id: 7, name: 'Lin Chen' }, { id: 8, name: 'Lin' }];
    const text = '## Welcome\n\nPlease greet @Lin Chen, our **new designer**.\nShe starts Monday.\n\n- Desk by the window\n- Lunch at one\n\n1. Say hello\n2. Show her around';
    const document = textToDocument(text, people);

    assert.deepEqual(document.content.map((node) => node.type), ['heading', 'paragraph', 'bulletList', 'orderedList']);
    assert.deepEqual(document.content[0], { type: 'heading', attrs: { level: 2 }, content: [{ type: 'text', text: 'Welcome' }] });
    assert.deepEqual(document.content[1].content, [
        { type: 'text', text: 'Please greet ' },
        { type: 'mention', attrs: { id: '7', label: 'Lin Chen' } },
        { type: 'text', text: ', our ' },
        { type: 'text', text: 'new designer', marks: [{ type: 'bold' }] },
        { type: 'text', text: '.' },
        { type: 'hardBreak' },
        { type: 'text', text: 'She starts Monday.' },
    ]);
    assert.equal(document.content[2].content.length, 2);
    assert.equal(documentText(document), text);

    // Nothing in it is taken for more than words.
    assert.deepEqual(textToDocument('<img src=x onerror=alert(1)>').content, [{ type: 'paragraph', content: [{ type: 'text', text: '<img src=x onerror=alert(1)>' }] }]);
    assert.deepEqual(textToDocument('').content, [{ type: 'paragraph' }]);
    assert.equal(documentText(null), '');
    assert.deepEqual(POST_AI_ACTIONS.map((action) => action.value), ['improve', 'shorter', 'formal', 'friendly', 'spelling']);
});

test('a document is known by its kind', () => {
    assert.equal(documentKind('docx').tone, 'word');
    assert.equal(documentKind('pptx').label, 'PowerPoint');
    assert.deepEqual(documentKind('rtf'), { label: 'RTF', tone: 'text', icon: 'pi pi-file' });
});

test('the side of the page has the newest pictures and documents and who posted most', () => {
    const image = (ref) => ({ ref, kind: 'image' });
    const paper = (ref) => ({ ref, kind: 'file' });
    const ann = { id: 1, name: 'Ann' };
    const bo = { id: 2, name: 'Bo' };
    const digest = feedDigest([
        { id: 1, author: ann, files: [image('a'), paper('p')] },
        { id: 3, author: bo, files: [image('c')] },
        { id: 2, author: ann, files: [image('b')] },
        { id: 4, author: { id: null, name: 'Gone' }, files: [paper('q')] },
    ], { pictures: 2 });

    assert.deepEqual(digest.pictures.map((item) => item.file.ref), ['c', 'b']);
    assert.deepEqual(digest.documents.map((item) => item.file.ref), ['q', 'p']);
    assert.deepEqual(digest.people.map((item) => [item.person.name, item.posts]), [['Ann', 2], ['Bo', 1]]);
});

test('the usual times to schedule a post are still to come and Monday is not said twice', () => {
    // A Tuesday, 14:07.
    const tuesday = scheduleChoices(new Date(2026, 11, 29, 14, 7));
    assert.deepEqual(tuesday.map((choice) => [choice.label, toLocalField(choice.at)]), [
        ['In an hour', '2026-12-29T15:15'],
        ['Tomorrow morning', '2026-12-30T09:00'],
        ['Monday morning', '2027-01-04T09:00'],
    ]);
    // A Sunday: tomorrow is that Monday. And the hour that follows 23:50 is on the next day.
    const sunday = scheduleChoices(new Date(2027, 0, 3, 23, 50));
    assert.deepEqual(sunday.map((choice) => [choice.label, toLocalField(choice.at)]), [['In an hour', '2027-01-04T01:00'], ['Tomorrow morning', '2027-01-04T09:00']]);
    // A Monday offers the one after it.
    assert.equal(toLocalField(scheduleChoices(new Date(2027, 0, 4, 8, 0)).at(-1).at), '2027-01-11T09:00');
});

test('when a post goes out is said by the day', () => {
    const now = new Date(2026, 11, 29, 14, 7);
    assert.match(scheduleLabel(new Date(2026, 11, 29, 18, 30), now), /^Today at /);
    assert.match(scheduleLabel(new Date(2026, 11, 30, 0, 5).toISOString(), now), /^Tomorrow at /);
    assert.match(scheduleLabel(new Date(2026, 11, 31, 9, 0), now), /31.* at /);
    // Another year is named.
    assert.match(scheduleLabel(new Date(2027, 0, 4, 9, 0), now), /2027.* at /);
    assert.doesNotMatch(scheduleLabel(new Date(2026, 11, 31, 9, 0), now), /2026/);
});

test('posts stand in the days they were made on', () => {
    const made = (id, day) => ({ id, day });
    const days = inDays([made(5, '2026-12-31'), made(4, '2026-12-31'), made(3, '2026-12-29')], (post) => post.day);

    assert.deepEqual(days.map((day) => [day.date, day.posts.map((post) => post.id)]), [['2026-12-31', [5, 4]], ['2026-12-29', [3]]]);
    assert.deepEqual(inDays([], () => ''), []);
});

test('something short that was only said is set larger', () => {
    const said = (text, with_ = {}) => ({ text, files: [], document: { content: [{ type: 'paragraph' }] }, ...with_ });

    assert.equal(isShort(said('The office closes at three.')), true);
    assert.equal(isShort(said('x'.repeat(181))), false);
    assert.equal(isShort(said('With a picture', { files: [{}] })), false);
    assert.equal(isShort(said('A list', { document: { content: [{ type: 'bulletList' }] } })), false);
    assert.equal(isShort({ text: '', files: [], document: null }), false);
    assert.equal(isLong(said('x'.repeat(901))), true);
    assert.equal(isLong(said('short')), false);
});

test('a pinned post is called by how it begins', () => {
    assert.equal(postTitle({ text: '\nTravel policy for 2027\nWhat changes', files: [] }), 'Travel policy for 2027');
    assert.equal(postTitle({ text: 'one two three four five', files: [] }, 12), 'one two…');
    assert.equal(postTitle({ text: null, files: [{ name: 'Plan.pdf' }] }), 'Plan.pdf');
});

test('who reacted twice is one person', () => {
    assert.deepEqual(reactedBy([{ user_ids: [1, 2] }, { user_ids: [2, 3] }]), [1, 2, 3]);
});
