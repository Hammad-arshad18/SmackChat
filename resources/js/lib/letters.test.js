import assert from 'node:assert/strict';
import test from 'node:test';
import { gapsIn, kindOf, letterDay, piecesOf, withAnswers } from './letters.js';

const places = [{ value: 'last_day', label: 'Last working day' }];

test('gaps have a name, and are asked for once', () => {
    const text = 'Your last day is {last_day}. [What happened] on {last_day}. See [1].';
    assert.deepEqual(gapsIn(text, places).map((gap) => gap.label), ['Last working day', 'What happened']);
    assert.equal(piecesOf(text, places).map((piece) => piece.text ?? piece.key).join(''), text);
});

test('answers take the place of a gap, and an empty one leaves it', () => {
    assert.equal(withAnswers('On {last_day}: [What happened], {last_day}', { '{last_day}': '3 May 2027', '[What happened]': ' ' }), 'On 3 May 2027: [What happened], 3 May 2027');
});

test('a day, a word and a sentence are asked for differently', () => {
    assert.equal(kindOf({ key: '{last_day}', label: 'Last working day' }), 'date');
    assert.equal(kindOf({ key: '[Date it happened]', label: 'Date it happened' }), 'date');
    assert.equal(kindOf({ key: '[What happened]', label: 'What happened' }), 'long');
    assert.equal(kindOf({ key: '{job_title}', label: 'Job title' }), 'short');
    assert.equal(letterDay('2026-12-15'), '15 December 2026');
});
