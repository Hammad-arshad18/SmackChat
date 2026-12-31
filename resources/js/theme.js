import Aura from '@primeuix/themes/aura';
import { definePreset } from '@primeuix/themes';

/**
 * PrimeVue in the look of the app. Every colour is a name from resources/css/tokens.css, which has the
 * values for light and dark, so both schemes here are the same and nothing is written down twice.
 * Sizes that a token cannot say (a control is exactly 32px high) are in resources/css/prime.css.
 */
const scheme = {
    surface: {
        0: '#ffffff',
        50: 'var(--surface-2)',
        100: 'var(--surface-3)',
        200: 'var(--surface-4)',
        300: 'var(--line-strong)',
        400: 'var(--faint)',
        500: 'var(--muted)',
        600: 'var(--muted)',
        700: 'var(--muted-strong)',
        800: 'var(--text)',
        900: 'var(--ink)',
        950: 'var(--ink)',
    },
    primary: {
        color: 'var(--primary)',
        contrastColor: 'var(--on-primary)',
        hoverColor: 'var(--primary-strong)',
        activeColor: 'var(--primary-strong)',
    },
    highlight: {
        background: 'var(--selected)',
        focusBackground: 'var(--selected)',
        color: 'var(--ink)',
        focusColor: 'var(--ink)',
    },
    mask: {
        background: 'var(--scrim)',
        color: 'var(--text)',
    },
    content: {
        background: 'var(--surface)',
        hoverBackground: 'var(--hover)',
        borderColor: 'var(--line)',
        color: 'var(--text)',
        hoverColor: 'var(--ink)',
    },
    text: {
        color: 'var(--text)',
        hoverColor: 'var(--ink)',
        mutedColor: 'var(--muted)',
        hoverMutedColor: 'var(--muted-strong)',
    },
    overlay: {
        select: { background: 'var(--surface)', borderColor: 'var(--line)', color: 'var(--text)' },
        popover: { background: 'var(--surface)', borderColor: 'var(--line)', color: 'var(--text)' },
        modal: { background: 'var(--surface)', borderColor: 'var(--line)', color: 'var(--text)' },
    },
    list: {
        option: {
            focusBackground: 'var(--hover-strong)',
            selectedBackground: 'var(--selected)',
            selectedFocusBackground: 'var(--selected)',
            color: 'var(--text)',
            focusColor: 'var(--ink)',
            selectedColor: 'var(--ink)',
            selectedFocusColor: 'var(--ink)',
            icon: { color: 'var(--muted)', focusColor: 'var(--muted)' },
        },
        optionGroup: { background: 'transparent', color: 'var(--muted)' },
    },
    navigation: {
        item: {
            focusBackground: 'var(--hover-strong)',
            activeBackground: 'var(--hover-strong)',
            color: 'var(--text)',
            focusColor: 'var(--ink)',
            activeColor: 'var(--ink)',
            icon: { color: 'var(--muted)', focusColor: 'var(--muted)', activeColor: 'var(--muted)' },
        },
        submenuLabel: { background: 'transparent', color: 'var(--muted)' },
    },
    formField: {
        background: 'var(--surface)',
        disabledBackground: 'var(--surface-3)',
        filledBackground: 'var(--surface-2)',
        filledHoverBackground: 'var(--surface-2)',
        filledFocusBackground: 'var(--surface-2)',
        borderColor: 'var(--line-strong)',
        hoverBorderColor: 'var(--faint)',
        focusBorderColor: 'var(--primary)',
        invalidBorderColor: 'var(--danger)',
        color: 'var(--text)',
        disabledColor: 'var(--muted)',
        placeholderColor: 'var(--muted)',
        invalidPlaceholderColor: 'var(--danger)',
        floatLabelColor: 'var(--muted)',
        floatLabelFocusColor: 'var(--primary)',
        floatLabelActiveColor: 'var(--muted)',
        floatLabelInvalidColor: 'var(--danger)',
        iconColor: 'var(--muted)',
        shadow: 'none',
    },
};

/** A tone of a tag or a message: its ground, its words and its line. */
const tones = {
    primary: ['var(--primary-soft)', 'var(--primary)', 'var(--primary-fill)'],
    success: ['var(--primary-soft)', 'var(--primary)', 'var(--primary-fill)'],
    secondary: ['var(--surface-3)', 'var(--muted-strong)', 'var(--line)'],
    info: ['var(--leave-soft)', 'var(--leave-ink)', 'var(--leave-soft)'],
    warn: ['var(--warn-soft)', 'var(--warn-ink)', 'var(--warn-line)'],
    error: ['var(--danger-soft)', 'var(--danger-ink)', 'var(--danger-line)'],
    danger: ['var(--danger-soft)', 'var(--danger-ink)', 'var(--danger-line)'],
    contrast: ['var(--ink)', 'var(--canvas)', 'var(--ink)'],
};
const dressed = (make) => Object.fromEntries(Object.entries(tones).map(([name, tone]) => [name, make(...tone)]));
const both = (value) => ({ light: value, dark: value });

