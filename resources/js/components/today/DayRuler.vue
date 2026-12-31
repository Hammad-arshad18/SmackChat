<script setup>
/**
 * The day of one person as a ruler: a tick for every few minutes, lit where they worked, low for a
 * break, and a mark that stands at now. It is drawn on pine.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { hoursOn, placeOn } from '@/lib/floor';
import { dayTicks } from '@/lib/ticks';
import { formatClock } from '@/time';

const props = defineProps({
    // { from, to } in minutes since midnight, by the clock of the company.
    axis: { type: Object, required: true },
    worked: { type: Array, default: () => [] },
    breaks: { type: Array, default: () => [] },
    now: { type: Number, required: true },
    // Someone is working at this moment, so the last tick is alive.
    live: { type: Boolean, default: false },
});

const root = ref(null);
const width = ref(700);
let observer;
onMounted(() => {
    observer = new ResizeObserver(([entry]) => { width.value = entry.contentRect.width || 700; });
    observer.observe(root.value);
});
onBeforeUnmount(() => observer?.disconnect());

/** A tick needs six pixels or so, or they run into one line. */
const step = computed(() => [5, 10, 15, 20, 30].find((each) => width.value / ((props.axis.to - props.axis.from) / each) >= 6.2) || 30);
const ticks = computed(() => dayTicks(props.axis, { worked: props.worked, breaks: props.breaks, now: props.now, step: step.value }));
const nowAt = computed(() => placeOn(props.axis, props.now));
const shown = computed(() => props.now >= props.axis.from && props.now <= props.axis.to);
const clock = (minutes) => formatClock(new Date(2026, 0, 1, 0, minutes).toISOString());
const hours = computed(() => hoursOn(props.axis, width.value > 520 ? 12 : 6)
    .map((hour) => ({ hour, at: placeOn(props.axis, hour * 60), says: clock(hour * 60).replace(/:00/, '') }))
    // An hour makes room for the clock.
    .filter((mark) => mark.at < 99 && (!shown.value || (Math.abs(mark.at - nowAt.value) / 100) * width.value > 46)));
</script>

<template>
    <div ref="root" class="ruler" aria-hidden="true">
        <div class="ticks"><i v-for="(tick, index) in ticks" :key="tick.at" :class="[tick.kind, { hour: tick.hour, live: live && tick.now }]" :style="{ '--at': index }" /></div>
        <span v-if="shown" class="now" :style="{ left: `${nowAt}%` }" />
        <div class="hours">
            <span v-for="mark in hours" :key="mark.hour" :style="{ left: `${mark.at}%` }" :class="{ first: mark.at < 3 }">{{ mark.says }}</span>
            <strong v-if="shown" :style="{ left: `clamp(26px, ${nowAt}%, calc(100% - 26px))` }">{{ clock(now) }}</strong>
        </div>
    </div>
</template>

<style scoped>
.ruler { position: relative; }

.ticks {
    display: flex;
    align-items: flex-end;
    height: 46px;
}

.ticks i {
    flex: 1 1 0;
    height: 18px;
    transform-origin: bottom;
    animation: rise 0.5s var(--curve-out) calc(var(--at) * 7ms) both;
}

.ticks i::before {
    display: block;
    width: 2.5px;
    height: 100%;
    border-radius: 2px;
    background: var(--pine-dim);
    content: "";
}

.ticks .hour { height: 26px; }
.ticks .gone::before { opacity: 0.6; }
.ticks .rest { height: 10px; }
.ticks .rest::before { background: var(--pause); opacity: 0.75; }
.ticks .work { height: 38px; }
.ticks .work.hour { height: 46px; }

.ticks .work::before {
    background: linear-gradient(to top, color-mix(in srgb, var(--lumen) 45%, transparent), var(--lumen));
    box-shadow: 0 0 10px color-mix(in srgb, var(--lumen) 40%, transparent);
}

.ticks .live::before { animation: breathe 2.2s ease-in-out infinite; }

.now {
    position: absolute;
    top: -8px;
    bottom: 22px;
    width: 1px;
    background: linear-gradient(to top, rgba(255, 255, 255, 0.9), rgba(255, 255, 255, 0.15));
}

.now::after {
    position: absolute;
    bottom: -3px;
    left: -3px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #ffffff;
    box-shadow: 0 0 0 4px rgba(255, 255, 255, 0.18);
    content: "";
}

.hours {
    position: relative;
    height: 24px;
    color: var(--pine-muted);
    font-size: var(--type-sm);
}

.hours > * {
    position: absolute;
    bottom: 0;
    transform: translateX(-50%);
    line-height: 16px;
    white-space: nowrap;
}

.hours .first { transform: none; }
.hours strong { color: var(--pine-ink); }

@keyframes rise {
    from { opacity: 0; transform: scaleY(0.2); }
}

@keyframes breathe {
    50% { opacity: 0.35; }
}
</style>
