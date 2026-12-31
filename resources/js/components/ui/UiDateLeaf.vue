<script setup>
/**
 * A day as a leaf of a calendar: the month above, the day under it. For a row that is about a date,
 * so that a list of them can be read down its left side. It takes a date as the API writes it.
 */
import { computed } from 'vue';

const props = defineProps({
    // 2026-12-31
    date: { type: String, required: true },
    // Today or a day that is running: the leaf is filled.
    now: { type: Boolean, default: false },
});

const parts = computed(() => {
    const [year, month, day] = props.date.slice(0, 10).split('-').map(Number);
    // Noon, so that no time zone turns it into the day before.
    const date = new Date(year, (month || 1) - 1, day || 1, 12);

    return {
        month: new Intl.DateTimeFormat(undefined, { month: 'short' }).format(date),
        day: day || '',
    };
});
</script>

<template>
    <span class="leaf" :class="{ now }" aria-hidden="true">
        <span>{{ parts.month }}</span>
        <strong>{{ parts.day }}</strong>
    </span>
</template>

<style scoped>
.leaf {
    display: grid;
    flex: none;
    justify-items: center;
    width: 42px;
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: 10px;
    background: var(--surface);
    line-height: 1;
}

.leaf span {
    width: 100%;
    padding: 3px 0;
    background: var(--surface-3);
    color: var(--muted-strong);
    font-size: 0.62rem;
    font-weight: 650;
    text-align: center;
}

.leaf strong {
    padding: 4px 0 5px;
    color: var(--ink);
    font-family: var(--font-display);
    font-size: 1.05rem;
    font-weight: 650;
    font-variant-numeric: tabular-nums;
}

.leaf.now {
    border-color: color-mix(in srgb, var(--primary) 45%, var(--line));
}

.leaf.now span {
    background: var(--primary);
    color: #fff;
}

.app-dark .leaf.now span {
    color: #022620;
}
</style>
