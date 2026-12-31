<script setup>
/**
 * A day of 24 hours with noon at the top. Where work is planned lies across it, where it was done
 * is filled in, each thing that happened is a mark on the ring, and the amber hand is now.
 * The sums are in lib/dayDial.js. It draws what it is given and keeps no time of its own.
 * It is made for a dark ground: the sign-in page and the clock card on Today.
 */
import { computed } from 'vue';
import { arcPath, clockText, daySpans, dayState, pointAt } from '@/lib/dayDial';

const props = defineProps({
    // Minutes since midnight. It may be a fraction while the day is played.
    now: { type: Number, required: true },
    // start, end, breakStart, breakEnd, events: [{ at }], and worked: [[from, to]] when it is known.
    day: { type: Object, required: true },
    // What a screen reader is told instead of the drawing.
    label: { type: String, default: '' },
    // Small, beside other things: thicker lines, fewer ticks, no hours written on it.
    compact: { type: Boolean, default: false },
});

const CENTER = 180;
const RING = 150;

const spans = computed(() => daySpans(props.day, props.now));
const planned = computed(() => spans.value.planned.map(([from, to]) => arcPath(from, to, RING, CENTER)));
const done = computed(() => spans.value.done.map(([from, to]) => arcPath(from, to, RING, CENTER)));

const ticks = computed(() => Array.from({ length: 24 }, (_, hour) => hour)
    .filter((hour) => !props.compact || hour % 6 === 0)
    .map((hour) => {
        const major = hour % 6 === 0;
        const outer = pointAt(hour * 60, RING - (props.compact ? 26 : 18), CENTER);
        const inner = pointAt(hour * 60, RING - (props.compact ? 44 : major ? 28 : 23), CENTER);

        return { hour, major, x1: inner.x, y1: inner.y, x2: outer.x, y2: outer.y };
    }));

const hours = computed(() => (props.compact ? [] : [0, 6, 12, 18].map((hour) => ({
    hour,
    text: String(hour).padStart(2, '0'),
    ...pointAt(hour * 60, RING - 44, CENTER),
}))));

const marks = computed(() => (props.day.events || []).map((event, index) => ({
    key: `${index}-${event.at}`,
    done: event.at <= props.now,
    ...pointAt(event.at, RING, CENTER),
})));

const hand = computed(() => ({
    from: pointAt(props.now, RING - (props.compact ? 40 : 34), CENTER),
    to: pointAt(props.now, RING + (props.compact ? 22 : 16), CENTER),
    tip: pointAt(props.now, RING, CENTER),
}));

const clock = computed(() => clockText(props.now));
const state = computed(() => dayState(props.now, props.day));
</script>

<template>
    <figure class="dial" :class="{ compact }">
        <svg viewBox="0 0 360 360" role="img" :aria-label="label || `${clock}: ${state.text}`">
            <circle class="dial-track" :cx="CENTER" :cy="CENTER" :r="RING" />
            <path v-for="path in planned" :key="`planned-${path}`" class="dial-planned" :d="path" />
            <path v-for="path in done" :key="`done-${path}`" class="dial-done" :d="path" />
            <line
                v-for="tick in ticks"
                :key="tick.hour"
                class="dial-tick"
                :class="{ major: tick.major }"
                :x1="tick.x1"
                :y1="tick.y1"
                :x2="tick.x2"
                :y2="tick.y2"
            />
            <text v-for="hour in hours" :key="hour.hour" class="dial-hour" :x="hour.x" :y="hour.y">{{ hour.text }}</text>
            <circle
                v-for="mark in marks"
                :key="mark.key"
                class="dial-mark"
                :class="{ done: mark.done }"
                :cx="mark.x"
                :cy="mark.y"
                :r="compact ? 8 : 4"
            />
            <line class="dial-hand" :x1="hand.from.x" :y1="hand.from.y" :x2="hand.to.x" :y2="hand.to.y" />
            <circle class="dial-now" :cx="hand.tip.x" :cy="hand.tip.y" :r="compact ? 11 : 6" />
        </svg>
        <figcaption class="dial-middle" aria-hidden="true">
            <slot>
                <strong>{{ clock }}</strong>
                <span>{{ state.text }}</span>
            </slot>
        </figcaption>
    </figure>
</template>

<style scoped>
.dial {
    position: relative;
    width: 100%;
    aspect-ratio: 1;
    margin: 0;
    container-type: inline-size;
}

.dial svg {
    display: block;
    width: 100%;
    height: 100%;
    overflow: visible;
}

.dial-track,
.dial-planned,
.dial-done {
    fill: none;
    stroke-width: 14;
    stroke-linecap: round;
}

.dial.compact :is(.dial-track, .dial-planned, .dial-done) {
    stroke-width: 26;
}

.dial-track { stroke: rgba(255, 255, 255, 0.06); }
.dial.compact .dial-track { stroke: rgba(255, 255, 255, 0.09); }
.dial-planned { stroke: rgba(44, 201, 168, 0.22); }
.dial.compact .dial-planned { stroke: rgba(44, 201, 168, 0.3); }
.dial-done { stroke: #2cc9a8; }

.dial-tick {
    stroke: rgba(255, 255, 255, 0.2);
    stroke-width: 1.5;
    stroke-linecap: round;
}

.dial-tick.major { stroke: rgba(255, 255, 255, 0.5); }
.dial.compact .dial-tick { stroke-width: 4; stroke: rgba(255, 255, 255, 0.32); }

.dial-hour {
    fill: rgba(238, 244, 241, 0.5);
    font-size: 11px;
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    text-anchor: middle;
    dominant-baseline: central;
}

.dial-mark {
    fill: #06100e;
    stroke: rgba(238, 244, 241, 0.55);
    stroke-width: 1.5;
    transition: fill var(--motion-base) var(--curve-out), stroke var(--motion-base) var(--curve-out);
}

.dial.compact .dial-mark { stroke-width: 3; }

.dial-mark.done {
    fill: #f1f5f3;
    stroke: #f1f5f3;
}

.dial-hand {
    stroke: var(--now);
    stroke-width: 2.5;
    stroke-linecap: round;
}

.dial.compact .dial-hand { stroke-width: 6; }

.dial-now {
    fill: var(--now);
    stroke: #06100e;
    stroke-width: 3;
}

.dial.compact .dial-now { stroke-width: 5; }

.dial-middle {
    position: absolute;
    inset: 0;
    display: grid;
    place-content: center;
    justify-items: center;
    gap: 2px;
    text-align: center;
    pointer-events: none;
}

.dial-middle :slotted(strong),
.dial-middle strong {
    font-family: var(--font-display);
    font-size: clamp(1.7rem, 12cqw, 2.6rem);
    font-weight: 650;
    line-height: 1;
    letter-spacing: -0.04em;
    font-variant-numeric: tabular-nums;
    color: #f6faf8;
}

.dial.compact .dial-middle :slotted(strong) {
    font-size: clamp(1.1rem, 19cqw, 1.7rem);
}

.dial-middle :slotted(span),
.dial-middle span {
    max-width: 20ch;
    color: rgba(238, 244, 241, 0.68);
    font-size: var(--type-xs);
    line-height: 1.3;
}
</style>
