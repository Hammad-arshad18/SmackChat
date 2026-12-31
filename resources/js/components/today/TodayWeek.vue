<script setup>
/**
 * This person's week: a bar for each day, a line at a standard day, and what the week and the month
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
</script>

<template>
    <UiPanel title="Your week">
        <template #actions><RouterLink :to="`/w/${slug}/attendance`" class="text-link">Attendance</RouterLink></template>
        <div class="week">
            <div class="chart" :style="{ '--standard': `${Math.round(standard * 0.88)}px` }">
                <div v-for="bar in bars" :key="bar.label" v-tooltip.top="`${bar.label}, ${minutesLabel(bar.minutes)}`" class="day" :class="{ today: bar.isToday }">
                    <div class="track"><span :class="{ filled: bar.minutes }" :style="{ height: `${bar.height}%` }" /></div>
                    <span class="label">{{ bar.label }} {{ bar.number }}</span>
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
    gap: 6px;
}

/* Where a standard day ends. The labels under the bars take 24px. */
.chart::before {
    position: absolute;
    right: 0;
    bottom: calc(24px + var(--standard));
    left: 0;
    border-top: 1px dashed var(--line-strong);
    content: "";
}

.track {
    display: flex;
    align-items: flex-end;
    height: 88px;
}

.track span {
    position: relative;
    width: 100%;
    border-radius: 2px;
    background: var(--bar-track);
}

.track .filled { background: var(--bar); }
.today .track .filled { background: var(--bar-soft); }

.label {
    display: block;
    height: 24px;
    padding-top: 6px;
    color: var(--muted);
    font-size: var(--type-sm);
    text-align: center;
    white-space: nowrap;
}

.today .label { color: var(--ink); font-weight: 500; }
.facts { flex: 0 1 200px; padding-bottom: 14px; }
.facts > div { padding: 4px 0; }

@media (max-width: 480px) {
    .facts { flex-basis: 100%; padding: 0; }
}
</style>
