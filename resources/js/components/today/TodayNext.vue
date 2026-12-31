<script setup>
/** The office today: its hours, whether it is open, and the next holiday. */
import { formatFullDay } from '@/time';

defineProps({
    // The hours of the office as they are written everywhere, with the time zone.
    hours: { type: String, default: '' },
    // `today` of the schedule: office_open, holiday, non_working_day.
    today: { type: Object, default: null },
    holiday: { type: Object, default: null },
    slug: { type: String, required: true },
});
</script>

<template>
    <section class="next">
        <header class="card-head">
            <div>
                <p class="card-kicker">Next up</p>
                <h2>{{ today?.office_open ? 'Office open today' : 'No office hours today' }}</h2>
            </div>
            <RouterLink :to="`/w/${slug}/hours`" class="icon-btn ghost" aria-label="Edit schedule"><i class="pi pi-pencil" aria-hidden="true" /></RouterLink>
        </header>

        <ul class="next-list">
            <li>
                <span class="next-mark"><i class="pi pi-clock" aria-hidden="true" /></span>
                <span><strong>{{ hours }}</strong><small>Working window</small></span>
            </li>
            <li>
                <span class="next-mark" :class="{ open: today?.office_open }"><i class="pi pi-building" aria-hidden="true" /></span>
                <span>
                    <strong>{{ today?.office_open ? 'Open now' : 'Closed' }}</strong>
                    <small>{{ today?.holiday || (today?.non_working_day ? 'Outside the working week' : 'Standard week') }}</small>
                </span>
            </li>
            <li>
                <span class="next-mark sun"><i class="pi pi-sun" aria-hidden="true" /></span>
                <span>
                    <strong>{{ holiday ? holiday.name : 'No holiday scheduled' }}</strong>
                    <small>{{ holiday ? formatFullDay(holiday.date) : 'Add one in the schedule' }}</small>
                </span>
            </li>
        </ul>

        <div class="next-actions">
            <Button as="router-link" :to="`/w/${slug}/members`" label="People" icon="pi pi-users" severity="secondary" outlined size="small" />
            <Button as="router-link" :to="`/w/${slug}/hours`" label="Schedule" icon="pi pi-calendar" severity="secondary" outlined size="small" />
        </div>
    </section>
</template>

<style scoped>
.next {
    display: flex;
    flex-direction: column;
}

.next-list {
    display: grid;
    margin: 0;
    padding: 0;
    list-style: none;
}

.next-list li {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 9px 0;
    border-bottom: 1px solid var(--line);
}

.next-list li:last-child {
    border-bottom: 0;
}

.next-mark {
    display: grid;
    flex: none;
    place-items: center;
    width: 28px;
    height: 28px;
    border-radius: 9px;
    background: var(--surface-2);
    color: var(--muted-strong);
    font-size: 0.76rem;
}

.next-mark.open {
    background: var(--primary-soft);
    color: var(--primary);
}

.next-mark.sun {
    background: color-mix(in srgb, var(--citrus) 20%, var(--surface));
    color: #9a6400;
}

.app-dark .next-mark.sun {
    color: var(--citrus);
}

.next-list li > span:last-child {
    display: grid;
    gap: 1px;
    min-width: 0;
}

.next-list strong {
    color: var(--ink);
    font-size: 0.82rem;
    font-weight: 650;
    line-height: 1.3;
}

.next-list small {
    color: var(--muted);
    font-size: 0.74rem;
    line-height: 1.35;
}

.next-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: auto;
    padding-top: 10px;
}

.next-actions :deep(.p-button) {
    text-decoration: none;
}

/* Beside the week on a middle-sized screen the three lines lie next to each other. */
@media (min-width: 861px) and (max-width: 1240px) {
    .next-list {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

    .next-list li {
        padding: 6px 10px;
        border-right: 1px solid var(--line);
        border-bottom: 0;
    }

    .next-list li:first-child {
        padding-left: 0;
    }

    .next-list li:last-child {
        border-right: 0;
    }
}
</style>
