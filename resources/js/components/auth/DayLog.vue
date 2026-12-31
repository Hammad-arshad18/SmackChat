<script setup>
/** What happened on the day the dial shows, in the order it happened: chat and the clock in one list. */
import { clockText } from '@/lib/dayDial';

defineProps({
    now: { type: Number, required: true },
    day: { type: Object, required: true },
});
</script>

<template>
    <div class="day-log">
        <ol>
            <li v-for="event in day.events" :key="event.at" :class="{ done: event.at <= now }">
                <time>{{ clockText(event.at) }}</time>
                <i class="pi" :class="event.icon" aria-hidden="true" />
                <span>{{ event.text }}</span>
            </li>
        </ol>
        <p>An example day at {{ day.company }}. The hand is your time now.</p>
    </div>
</template>

<style scoped>
.day-log {
    display: grid;
    gap: var(--gap-4);
    min-width: 0;
}

ol {
    display: grid;
    gap: var(--gap-3);
    margin: 0;
    padding: 0;
    list-style: none;
}

li {
    display: grid;
    grid-template-columns: 3.1em 1.1rem minmax(0, 1fr);
    align-items: baseline;
    gap: var(--gap-3);
    color: rgba(238, 244, 241, 0.4);
    font-size: var(--type-base);
    line-height: 1.35;
    transition: color var(--motion-base) var(--curve-out);
}

li.done { color: #eef4f1; }

time {
    font-variant-numeric: tabular-nums;
    font-weight: 600;
}

i {
    font-size: 0.8rem;
    transition: color var(--motion-base) var(--curve-out);
}

li.done i { color: #2cc9a8; }

p {
    margin: 0;
    color: rgba(238, 244, 241, 0.45);
    font-size: var(--type-xs);
    line-height: 1.5;
}
</style>
