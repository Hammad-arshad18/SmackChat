import assert from 'node:assert/strict';
import test from 'node:test';
import { appPath, parseInline, parseMarkdown, safeHref } from './markdown.js';

const words = (nodes) => nodes.map((node) => node.text ?? words(node.children)).join('');
const types = (source) => parseMarkdown(source).map((block) => block.type);

test('blocks', () => {
    assert.deepEqual(types('# Title\n\nText\nmore\n\n- one\n- two\n\n```js\nlet a = 1;\n```\n\n> said\n\n---\n\n| A | B |\n| --- | ---: |\n| 1 | 2 |'), ['heading', 'paragraph', 'list', 'code', 'quote', 'rule', 'table']);
    assert.equal(parseMarkdown('Text\nmore')[0].lines.length, 2);
    assert.equal(parseMarkdown('```js\n# not a title')[0].text, '# not a title');
});

test('lists keep their kind, number and nesting', () => {
    const [list] = parseMarkdown('3. three\n   - inside\n4. four\n\n5. five');
    assert.equal(list.ordered, true);
    assert.equal(list.start, 3);
    assert.equal(list.items.length, 3);
    assert.equal(list.items[0].blocks[0].items.length, 1);
    assert.deepEqual(types('- a\n1. b'), ['list', 'list']);
});

test('a table row with too few or too many cells still fits', () => {
    const [table] = parseMarkdown('| A | B |\n|---|---|\n| 1 |\n| 1 | 2 | 3 |');
    assert.deepEqual(table.rows.map((row) => row.length), [2, 2]);
    assert.deepEqual(types('a | b\nplain'), ['paragraph']);
});

test('inline marks', () => {
    assert.deepEqual(parseInline('a **b *c*** `d` ~~e~~').map((node) => node.type), ['text', 'strong', 'text', 'code', 'text', 'del']);
    assert.deepEqual(parseInline('2 * 3 * 4 and snake_case_name').map((node) => node.type), ['text']);
    assert.equal(words(parseInline('`**not bold**`')), '**not bold**');
});

test('links open the web and nothing else', () => {
    assert.equal(parseInline('[site](https://a.test/x)')[0].href, 'https://a.test/x');
    assert.equal(parseInline('[page](https://a.test/A_(b)) end')[0].href, 'https://a.test/A_(b)');
    assert.equal(parseInline('see https://a.test/x.')[1].href, 'https://a.test/x');
    for (const bad of ['javascript:alert(1)', 'data:text/html,x', '//a.test', '/api/me', ' javascript:x', 'JaVaScRiPt:x']) {
        assert.equal(safeHref(bad), null);
        assert.equal(parseInline(`[x](${bad.trim()})`)[0].type, 'text');
    }
});

test('pictures are words and HTML is text', () => {
    assert.deepEqual(parseInline('![secret](https://evil.test/?q=1)'), [{ type: 'text', text: 'secret' }]);
    assert.deepEqual(parseMarkdown('<img src=x onerror=alert(1)>')[0].lines[0], [{ type: 'text', text: '<img src=x onerror=alert(1)>' }]);
});

test('half an answer does not break, nor take long', () => {
    const answer = '# Hi\n\n- **bold** and `code`\n  1. x\n\n| a | b |\n|---|---|\n| [l](https://a.test) | 2 |\n\n```\ncode\n```\n> q';
    for (let length = 0; length <= answer.length; length += 1) parseMarkdown(answer.slice(0, length));

    const start = performance.now();
    parseMarkdown('*'.repeat(20000));
    parseMarkdown('[a]('.repeat(5000));
    parseMarkdown('_a '.repeat(8000));
    parseMarkdown('|'.repeat(20000));
    parseMarkdown('- '.repeat(8000));
    assert.ok(performance.now() - start < 3000, 'too slow');
});

test('a link to a page of the app is a page, and nothing else that starts with a slash is', () => {
    assert.deepEqual(parseInline('See [Leave](/w/northwind/leave?tab=mine).')[1], { type: 'page', path: '/w/northwind/leave?tab=mine', children: [{ type: 'text', text: 'Leave' }] });
    assert.equal(appPath('/w/northwind'), '/w/northwind');
    for (const bad of ['/w/a?call=12', '/w/a?call=12&decline=1', '/w/a/members?remove=v1.x', '/w/a/leave?tab=mine&call=1', '/api/me', '//w/a', '/w/a/../../api/logout', '/w/a/b#c', '/w/a/b?x=<y>', '/logout', '/w/A', '/w/a/b c', 'w/a/b', '/w/a\\b']) {
        assert.equal(appPath(bad), null, bad);
        assert.deepEqual(parseInline(`[x](${bad.replace(/ /g, '%20')})`).map((node) => node.type), ['text']);
    }
});