const solid = (ground, hover, words) => ({
    background: ground,
    hoverBackground: hover,
    activeBackground: hover,
    borderColor: ground,
    hoverBorderColor: hover,
    activeBorderColor: hover,
    color: words,
    hoverColor: words,
    activeColor: words,
    focusRing: { color: 'var(--primary)', shadow: 'none' },
});
const quiet = (words, hover = 'var(--hover-strong)') => ({
    hoverBackground: hover,
    activeBackground: hover,
    borderColor: 'var(--line-strong)',
    color: words,
});
const words = {
    primary: 'var(--primary)',
    secondary: 'var(--text)',
    success: 'var(--primary)',
    info: 'var(--leave)',
    warn: 'var(--warn)',
    help: 'var(--text)',
    danger: 'var(--danger)',
    contrast: 'var(--ink)',
};

const button = {
    root: {
        primary: solid('var(--primary)', 'var(--primary-strong)', 'var(--on-primary)'),
        // The everyday button: white with a line around it.
        secondary: { ...solid('var(--surface)', 'var(--hover-strong)', 'var(--text)'), borderColor: 'var(--line-strong)', hoverBorderColor: 'var(--line-strong)', activeBorderColor: 'var(--line-strong)' },
        success: solid('var(--primary)', 'var(--primary-strong)', 'var(--on-primary)'),
        info: solid('var(--primary)', 'var(--primary-strong)', 'var(--on-primary)'),
        warn: solid('var(--warn)', 'var(--warn-ink)', 'var(--canvas)'),
        help: solid('var(--primary)', 'var(--primary-strong)', 'var(--on-primary)'),
        danger: solid('var(--danger)', 'var(--danger-ink)', 'var(--canvas)'),
        contrast: solid('var(--ink)', 'var(--muted-strong)', 'var(--canvas)'),
    },
    outlined: Object.fromEntries(Object.entries(words).map(([name, colour]) => [name, quiet(colour)])),
    text: Object.fromEntries(Object.entries(words).map(([name, colour]) => [name, quiet(colour)])),
    link: { color: 'var(--primary)', hoverColor: 'var(--primary-strong)', activeColor: 'var(--primary-strong)' },
};

const field = { root: { borderRadius: 'var(--radius-sm)', paddingX: '10px', paddingY: '6px' } };

