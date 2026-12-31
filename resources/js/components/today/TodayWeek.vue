<script setup>
/**
 * This person's week: what they worked against what the week asks, and a bar for each day.
 * The dashed line is a standard day. Today's bar is amber, like the hand of the clock.
 * Today works the figures out and passes them in. This only draws them.
 */
import { onMounted, ref } from 'vue';
import { minutesLabel } from '@/time';

defineProps({
    // label, number, minutes, height (percent of the chart) and isToday, for each day.
    bars: { type: Array, required: true },
    worked: { type: Number, required: true },
    expected: { type: Number, required: true },
    progress: { type: Number, required: true },
    // How high a standard day reaches in the chart, in percent.
    standard: { type: Number, default: 100 },
    days: { type: Number, required: true },
    overtime: { type: Number, required: true },
    month: { type: Number, required: true },
    slug: { type: String, required: true },
});

// The bars rise once, when the card comes on the screen.
const risen = ref(false);
onMounted(() => requestAnimationFrame(() => { risen.value = true; }));
</script>

<template>
    <section class="week">
        <header class="card-head">
            <div>
                <p class="card-kicker">This week</p>
                <h2>{{ minutesLabel(worked) }} <span class="week-of">of {{ minutesLabel(expected) }}</span></h2>
            </div>
            <span class="week-share">{{ progress }}%</span>
        </header>

        <div class="week-line" role="progressbar" :aria-valuenow="progress" aria-valuemin="0" aria-valuemax="100" aria-label="This week's hours">
            <span :style="{ width: `${risen ? progress : 0}%` }" />
        </div>

        <div class="week-chart" :style="{ '--standard': `${standard}%` }">
            <span class="week-standard" aria-hidden="true" />
            <div v-for="bar in bars" :key="bar.label" v-tooltip.top="`${bar.label} · ${minutesLabel(bar.minutes)}`" class="week-day" :class="{ today: bar.isToday }">
                <div class="week-track">
                    <span class="week-bar" :class="{ filled: bar.minutes > 0 }" :style="{ height: `${risen ? bar.height : 0}%` }" />
                </div>
                <span class="week-label">{{ bar.label }}</span>
                <span class="week-number">{{ bar.number }}</span>
            </div>
        </div>

        <dl class="week-foot">
            <div><dt>Days with hours</dt><dd>{{ days }}</dd></div>
            <div><dt>Overtime</dt><dd>{{ minutesLabel(overtime) }}</dd></div>
            <div><dt>This month</dt><dd>{{ minutesLabel(month) }}</dd></div>
        </dl>
        <RouterLink :to="`/w/${slug}/attendance`" class="text-link week-more">Attendance <i class="pi pi-arrow-right" aria-hidden="true" /></RouterLink>
    </section>
</template>

<style scoped>
.week {
    display: flex;
    flex-direction: column;
}

.week-of {
    color: var(--muted);
    font-weight: 500;
}

.week-share {
    flex: none;
    padding: 3px 8px;
    border-radius: 7px;
    background: var(--primary-soft);
    color: var(--primary-strong);
    font-size: 0.74rem;
    font-weight: 650;
    font-variant-numeric: tabular-nums;
}

.app-dark .week-share {
    color: var(--primary);
}

.week-line {
    height: 6px;
    overflow: hidden;
    border-radius: 99px;
    background: var(--surface-3);
}

.week-line span {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: var(--primary);
    transition: width 0.7s cubic-bezier(0.22, 1, 0.36, 1);
}

.week-chart {
    position: relative;
    display: grid;
    flex: 1;
    grid-template-columns: repeat(7, minmax(0, 1fr));
    gap: 6px;
    min-height: 132px;
    margin-top: 16px;
}

/* Where a standard day ends. The labels under the bars take 34px of the height. */
.week-standard {
    position: absolute;
    right: 0;
    bottom: calc(34px + (100% - 34px) * var(--standard) / 100);
    left: 0;
    border-top: 1px dashed var(--line-strong);
    pointer-events: none;
}

.week-day {
    display: grid;
    grid-template-rows: minmax(0, 1fr) 16px 14px;
    gap: 2px;
    justify-items: center;
    min-width: 0;
}

.week-track {
    display: flex;
    align-items: flex-end;
    width: 100%;
    height: 100%;
    overflow: hidden;
    border-radius: 8px;
    background: var(--surface-2);
}

.week-bar {
    width: 100%;
    border-radius: 8px;
    background: var(--surface-4);
    transition: height 0.7s cubic-bezier(0.22, 1, 0.36, 1);
}

.week-bar.filled {
    background: var(--primary);
}

.week-day.today .week-bar.filled {
    background: var(--now);
}

.week-day.today .week-track {
    box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--now) 55%, transparent);
}

.week-label {
    color: var(--muted);
    font-size: 0.7rem;
    font-weight: 600;
}

.week-day.today .week-label {
    color: var(--ink);
}

.week-number {
    color: var(--muted);
    font-size: 0.66rem;
    font-variant-numeric: tabular-nums;
}

.week-foot {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 10px;
    margin: 14px 0 0;
    padding-top: 12px;
    border-top: 1px solid var(--line);
}

.week-foot dt {
    color: var(--muted);
    font-size: 0.72rem;
}

.week-foot dd {
    margin: 2px 0 0;
    color: var(--ink);
    font-size: 0.92rem;
    font-weight: 650;
    font-variant-numeric: tabular-nums;
}

.week-more {
    align-self: flex-start;
    margin-top: 10px;
}

/* A class on <html> is written plainly: `:global()` would make the whole rule one for <html> itself. */
.reduce-motion .week-bar,
.reduce-motion .week-line span {
    transition: none;
}

@media (max-width: 480px) {
    .week-chart {
        min-height: 108px;
    }
}
</style>
