<script setup>
/**
 * This person's week: a stack of ticks for each day, a line at a standard day, and what the week and the month
 * come to. Today works the figures out and passes them in. This only draws them.
 */
import UiPanel from '@/components/ui/UiPanel.vue';
import { minutesLabel } from '@/time';

defineProps({
    // label, number, minutes, height (percent of the chart) and isToday, for each day.
    bars: { type: Array, required: true },
    // How high a standard day reaches in the chart, in percent.
    standard: { type: Number, default: 100 },
    days: { type: Number, required: true },
    overtime: { type: Number, required: true },
    month: { type: Number, required: true },
    slug: { type: String, required: true },
});

/** The ticks of a day from the bottom up. The tallest day fills the chart, which is what `height` is of. */
const ROWS = 20;
const stack = (bar) => Array.from({ length: ROWS }, (_, index) => bar.minutes > 0 && index < Math.max(1, Math.round((bar.height / 100) * ROWS)));
</script>

<template>
    <UiPanel title="Your week">
        <template #actions><RouterLink :to="`/w/${slug}/attendance`" class="text-link">Attendance</RouterLink></template>
        <div class="week">
            <div class="chart" :style="{ '--standard': `${Math.round(standard * 1.17)}px` }">
                <div v-for="bar in bars" :key="bar.label" v-tooltip.top="`${bar.label}, ${minutesLabel(bar.minutes)}`" class="day" :class="{ today: bar.isToday }">
                    <div class="stack" aria-hidden="true"><i v-for="(full, index) in stack(bar)" :key="index" :class="{ lit: full }" /></div>
                    <span class="label">{{ bar.label }} <strong>{{ bar.number }}</strong><span class="sr-only">, {{ minutesLabel(bar.minutes) }}</span></span>
                </div>
            </div>
            <dl class="facts">
                <div><dt>Days with hours</dt><dd>{{ days }}</dd></div>
                <div><dt>Overtime</dt><dd>{{ minutesLabel(overtime) }}</dd></div>
                <div><dt>This month</dt><dd>{{ minutesLabel(month) }}</dd></div>
            </dl>
        </div>
    </UiPanel>
</template>

<style scoped>
.week {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: 16px 36px;
}

.chart {
    position: relative;
    display: grid;
    flex: 1 1 300px;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 10px;
}

/* Where a standard day ends. A stack is 117px high and the labels under it take 28px. */
.chart::before {
    position: absolute;
    right: 0;
    bottom: calc(28px + var(--standard));
    left: 0;
    z-index: 1;
    border-top: 1px dashed var(--faint);
    content: "";
}

.stack {
    display: flex;
    flex-direction: column-reverse;
    gap: 3px;
}

.stack i {
    height: 3px;
    border-radius: 2px;
    background: var(--bar-track);
}

.stack .lit { background: var(--bar); }
.today .stack .lit { background: linear-gradient(90deg, var(--bar), var(--lumen)); }

.label {
    display: block;
    height: 28px;
    padding-top: 9px;
    color: var(--muted);
    font-size: var(--type-sm);
    text-align: center;
    white-space: nowrap;
}

.label strong { font-weight: 500; }
.today .label { color: var(--ink); font-weight: 600; }
.facts { flex: 0 1 200px; padding-bottom: 14px; }
.facts > div { padding: 4px 0; }

@media (max-width: 480px) {
    .facts { flex-basis: 100%; padding: 0; }
}
</style>
