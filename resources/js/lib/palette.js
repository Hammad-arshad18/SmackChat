/**
 * The colour themes. resources/css/tokens.css is written in evergreen, and this turns its colours to
 * another hue. A colour keeps its brightness (its relative luminance), so what could be read in evergreen
 * can be read in all of them, and nothing has to be chosen twice. Only what is lit gives up a part of it
 * (`glow`): a blue as bright as a bright green is nearly white. palette.test.js holds them all to 4.5.
 *
 * It knows no page: colorTheme.js puts the result on the document.
 */

/** Where evergreen is on the wheel of OKLCH. Other greens of the tokens stand a little to its sides, and stay there. */
const HOME = 165;

/**
 * `hue` in degrees, `chroma` how strong it is beside evergreen, `glow` how bright what is lit is beside it. `light` and `dark` are single tokens that
 * would mean something else in this colour: leave is not the blue of a blue theme.
 */
export const PALETTES = [
    { value: 'evergreen', label: 'Evergreen', hue: HOME, chroma: 1 },
    { value: 'lagoon', label: 'Lagoon', hue: 208, chroma: 1.2, glow: 0.86 },
    { value: 'ocean', label: 'Ocean', hue: 254, chroma: 1.6, glow: 0.62 },
    { value: 'violet', label: 'Violet', hue: 290, chroma: 1.7, glow: 0.6 },
    { value: 'rose', label: 'Rose', hue: 2, chroma: 1.55, glow: 0.62 },
    { value: 'copper', label: 'Copper', hue: 50, chroma: 1.3, glow: 0.74 },
    {
        value: 'graphite',
        label: 'Graphite',
        hue: 220,
        chroma: 0.1,
        light: { '--primary': '#23292b', '--primary-strong': '#0c1011', '--primary-soft': '#e9eced', '--primary-fill': '#d9dedf', '--bar': '#4c5659', '--bar-over': '#1d2325', '--bar-deep': '#1d2325' },
        dark: { '--primary': '#e3e8e9', '--primary-strong': '#ffffff', '--on-primary': '#111617' },
    },
];
/** A colour of someone's own is this with a hue of theirs. */
export const OWN = 'own';
export const DEFAULT_PALETTE = 'evergreen';

/** Tokens that say something by their colour, or are somebody's face. They are the same in every theme. */
const FIXED = /^--(warn|danger|success|leave|holiday|face|off|pause|flare-2|orb-2)/;

const toLinear = (value) => (value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4);
const toGamma = (value) => (value <= 0.0031308 ? value * 12.92 : 1.055 * value ** (1 / 2.4) - 0.055);
const luminance = ([r, g, b]) => 0.2126 * r + 0.7152 * g + 0.0722 * b;

function toOklch([r, g, b]) {
    const l = Math.cbrt(0.4122214708 * r + 0.5363325363 * g + 0.0514459929 * b);
    const m = Math.cbrt(0.2119034982 * r + 0.6806995451 * g + 0.1073969566 * b);
    const s = Math.cbrt(0.0883024619 * r + 0.2817188376 * g + 0.6299787005 * b);
    const a = 1.9779984951 * l - 2.428592205 * m + 0.4505937099 * s;
    const y = 0.0259040371 * l + 0.7827717662 * m - 0.808675766 * s;

    return { l: 0.2104542553 * l + 0.793617785 * m - 0.0040720468 * s, c: Math.hypot(a, y), h: (Math.atan2(y, a) * 180) / Math.PI };
}

function toRgb({ l, c, h }) {
    const a = c * Math.cos((h * Math.PI) / 180);
    const b = c * Math.sin((h * Math.PI) / 180);
    const x = (l + 0.3963377774 * a + 0.2158037573 * b) ** 3;
    const y = (l - 0.1055613458 * a - 0.0638541728 * b) ** 3;
    const z = (l - 0.0894841775 * a - 1.291485548 * b) ** 3;

    return [4.0767416621 * x - 3.3077115913 * y + 0.2309699292 * z, -1.2684380046 * x + 2.6097574011 * y - 0.3413193965 * z, -0.0041960863 * x - 0.7034186147 * y + 1.7076147010 * z];
}

const fits = (rgb) => rgb.every((value) => value > -0.0005 && value < 1.0005);

/** The strongest colour of a hue and a lightness that a screen can show, up to `c`. */
function shown(l, c, h) {
    let rgb = toRgb({ l, c, h });
    if (fits(rgb)) return rgb;
    let low = 0;
    let high = c;
    for (let round = 0; round < 14; round += 1) {
        const middle = (low + high) / 2;
        if (fits(toRgb({ l, c: middle, h }))) low = middle;
        else high = middle;
    }
    rgb = toRgb({ l, c: low, h });

    return rgb.map((value) => Math.min(1, Math.max(0, value)));
}

