import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { OWN, PALETTES, paletteCss, paletteOf, readTokens, turn, turnTokens } from './palette.js';

const css = readFileSync(new URL('../../css/tokens.css', import.meta.url), 'utf8');
const rules = readTokens(css);
const light = rules.find((rule) => rule.selector.includes('.app-light')).tokens;
const dark = rules.find((rule) => rule.selector === '.app-dark').tokens;

const linear = (value) => (value / 255 <= 0.04045 ? value / 255 / 12.92 : ((value / 255 + 0.055) / 1.055) ** 2.4);
const bright = (rgb) => 0.2126 * linear(rgb[0]) + 0.7152 * linear(rgb[1]) + 0.0722 * linear(rgb[2]);
const rgb = (hex) => [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16));
const contrast = (one, two) => {
    const [high, low] = [bright(rgb(one)), bright(rgb(two))].sort((a, b) => b - a);

    return (high + 0.05) / (low + 0.05);
};
/** Every theme of the list, and an own one all around the wheel. */
const specs = [...PALETTES, ...Array.from({ length: 24 }, (_, index) => ({ ...paletteOf(OWN, index * 15), label: `own ${index * 15}` }))];

test('a turned colour is as bright as before', () => {
    [[8, 105, 77], [111, 242, 193], [245, 249, 247], [4, 35, 26]].forEach((colour) => {
        for (let hue = 0; hue < 360; hue += 20) {
            assert.ok(Math.abs(bright(turn(colour, { hue })) - bright(colour)) < 0.012, `${colour} at ${hue}`);
        }
    });
    assert.deepEqual(turn([255, 255, 255], { hue: 20 }), [255, 255, 255]);
});

test('words can be read in every theme, light and dark', () => {
    const pairs = [['--ink', '--canvas'], ['--text', '--surface-3'], ['--muted', '--canvas'], ['--muted', '--ground'], ['--muted', '--surface-2'], ['--primary', '--canvas'], ['--primary', '--primary-soft'], ['--primary', '--selected'], ['--on-primary', '--primary'], ['--on-primary', '--primary-strong'], ['--pine-ink', '--pine'], ['--pine-muted', '--pine-2'], ['--on-lumen', '--lumen'], ['--leave-ink', '--leave-soft'], ['--holiday-ink', '--holiday-soft'], ['--warn-ink', '--warn-soft'], ['--danger-ink', '--danger-soft'], ['--muted', '--warn-soft'], ['--muted', '--danger-soft'], ['--muted', '--leave-soft'], ['--muted', '--holiday-soft']];

    specs.forEach((spec) => [[light, false], [{ ...light, ...dark }, true]].forEach(([tokens, isDark]) => {
        const all = { ...tokens, ...turnTokens(tokens, spec, isDark) };
        pairs.forEach(([words, ground]) => {
            const found = contrast(all[words], all[ground]);
            assert.ok(found >= 4.5, `${spec.label} ${isDark ? 'dark' : 'light'}: ${words} on ${ground} is ${found.toFixed(2)}`);
        });
    }));
});

test('what says a state keeps its colour', () => {
    const turned = turnTokens(light, paletteOf('rose'), false);
    ['--warn', '--danger', '--success', '--face-1', '--off', '--leave', '--holiday'].forEach((name) => assert.equal(turned[name], undefined, name));
    assert.notEqual(turned['--primary'], light['--primary']);
});

test('leave is not the blue of a blue theme', () => {
    assert.notEqual(turnTokens(light, paletteOf('ocean'), false)['--leave'], undefined);
    assert.notEqual(turnTokens(light, paletteOf('violet'), false)['--leave'], undefined);
});

test('evergreen is tokens.css as it is, and an unknown name is evergreen', () => {
    assert.equal(paletteCss(css, paletteOf('evergreen')), '');
    assert.equal(paletteOf('nothing').value, 'evergreen');
    const sheet = paletteCss(css, paletteOf('ocean'));
    assert.match(sheet, /\.app-dark \{ --canvas: #/);
    assert.doesNotMatch(sheet, /--radius|undefined|NaN/);
});
