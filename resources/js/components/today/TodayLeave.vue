<script setup>
/** What this person has left of each kind of leave this year. The Leave page has the rest. */
import { leftLabel } from '@/lib/leave';

defineProps({
    balances: { type: Array, required: true },
    slug: { type: String, required: true },
});

// How much of what there was to take is still there, in percent.
const share = (row) => Math.max(0, Math.min(100, (row.remaining / (row.quota + row.carried || 1)) * 100));
</script>

<template>
    <section>
        <header class="card-head">
            <div>
                <p class="card-kicker">Your leave</p>
                <h2>What you have left this year</h2>
            </div>
            <RouterLink :to="`/w/${slug}/leave`" class="text-link">Ask for leave <i class="pi pi-arrow-right" aria-hidden="true" /></RouterLink>
        </header>
        <ul class="balances">
            <li v-for="row in balances" :key="row.type_id">
                <span class="balance-name">{{ row.name }}</span>
                <strong>{{ leftLabel(row) }}</strong>
                <span v-if="row.remaining !== null" class="balance-bar" aria-hidden="true"><span :style="{ width: `${share(row)}%` }" /></span>
                <small>{{ row.used }} used<template v-if="row.pending"> · {{ row.pending }} waiting for an answer</template></small>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.balances {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 210px), 1fr));
    gap: 18px 28px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.balances li {
    display: grid;
    align-content: start;
    gap: 4px;
    min-width: 0;
    max-width: 340px;
}

.balance-name,
.balances small {
    color: var(--muted);
    font-size: 0.76rem;
}

.balances strong {
    color: var(--ink);
    font-family: var(--font-display);
    font-size: 1.2rem;
    font-weight: 650;
    font-variant-numeric: tabular-nums;
    letter-spacing: -0.03em;
}

.balance-bar {
    height: 6px;
    margin: 3px 0;
    overflow: hidden;
    border-radius: 99px;
    background: var(--surface-3);
}

.balance-bar > span {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: var(--primary);
}
</style>
