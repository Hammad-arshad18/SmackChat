import { ref, watch } from 'vue';
import tokens from '../css/tokens.css?raw';
import { paletteCss, paletteOf, readTokens, turnTokens } from '@/lib/palette';
import { useUiStore } from '@/stores/ui';

/**
 * Puts a colour theme on the page. What it changes is one style sheet of ours after all the others, so
 * evergreen is that sheet left empty. What the colours are is worked out in lib/palette.js.
 */
const sheet = typeof CSSStyleSheet === 'function' && 'adoptedStyleSheets' in document ? new CSSStyleSheet() : null;
if (sheet) document.adoptedStyleSheets = [...document.adoptedStyleSheets, sheet];
let shown = '';

export function showPalette(value, hue) {
    const key = `${value}/${hue}`;
    if (sheet && key !== shown) sheet.replaceSync(paletteCss(tokens, paletteOf(value, hue)));
    shown = key;
}

/** The bar of the browser or the phone is the colour of the ground. */
export function showBrowserColour() {
    const ground = getComputedStyle(document.documentElement).getPropertyValue('--ground').trim();
    if (ground) document.querySelectorAll('meta[name="theme-color"]').forEach((meta) => { meta.content = ground; });
}

const rules = readTokens(tokens);
const LIGHT = rules.find((rule) => rule.selector.includes('.app-light')).tokens;
const DARK = { ...LIGHT, ...rules.find((rule) => rule.selector === '.app-dark').tokens };

/** The colours of a theme as an inline style, for a small picture of it. */
export function paletteStyle(spec, dark) {
    const own = dark ? DARK : LIGHT;
    const turned = { ...own, ...turnTokens(own, spec, dark) };

    return Object.fromEntries(['--canvas', '--ground', '--glow-1', '--surface-3', '--surface-4', '--tile', '--ink', '--primary', '--bar', '--pine', '--pine-2', '--lumen', '--pine-dim', '--line'].map((name) => [name, turned[name]]));
}

/** Tokens as plain colours, for a canvas, which cannot read CSS. They follow the theme. */
export function useTokens(...names) {
    const ui = useUiStore();
    const read = () => {
        const style = getComputedStyle(document.documentElement);

        return Object.fromEntries(names.map((name) => [name, style.getPropertyValue(name).trim()]));
    };
    const values = ref(read());
    watch(() => [ui.isDark, ui.palette, ui.hue], () => { values.value = read(); }, { flush: 'post' });

    return values;
}

/**
 * Changes how the app looks as a circle that opens from where someone pressed. Where the browser cannot,
 * or nothing should move, it only changes.
 */
export function turnOver(event, change) {
    const still = useUiStore().still;
    if (!document.startViewTransition || still) {
        change();
        return;
    }
    const box = event?.currentTarget?.getBoundingClientRect?.();
    const x = event?.clientX || (box ? box.left + box.width / 2 : window.innerWidth / 2);
    const y = event?.clientY || (box ? box.top + box.height / 2 : 0);
    const far = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y));
    document.documentElement.classList.add('turning-over');
    const turning = document.startViewTransition(change);
    turning.ready.then(() => document.documentElement.animate(
        { clipPath: [`circle(0 at ${x}px ${y}px)`, `circle(${far}px at ${x}px ${y}px)`] },
        { duration: 520, easing: 'cubic-bezier(0.3, 0.7, 0.2, 1)', pseudoElement: '::view-transition-new(root)' },
    )).catch(() => {});
    turning.finished.finally(() => document.documentElement.classList.remove('turning-over'));
}