/** One colour (0 to 255 each) in another hue, as bright as before. */
export function turn(rgb, { hue, chroma = 1, glow = 1 }) {
    const linear = rgb.map((value) => toLinear(value / 255));
    const { c, h } = toOklch(linear);
    // White, black and grey have no hue to turn.
    if (c < 0.0015) return rgb;
    const wanted = luminance(linear) * glow;
    const to = h + hue - HOME;
    let low = 0;
    let high = 1;
    let best = linear;
    for (let round = 0; round < 18; round += 1) {
        const middle = (low + high) / 2;
        best = shown(middle, c * chroma, to);
        if (luminance(best) < wanted) low = middle;
        else high = middle;
    }

    return best.map((value) => Math.round(toGamma(Math.min(1, Math.max(0, value))) * 255));
}

const hex = (rgb) => `#${rgb.map((value) => value.toString(16).padStart(2, '0')).join('')}`;
const fromHex = (text) => [1, 3, 5].map((at) => parseInt(text.slice(at, at + 2), 16));

/** Every colour written in a value of CSS, turned. */
export function turnValue(value, spec) {
    return value
        .replace(/#[0-9a-f]{6}\b/gi, (found) => hex(turn(fromHex(found), spec)))
        .replace(/rgba\((\d+), (\d+), (\d+), ([\d.]+)\)/g, (_, r, g, b, alpha) => `rgba(${turn([r, g, b].map(Number), spec).join(', ')}, ${alpha})`);
}

/** The rules of tokens.css outside a media query, as `{ selector, tokens }`. */
export function readTokens(css) {
    const plain = css.replace(/\/\*[\s\S]*?\*\//g, '').replace(/@media[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/g, '');

    return [...plain.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selector, body]) => ({
        selector: selector.trim(),
        tokens: Object.fromEntries([...body.matchAll(/(--[\w-]+)\s*:\s*([^;]+);/g)].map(([, name, value]) => [name, value.trim()])),
    }));
}

const COLOURED = /#[0-9a-f]{6}\b|rgba\(/i;

/** The spec of a choice: one of the list, or someone's own hue. */
export function paletteOf(value, hue = HOME) {
    return value === OWN ? { value: OWN, label: 'Your own', hue, chroma: 1.35, glow: hue > 95 && hue < 215 ? 0.95 : 0.66 } : PALETTES.find((one) => one.value === value) || PALETTES[0];
}

/** Leave is blue. In a theme that is blue itself it steps aside, to violet or to teal, whichever is further away. */
function leaveHue({ hue, chroma }) {
    if (chroma < 0.5) return null;
    const apart = (one) => Math.abs(((hue - one + 540) % 360) - 180);
    if (apart(268) > 42) return null;

    return apart(312) > apart(205) ? 312 : 205;
}

/** What is lit: on pine in both themes, and the accent in the dark. */
const LIT = /^--(lumen|silk-sheen|orb-1)/;
const LIT_IN_THE_DARK = /^--(primary|primary-strong|bar-over)$/;

/** What is different from evergreen in a rule of the tokens: `{ '--primary': '#…' }`. */
export function turnTokens(tokens, spec, dark) {
    const leave = leaveHue(spec);
    const changed = {};
    Object.entries(tokens).forEach(([name, value]) => {
        if (!COLOURED.test(value)) return;
        // From the blue it is written in to the other hue.
        if (leave !== null && name.startsWith('--leave')) changed[name] = turnValue(value, { hue: HOME + leave - 266, chroma: 0.9 });
        else if (!FIXED.test(name)) changed[name] = turnValue(value, { ...spec, glow: LIT.test(name) || (dark && LIT_IN_THE_DARK.test(name)) ? spec.glow : 1 });
    });
    Object.entries((dark ? spec.dark : spec.light) || {}).forEach(([name, value]) => { if (name in tokens) changed[name] = value; });

    return changed;
}

/** The style sheet of a colour theme, to come after tokens.css. Empty for evergreen, which is tokens.css. */
export function paletteCss(css, spec) {
    if (spec.value === DEFAULT_PALETTE) return '';

    return readTokens(css).map(({ selector, tokens }) => {
        const body = Object.entries(turnTokens(tokens, spec, selector.includes('.app-dark'))).map(([name, value]) => `${name}: ${value};`).join(' ');

        return body ? `${selector} { ${body} }` : '';
    }).filter(Boolean).join('\n');
}
