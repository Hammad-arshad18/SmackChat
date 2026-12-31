<script setup>
/**
 * An amount of time out of a whole, as ticks: the hours of a day, the days of leave that are left. The
 * words beside it say the same, so a screen reader passes over it unless it is given a `label`.
 */
import { computed } from 'vue';
import { amountTicks } from '@/lib/ticks';

const props = defineProps({
    amount: { type: Number, required: true },
    whole: { type: Number, required: true },
    // No more ticks than this: with a larger whole each stands for more.
    most: { type: Number, default: 30 },
    label: { type: String, default: '' },
});
const ticks = computed(() => amountTicks(props.amount, props.whole, props.most));
</script>

<template>
    <span class="ticks" :role="label ? 'img' : undefined" :aria-label="label || undefined" :aria-hidden="label ? undefined : true">
        <i v-for="(full, index) in ticks" :key="index" :style="{ '--full': `${Math.round(full * 100)}%` }" />
    </span>
</template>

<style scoped>
.ticks {
    display: flex;
    align-items: stretch;
    gap: 3px;
    height: var(--tick-height, 14px);
}

i {
    flex: 1 1 0;
    min-width: 2px;
    max-width: var(--tick-width, 5px);
    border-radius: 2px;
    background: linear-gradient(to top, var(--tick, var(--bar)) var(--full), var(--tick-rest, var(--bar-track)) var(--full));
    transition: background var(--motion-base) ease;
}
</style>
