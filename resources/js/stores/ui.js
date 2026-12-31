import { defineStore } from 'pinia';
import { showBrowserColour, showPalette } from '@/colorTheme';
import { motionMode } from '@/lib/motion';
import { DEFAULT_PALETTE, OWN, PALETTES } from '@/lib/palette';
import { DEFAULT_RINGTONE, RINGTONES } from '@/lib/ringtone';

const STORAGE_KEY = 'smack.preferences';

function readPreferences() {
    try {
        return JSON.parse(localStorage.getItem(STORAGE_KEY) || '{}');
    } catch {
        return {};
    }
}

function savedRingtone(value) {
    return RINGTONES.some((tone) => tone.value === value) ? value : DEFAULT_RINGTONE;
}

function savedPalette(value) {
    return value === OWN || PALETTES.some((one) => one.value === value) ? value : DEFAULT_PALETTE;
}

function prefersDark() {
    return window.matchMedia?.('(prefers-color-scheme: dark)').matches ?? false;
}

function prefersStill() {
    return window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
}

export const useUiStore = defineStore('ui', {
    state: () => {
        const saved = readPreferences();

        return {
            theme: saved.theme || 'light',
            // The colour of the app: one of PALETTES, or `own` with a hue of the person's.
            palette: savedPalette(saved.palette),
            hue: Number.isFinite(saved.hue) ? saved.hue : 325,
            // `lit` has light in the ground under the sheets, `plain` has none.
            ground: saved.ground === 'plain' ? 'plain' : 'lit',
            density: saved.density || 'comfortable',
            reduceMotion: Boolean(saved.reduceMotion),
            // What the device asks for. The switch above is the person's own, in Settings.
            deviceStill: prefersStill(),
            // What the page on the screen calls itself in the top bar (usePageName in page.js).
            page: null,
            commandOpen: false,
            themeOpen: false,
            shortcutsOpen: false,
            mediaPreview: null,
            preferences: {
                messageSounds: Boolean(saved.messageSounds),
                desktopNotifications: Boolean(saved.desktopNotifications),
                ringtone: savedRingtone(saved.ringtone),
                // The parts of the sidebar that are folded: channels, directs, workplace.
                navFolded: Array.isArray(saved.navFolded) ? saved.navFolded : [],
                // The formatting row under the field for a message.
                formatBar: Boolean(saved.formatBar),
                // Tock's button on every page, and where it was left.
                assistantButton: Boolean(saved.assistantButton),
                assistantSpot: saved.assistantSpot || null,
            },
        };
    },
    getters: {
        isDark: (state) => (state.theme === 'system' ? prefersDark() : state.theme === 'dark'),
        // Nothing moves by itself: ask this before starting a canvas, a loop or a timer that only decorates.
        still: (state) => state.reduceMotion || state.deviceStill,
        // What <MotionConfig> at the root is told.
        motionMode: (state) => motionMode(state.reduceMotion),
    },
    actions: {
        applyTheme() {
            document.documentElement.classList.toggle('app-dark', this.isDark);
            document.documentElement.classList.toggle('reduce-motion', this.reduceMotion);
            document.documentElement.dataset.theme = this.isDark ? 'dark' : 'light';
            document.documentElement.dataset.density = this.density;
            document.documentElement.dataset.ground = this.ground;
            showPalette(this.palette, this.hue);
            showBrowserColour();
        },
        setTheme(theme) {
            this.theme = theme;
            this.save();
            this.applyTheme();
        },
        toggleTheme() {
            this.setTheme(this.isDark ? 'light' : 'dark');
        },
        setPalette(palette, hue = this.hue) {
            this.palette = palette;
            this.hue = hue;
            this.save();
            this.applyTheme();
        },
        setGround(ground) {
            this.ground = ground;
            this.save();
            this.applyTheme();
        },
        setDensity(density) {
            this.density = density;
            this.save();
            this.applyTheme();
        },
        setReduceMotion(value) {
            this.reduceMotion = value;
            this.save();
            this.applyTheme();
        },
        setDeviceStill(value) {
            this.deviceStill = Boolean(value);
        },
        setPage(page) {
            this.page = page;
        },
        clearPage(id) {
            if (this.page?.id === id) this.page = null;
        },
        toggleNavPart(key) {
            const folded = this.preferences.navFolded;
            this.setPreference('navFolded', folded.includes(key) ? folded.filter((one) => one !== key) : [...folded, key]);
        },
        setPreference(key, value) {
            this.preferences[key] = value;
            this.save();
        },
        openCommand() {
            this.commandOpen = true;
        },
        closeCommand() {
            this.commandOpen = false;
        },
        openMediaPreview(payload) {
            this.mediaPreview = payload;
        },
        closeMediaPreview() {
            this.mediaPreview = null;
        },
        save() {
            try {
                localStorage.setItem(STORAGE_KEY, JSON.stringify({
                    theme: this.theme,
                    palette: this.palette,
                    hue: this.hue,
                    ground: this.ground,
                    density: this.density,
                    reduceMotion: this.reduceMotion,
                    ...this.preferences,
                }));
            } catch {
                /* storage can be blocked */
            }
        },
    },
});
