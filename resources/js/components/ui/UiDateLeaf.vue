<script setup>
/**
 * The day a row is about, before its words: the day large, the month under it. So a list of dates can
 * be read down its left side. It takes a date as the API writes it.
 */
import { computed } from 'vue';

const props = defineProps({
    // 2026-12-31
    date: { type: String, required: true },
    // Today, or a day that is running.
    now: { type: Boolean, default: false },
});

const parts = computed(() => {
    const [year, month, day] = props.date.slice(0, 10).split('-').map(Number);
    // Noon, so that no time zone turns it into the day before.
    const date = new Date(year, (month || 1) - 1, day || 1, 12);

    return { month: new Intl.DateTimeFormat(undefined, { month: 'short' }).format(date), day: day || '' };
});
</script>

<template>
    <span class="leaf" :class="{ now }" aria-hidden="true"><strong>{{ parts.day }}</strong>{{ parts.month }}</span>
</template>

<style scoped>
.leaf {
    flex: none;
    width: 40px;
    padding: 5px 0 6px;
    border-radius: 12px;
    background: var(--surface-3);
    color: var(--muted-strong);
    font-size: var(--type-xs);
    line-height: 1.15;
    text-align: center;
}

.leaf strong {
    display: block;
    color: var(--ink);
    font-size: 17px;
    letter-spacing: -0.03em;
}

.leaf.now { background: var(--primary-soft); }
.leaf.now,
.leaf.now strong { color: var(--primary); }
</style>
