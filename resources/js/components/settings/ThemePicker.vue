<script setup>
/**
 * Light or dark, and the colour of the app: a few that are made, and one of someone's own on a slider.
 * Every choice is a small picture of the app in it. It applies right away, on this device.
 */
import { computed } from 'vue';
import { paletteStyle, turnOver } from '@/colorTheme';
import { OWN, PALETTES, paletteOf } from '@/lib/palette';
import { useUiStore } from '@/stores/ui';

const ui = useUiStore();
const modes = [
    { label: 'Light', value: 'light', icon: 'pi pi-sun' },
    { label: 'Dark', value: 'dark', icon: 'pi pi-moon' },
    { label: 'Same as the device', value: 'system', icon: 'pi pi-desktop' },
];
const colours = computed(() => [...PALETTES, paletteOf(OWN, ui.hue)].map((spec) => ({ ...spec, style: paletteStyle(spec, ui.isDark) })));

/** Without a press there is no place for the circle to open from: arrow keys only change it. */
function setMode(value) {
    turnOver(window.event, () => ui.setTheme(value));
}
</script>

<template>
    <div class="picker">
        <UiSegment :model-value="ui.theme" :options="modes" aria-label="Light or dark" class="modes" @update:model-value="setMode" />
        <div class="colours" role="group" aria-label="Colour">
            <button
                v-for="colour in colours"
                :key="colour.value"
                type="button"
                class="colour"
                :aria-pressed="ui.palette === colour.value"
                @click="turnOver($event, () => ui.setPalette(colour.value))"
            >
                <span class="screen" :style="colour.style" aria-hidden="true">
                    <span class="rail"><b class="here" /><b /><b /><b /></span>
                    <span class="mini">
                        <span class="hours"><i v-for="tick in 14" :key="tick" :class="{ lit: tick < 10 }" /></span>
                        <span class="card"><b /><b /><span class="press" /></span>
                    </span>
                    <span class="chosen"><i class="pi pi-check" /></span>
                </span>
                <span>{{ colour.label }}</span>
            </button>
        </div>
        <div v-if="ui.palette === OWN" class="own">
            <label for="own-hue">Your colour</label>
            <input id="own-hue" type="range" min="0" max="359" step="1" :value="ui.hue" @input="ui.setPalette(OWN, Number($event.target.value))">
        </div>
    </div>
</template>

<style scoped>
.picker {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 18px;
    justify-items: start;
}

.colours {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(128px, 1fr));
    gap: 14px;
    width: 100%;
}

.colour {
    display: grid;
    gap: 8px;
    min-width: 0;
    padding: 0;
    border: 0;
    background: none;
    color: var(--text);
    font: inherit;
    text-align: left;
    cursor: pointer;
}

.colour:focus-visible { outline: 0; }
.colour[aria-pressed="true"] { color: var(--ink); font-weight: 600; }

/* The app in small, in its own colours: a rail, the shift on pine, and a sheet. */
.screen {
    position: relative;
    display: flex;
    gap: 6px;
    height: 88px;
    overflow: hidden;
    padding: 8px 8px 0;
    border-radius: 14px;
    background: radial-gradient(80% 90% at 0% 0%, var(--glow-1), transparent 70%), var(--ground);
    box-shadow: 0 0 0 1px var(--line);
    transition: box-shadow var(--motion-fast) ease, translate var(--motion-base) var(--curve-spring);
}

.colour:hover .screen { translate: 0 -2px; }
.colour[aria-pressed="true"] .screen { box-shadow: 0 0 0 2px var(--primary), 0 12px 24px -14px var(--primary); }
.colour:focus-visible .screen { box-shadow: 0 0 0 2px var(--canvas), 0 0 0 4px var(--primary); }

.rail { display: grid; flex: 0 0 24%; align-content: start; gap: 6px; padding-top: 3px; }
.rail b { height: 4px; border-radius: 2px; background: var(--surface-4); }
.rail .here { height: 9px; margin: -2px -2px 0; border-radius: 4px; background: var(--tile); box-shadow: 0 1px 3px rgba(0, 0, 0, 0.18); }

.mini { display: grid; flex: 1; grid-template-rows: 32px 1fr; gap: 5px; min-width: 0; }

.hours {
    display: flex;
    min-width: 0;
    align-items: flex-end;
    gap: 2px;
    padding: 0 7px 7px;
    border-radius: 8px;
    background: linear-gradient(160deg, var(--pine-2), var(--pine));
}

.hours i { flex: 1; height: 8px; border-radius: 1px; background: var(--pine-dim); }
.hours .lit { height: 15px; background: var(--lumen); }

.card { position: relative; display: grid; align-content: start; gap: 5px; padding: 8px; border-radius: 8px 8px 0 0; background: var(--canvas); }
.card b { width: 62%; height: 4px; border-radius: 2px; background: var(--surface-4); }
.card b + b { width: 40%; }
.press { position: absolute; right: 7px; bottom: 8px; width: 24px; height: 11px; border-radius: 6px; background: var(--primary); }

.chosen {
    position: absolute;
    bottom: 7px;
    left: 7px;
    display: grid;
    place-items: center;
    width: 20px;
    height: 20px;
    border-radius: 50%;
    background: var(--primary);
    color: var(--canvas);
    font-size: 12px;
    opacity: 0;
    scale: 0.4;
    transition: opacity var(--motion-fast) ease, scale var(--motion-base) var(--curve-spring);
}

.chosen .pi { font-size: 12px; }
.colour[aria-pressed="true"] .chosen { opacity: 1; scale: 1; }

.own { display: grid; gap: 10px; width: 100%; max-width: 460px; }
.own label { font-weight: 500; }

/* The wheel laid out as a line. Its knob is the colour the app has now. */
.own input {
    width: 100%;
    height: 16px;
    margin: 0;
    border-radius: 8px;
    background: linear-gradient(in oklch longer hue 90deg, oklch(0.68 0.15 0), oklch(0.68 0.15 359));
    appearance: none;
    cursor: pointer;
}

.own input::-webkit-slider-thumb {
    width: 26px;
    height: 26px;
    border: 4px solid #ffffff;
    border-radius: 50%;
    background: var(--bar);
    box-shadow: var(--float);
    appearance: none;
}

.own input::-moz-range-thumb {
    width: 18px;
    height: 18px;
    border: 4px solid #ffffff;
    border-radius: 50%;
    background: var(--bar);
    box-shadow: var(--float);
}

@media (max-width: 480px) {
    .colours { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>
