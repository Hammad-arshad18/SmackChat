import { defineStore } from 'pinia';
import { motionMode } from '@/lib/motion';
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
            density: saved.density || 'comfortable',
            reduceMotion: Boolean(saved.reduceMotion),
            // What the device asks for. The switch above is the person's own, in Settings.
            deviceStill: prefersStill(),
            // Whether the page on the screen is in the V2 look (`meta.v2` of its route).
            v2: false,
            commandOpen: false,
            shortcutsOpen: false,
            mediaPreview: null,
            preferences: {
                messageSounds: Boolean(saved.messageSounds),
                desktopNotifications: Boolean(saved.desktopNotifications),
                ringtone: savedRingtone(saved.ringtone),
                // Whether the whole menu is shown, or only its front.
                menuOpen: Boolean(saved.menuOpen),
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
        },
        setTheme(theme) {
            this.theme = theme;
            this.save();
            this.applyTheme();
        },
        toggleTheme() {
            this.setTheme(this.isDark ? 'light' : 'dark');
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
        applySkin(v2) {
            this.v2 = Boolean(v2);
            document.documentElement.classList.toggle('v2', this.v2);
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
