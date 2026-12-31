<script setup>
/**
 * One day of one person on a line of hours, as the lines of FloorLine: the hours of the office behind it,
 * what was worked, and the breaks when the day has its punches. In a table every row has the same hours, so
 * that two days can be compared; `scale` writes the hours under it and fits them to the day.
 */
import { computed } from 'vue';
import { clockMinutes, minutesInZone, workedSpans } from '@/lib/clock';
import { axisOf, breakSpans, hoursOn, placeOn, punchesOf, stretchOn } from '@/lib/floor';
import { formatClock, isoDateInZone } from '@/time';

const props = defineProps({
    row: { type: Object, required: true },
    start: { type: String, default: '09:00' },
    end: { type: String, default: '17:00' },
    zone: { type: String, default: undefined },
    scale: { type: Boolean, default: false },
});

const SAME = { from: 420, to: 1200 };
const office = computed(() => ({ start: clockMinutes(props.start) ?? 540, end: clockMinutes(props.end) ?? 1020 }));
/** Minutes since the midnight this day began with: what happened after the next one is past the end. */
const at = (iso) => minutesInZone(new Date(iso), props.zone) + (isoDateInZone(props.zone, iso) > props.row.work_date ? 1440 : 0);
const punches = computed(() => punchesOf(props.row, at));
const running = computed(() => ['open', 'on_break'].includes(props.row.status));
/** A day that was never ended has only its beginning. */
const until = computed(() => (running.value ? at(new Date().toISOString()) : (punches.value.at(-1)?.at ?? 0) + (props.row.missing_checkout ? 5 : 0)));
const worked = computed(() => workedSpans(punches.value, until.value));
const breaks = computed(() => breakSpans(punches.value, until.value));
const axis = computed(() => (props.scale ? axisOf(office.value, [...worked.value, ...breaks.value]) : SAME));
const hours = computed(() => hoursOn(axis.value, 5).map((hour) => ({ hour, at: placeOn(axis.value, hour * 60) })).filter((mark) => mark.at > 4 && mark.at < 96));
const hourName = (hour) => formatClock(new Date(2026, 0, 1, hour).toISOString()).replace(/:00/, '');
const placed = (span) => {
    const { left, width } = stretchOn(axis.value, span);

    return { left: `${left}%`, width: `${width}%` };
};
</script>

<template>
    <span class="day" :class="{ scale }" aria-hidden="true">
        <span class="line">
            <span class="office" :style="placed([office.start, office.end])" />
            <span v-for="(span, index) in breaks" :key="`rest-${index}`" class="rest" :style="placed(span)" />
            <span v-for="(span, index) in worked" :key="index" class="work" :class="{ cut: row.missing_checkout }" :style="placed(span)" />
        </span>
        <span v-if="scale" class="hours"><span v-for="mark in hours" :key="mark.hour" :style="{ left: `${mark.at}%` }">{{ hourName(mark.hour) }}</span></span>
    </span>
</template>

<style scoped>
.day {
    display: block;
    min-width: 96px;
}

.line {
    position: relative;
    display: block;
    height: 10px;
    /* Cut into ticks, as time is everywhere. */
    mask: repeating-linear-gradient(90deg, #000 0 3px, transparent 3px 5px);
}

.scale .line { height: 19px; mask: none; }

.line > span {
    position: absolute;
    top: 0;
    bottom: 0;
    min-width: 2px;
    border-radius: 3px;
}

.office { background: var(--bar-track); }
.rest { background: var(--bar-rest); }
.work { background: var(--bar); }
.work.cut { background: var(--danger); }

.hours {
    position: relative;
    display: block;
    height: 18px;
    margin-top: 4px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.hours > span {
    position: absolute;
    transform: translateX(-50%);
    white-space: nowrap;
}
</style>