export const SmackPreset = definePreset(Aura, {
    semantic: {
        primary: {
            50: '#eef6f2',
            100: '#e7f2ed',
            200: '#c6e2d6',
            300: '#9ccbb8',
            400: '#57c29c',
            500: '#1a7f5e',
            600: '#0e5e46',
            700: '#0a4a37',
            800: '#083c2d',
            900: '#062e23',
            950: '#041c16',
        },
        borderRadius: {
            none: '0',
            xs: '3px',
            sm: '4px',
            md: '6px',
            lg: '8px',
            xl: '8px',
        },
        transitionDuration: '0.12s',
        focusRing: { width: '2px', style: 'solid', color: 'var(--primary)', offset: '1px', shadow: 'none' },
        formField: {
            paddingX: '10px',
            paddingY: '6px',
            borderRadius: '6px',
            // The line of the field turns green and doubles: see prime.css.
            focusRing: { width: '0', style: 'none', color: 'transparent', offset: '0', shadow: 'none' },
            sm: { fontSize: '13px', paddingX: '8px', paddingY: '4px' },
            lg: { fontSize: '14px', paddingX: '12px', paddingY: '9px' },
            transitionDuration: '0.12s',
        },
        list: { padding: '4px', gap: '0', option: { padding: '6px 8px', borderRadius: '5px' }, optionGroup: { padding: '6px 8px', fontWeight: '500' } },
        content: { borderRadius: '8px' },
        navigation: {
            list: { padding: '4px', gap: '0' },
            item: { padding: '6px 8px', borderRadius: '5px', gap: '9px' },
            submenuLabel: { padding: '6px 8px', fontWeight: '500' },
        },
        overlay: {
            select: { borderRadius: '8px', shadow: 'var(--float)' },
            popover: { borderRadius: '8px', padding: '12px', shadow: 'var(--float)' },
            modal: { borderRadius: '8px', padding: '20px', shadow: 'var(--float-high)' },
            navigation: { shadow: 'var(--float)' },
        },
        colorScheme: both(scheme),
    },
    components: {
        button: {
            root: { gap: '6px', borderRadius: '6px', roundedBorderRadius: '6px', paddingX: '12px', paddingY: '6px', iconOnlyWidth: '32px', sm: { fontSize: '13px', paddingX: '10px', paddingY: '4px', iconOnlyWidth: '28px' }, lg: { fontSize: '14px', paddingX: '16px', paddingY: '8px', iconOnlyWidth: '40px' }, label: { fontWeight: '500' } },
            colorScheme: both(button),
        },
        inputtext: field,
        textarea: field,
        select: field,
        multiselect: field,
        autocomplete: field,
        checkbox: { root: { width: '16px', height: '16px', borderRadius: '4px' }, icon: { size: '12px' } },
        datatable: { root: { borderRadius: '0' }, colorScheme: both({ root: { borderColor: 'var(--line)' }, row: { stripedBackground: 'var(--surface-2)' } }) },
        toggleswitch: {
            root: { width: '32px', height: '18px', gap: '2px', borderRadius: '9px', slideDuration: '0.16s' },
            handle: { size: '14px' },
            colorScheme: both({
                root: { background: 'var(--off)', hoverBackground: 'var(--off)', checkedBackground: 'var(--bar)', checkedHoverBackground: 'var(--bar)' },
                handle: { background: '#ffffff', hoverBackground: '#ffffff', checkedBackground: '#ffffff', checkedHoverBackground: '#ffffff' },
            }),
        },
        tag: { root: { fontSize: '12px', fontWeight: '500', padding: '1px 7px', gap: '4px', borderRadius: '5px', roundedBorderRadius: '5px' }, icon: { size: '12px' }, colorScheme: both(dressed((ground, ink) => ({ background: ground, color: ink }))) },
        badge: { root: { fontSize: '11px', fontWeight: '600', minWidth: '16px', height: '16px', padding: '0 4px', borderRadius: '8px' }, colorScheme: both(dressed((ground, ink) => ({ background: ground, color: ink }))) },
        message: { root: { borderRadius: '8px' }, content: { padding: '10px 14px', gap: '10px' }, text: { fontSize: '13px', fontWeight: '400' }, icon: { size: '16px' }, colorScheme: both(dressed((ground, ink, line) => ({ background: ground, borderColor: line, color: ink, shadow: 'none' }))) },
        dialog: { title: { fontSize: '15px', fontWeight: '600' } },
        drawer: { title: { fontSize: '15px', fontWeight: '600' } },
        avatar: { root: { width: '28px', height: '28px', fontSize: '11px' }, lg: { width: '40px', height: '40px', fontSize: '14px' }, xl: { width: '52px', height: '52px', fontSize: '18px' } },
        progressbar: { root: { height: '8px', borderRadius: '4px', background: 'var(--bar-track)' }, value: { background: 'var(--bar)' } },
        tooltip: { root: { maxWidth: '18rem', padding: '5px 8px', borderRadius: '5px', shadow: 'var(--float)' }, colorScheme: both({ root: { background: 'var(--ink)', color: 'var(--canvas)' } }) },
        chip: { root: { borderRadius: '5px', paddingX: '7px', paddingY: '2px', gap: '6px' }, colorScheme: both({ root: { background: 'var(--surface-3)', color: 'var(--text)' }, removeIcon: { color: 'var(--muted)' } }) },
        skeleton: { root: { borderRadius: '5px' }, colorScheme: both({ root: { background: 'var(--surface-3)', animationBackground: 'transparent' } }) },
        inputotp: { input: { width: '40px' } },
        accordion: { header: { padding: '12px 0' }, content: { padding: '0 0 16px' } },
        togglebutton: {
            root: { padding: '0', borderRadius: '6px' },
            content: { padding: '5px 10px', checkedShadow: 'none' },
            colorScheme: both({
                root: { background: 'var(--surface)', checkedBackground: 'var(--primary-soft)', hoverBackground: 'var(--hover-strong)', borderColor: 'var(--line-strong)', color: 'var(--text)', hoverColor: 'var(--ink)', checkedColor: 'var(--primary)', checkedBorderColor: 'var(--primary)' },
                content: { checkedBackground: 'transparent' },
                icon: { color: 'var(--muted)', hoverColor: 'var(--muted)', checkedColor: 'var(--primary)' },
            }),
        },
    },
});
