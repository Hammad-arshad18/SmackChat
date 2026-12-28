import assert from 'node:assert/strict';
import test from 'node:test';
import { ballotOf, hasDoubles, keepMine, leaders, makeOption, makePoll, optionText, press, share, withChoice } from './ballot.js';

const counted = (votes, extra = {}) => ({
    max_choices: 1,
    voters: 3,
    results_shown: true,
    options: Object.entries(votes).map(([key, count]) => ({ key, votes: count, mine: false })),
    ...extra,
});

test('a new poll tells the server nothing of what it asks', () => {
    let next = 0;
    const { document, poll } = makePoll({ question: ' Lunch? ', options: ['Pizza', '', 'pizza ', 'Sushi'], maxChoices: 1 }, () => `key-${++next}`);

    assert.deepEqual(poll.options, ['key-1', 'key-2']);
    assert.doesNotMatch(JSON.stringify(poll), /Lunch|Pizza|Sushi/i);
    assert.deepEqual(document.poll, { question: 'Lunch?', options: [{ key: 'key-1', text: 'Pizza' }, { key: 'key-2', text: 'Sushi' }] });
    // For an app that does not know polls.
    assert.equal(document.content[0].content[0].text, 'Lunch?');
    assert.equal(document.content[1].content.length, 2);
});

test('a limit that limits nothing is no limit, unless options can still come', () => {
    const settings = { question: 'Q', options: ['a', 'b', 'c'], maxChoices: 3 };
    assert.equal(makePoll(settings).poll.max_choices, 0);
    assert.equal(makePoll({ ...settings, allowAdd: true }).poll.max_choices, 3);
    assert.equal(makePoll({ ...settings, maxChoices: 1 }).poll.max_choices, 1);
});

test('options that say the same are noticed', () => {
    assert.equal(hasDoubles(['Yes', 'No', '', '']), false);
    assert.equal(hasDoubles(['Yes', 'No', ' yes']), true);
});

test('a card joins the texts with the count', () => {
    const message = {
        document: { poll: { question: 'Q', options: [{ key: 'a', text: 'A' }] } },
        poll: { voters: 1, options: [{ key: 'a', votes: 1 }, { key: 'b', votes: 0, text: 'Added' }, { key: 'c', votes: 0 }] },
    };
    assert.deepEqual(ballotOf(message).options.map((option) => option.text), ['A', 'Added', '']);
    assert.equal(ballotOf({ document: { type: 'doc' }, poll: message.poll }), null);
    assert.equal(ballotOf({ document: message.document, poll: null }), null);
});

test('an added option is only read under its own key', () => {
    const { key, document } = makeOption(' Tacos ', 'k1');
    assert.equal(optionText(document, key), 'Tacos');
    assert.equal(optionText(document, 'k2'), null);
});

test('pressing an option', () => {
    assert.deepEqual(press(['a'], 'b', 1), ['b']);
    assert.deepEqual(press(['a'], 'a', 1), []);
    assert.deepEqual(press(['a'], 'b', 2), ['a', 'b']);
    assert.equal(press(['a', 'b'], 'c', 2), null);
    assert.deepEqual(press(['a', 'b'], 'c', 0), ['a', 'b', 'c']);
});

test('a choice is counted before the server answers', () => {
    const poll = counted({ a: 2, b: 1 });
    const first = withChoice(poll, ['b']);
    assert.deepEqual([first.voters, first.options.map((option) => option.votes)], [4, [2, 2]]);
    const moved = withChoice(first, ['a']);
    assert.deepEqual([moved.voters, moved.options.map((option) => option.votes)], [4, [3, 1]]);
    assert.equal(withChoice(moved, []).voters, 3);
    assert.equal(withChoice(counted({ a: null }), ['a']).options[0].votes, null);
});

test('shares and the leader', () => {
    assert.equal(share(1, 3), 33);
    assert.equal(share(0, 0), 0);
    assert.deepEqual(leaders(counted({ a: 2, b: 2, c: 1 })), ['a', 'b']);
    assert.deepEqual(leaders(counted({ a: 0, b: 0 })), []);
});

test('a broadcast does not take away what this person chose or may see', () => {
    const known = counted({ a: 2, b: 1 }, { options: [{ key: 'a', votes: 2, mine: true }, { key: 'b', votes: 1, mine: false, text: 'Added' }] });
    const open = keepMine(known, { voters: 4, results_shown: true, options: [{ key: 'a', votes: 2, mine: null }, { key: 'b', votes: 2, mine: null }] });
    assert.deepEqual(open.options, [{ key: 'a', votes: 2, mine: true, text: undefined }, { key: 'b', votes: 2, mine: false, text: 'Added' }]);

    // Results after voting: this person voted, so the count they have stays, all of it.
    const hidden = { voters: 4, results_shown: false, options: [{ key: 'a', votes: null, mine: null }, { key: 'b', votes: null, mine: null }] };
    const kept = keepMine(known, hidden);
    assert.deepEqual([kept.voters, kept.results_shown, kept.options.map((option) => option.votes)], [3, true, [2, 1]]);

    // Someone who did not vote learns only that one more person did.
    const outside = keepMine({ ...known, results_shown: false }, hidden);
    assert.deepEqual([outside.voters, outside.results_shown, outside.options[0].votes], [4, false, null]);
    assert.equal(keepMine(known, null), null);
});
