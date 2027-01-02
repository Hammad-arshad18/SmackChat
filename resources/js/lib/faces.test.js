import assert from 'node:assert/strict';
import { test } from 'node:test';
import { FACES, faceTint, initials } from './faces.js';

test('two words give two letters, one word one', () => {
    assert.equal(initials('Grace Holm'), 'GH');
    assert.equal(initials('  Ana  Maria de la Cruz '), 'AC');
    assert.equal(initials('Ada'), 'A');
    assert.equal(initials(''), '?');
    assert.equal(initials(null), '?');
});

test('a letter that takes two code units stays whole', () => {
    assert.equal(initials('𝒜da Holm'), '𝒜H');
});

test('someone keeps their ground, and it is one of the six', () => {
    for (const key of [1, '7', 1234, 'Ada Lovelace', '', null, undefined]) {
        assert.equal(faceTint(key), faceTint(key));
        assert.ok(faceTint(key) >= 1 && faceTint(key) <= FACES);
    }
    assert.equal(faceTint(3), faceTint('3'));
    assert.notEqual(faceTint(1), faceTint(2));
});
