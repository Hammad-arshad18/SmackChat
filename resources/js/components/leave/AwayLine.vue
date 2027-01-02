<script setup>
/**
 * Who is away in the next weeks: everyone under each other on one line of days, as FloorLine has the hours,
 * so that two who are gone at once are seen together. The type and the dates, nothing more.
 */
import { computed } from 'vue';
import { dayAfter, mondaysAhead, placeAhead } from '@/lib/ahead';
import { leaveDates } from '@/lib/leave';

const props = defineProps({
    // { user_id, type, from, until, half }
    rows: { type: Array, required: true },
    personOf: { type: Function, required: true },
    today: { type: String, required: true },
    span: { type: Number, default: 30 },
});

/** A person has one line, also with two kinds of leave on it. Whoever is away first is on top. */
const people = computed(() => {
    const byPerson = new Map();

    [...props.rows].sort((a, b) => a.from.localeCompare(b.from)).forEach((row) => {
        const place = placeAhead(row, props.today, props.span);
        const entry = byPerson.get(row.user_id) || { id: row.user_id, person: props.personOf(row.user_id), stretches: [] };
        if (place) entry.stretches.push({ ...row, place });
        byPerson.set(row.user_id, entry);
    });

    return [...byPerson.values()].filter((entry) => entry.stretches.length);
});
/** The one date a phone has room for beside today. */
const middle = computed(() => marks.value.find((mark) => mark.at >= 45));
const marks = computed(() => mondaysAhead(props.today, props.span).map((day) => ({
    day,
    at: (day / props.span) * 100,
    text: new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short' }).format(new Date(`${dayAfter(props.today, day)}T12:00:00`)),
})));
</script>

<template>
    <div class="away-wrap">
        <div class="away">
            <div class="scale">
                <span class="name">Name</span>
                <span class="axis" aria-hidden="true"><strong>Today</strong><span v-for="mark in marks.filter((mark) => mark.at > 9 && mark.at < 96)" :key="mark.day" :class="{ close: mark !== middle }" :style="{ left: `${mark.at}%` }">{{ mark.text }}</span></span>
                <span class="dates">Dates</span>
            </div>
            <ul>
                <li v-for="entry in people" :key="entry.id">
                    <span class="name"><PersonAvatar :person="entry.person" /><span>{{ entry.person?.name }}<small v-for="row in entry.stretches" :key="row.from" aria-hidden="true">{{ row.type }}, {{ leaveDates(row.from, row.until, row.half) }}</small></span></span>
                    <span class="axis" aria-hidden="true">
                        <span v-for="mark in marks" :key="mark.day" class="week" :style="{ left: `${mark.at}%` }" />
                        <span v-for="row in entry.stretches" :key="row.from" class="gone" :class="{ half: row.half }" :style="{ left: `${row.place.left}%`, width: `calc(${row.place.width}% - 2px)` }" :title="row.type">{{ row.place.width > 9 ? row.type : '' }}</span>
                    </span>
                    <span class="dates"><span v-for="row in entry.stretches" :key="row.from">{{ leaveDates(row.from, row.until, row.half) }}<small>{{ row.type }}</small></span></span>
                </li>
            </ul>
        </div>
    </div>
</template>

<style scoped>
.away-wrap { overflow-x: auto; }
.away { min-width: 640px; }

ul {
    margin: 0;
    padding: 0;
    list-style: none;
}

.scale,
li {
    display: flex;
    align-items: center;
    padding: 0 var(--row-edge, 16px);
    border-bottom: 1px solid var(--line-soft);
}

.scale {
    height: 30px;
    border-bottom-color: var(--line);
    background: var(--surface-2);
    color: var(--muted);
    font-size: var(--type-sm);
}

.scale .axis { height: 18px; }

.scale .axis > * {
    position: absolute;
    white-space: nowrap;
    transform: translateX(-50%);
}

.scale .axis strong { left: 0; color: var(--ink); transform: none; }

li { min-height: 46px; }
li:last-child { border-bottom: 0; }

.name {
    display: flex;
    flex: none;
    align-items: center;
    gap: 9px;
    width: 172px;
    padding-right: 12px;
}

li .name { font-weight: 500; }

.name > span:last-child {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.name small { display: none; }

.axis {
    position: relative;
    flex: 1;
    align-self: stretch;
    min-width: 0;
}

.scale .axis { align-self: center; }
li .axis { border-left: 1px solid var(--now); }

.dates {
    display: grid;
    flex: none;
    gap: 4px;
    width: 196px;
    padding: 5px 0 5px 20px;
}

.dates small { display: block; color: var(--muted); font-size: var(--type-sm); }

.week {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 1px;
    background: var(--line-soft);
}

.gone {
    position: absolute;
    top: calc(50% - 10px);
    height: 20px;
    min-width: 4px;
    overflow: hidden;
    padding-left: 8px;
    border-radius: var(--radius-xs);
    background: var(--leave-soft);
    color: var(--leave-ink);
    font-size: var(--type-sm);
    font-weight: 500;
    line-height: 20px;
    white-space: nowrap;
}

/* Half a day is half as high, at the bottom for an afternoon and a morning alike: the dates say which. */
.gone.half { top: 50%; height: 10px; }

/* On a phone the dates stand under the name, and the line keeps what is left. */
@media (max-width: 700px) {
    .away { min-width: 0; }
    .dates { position: absolute; width: 1px; height: 1px; overflow: hidden; padding: 0; clip-path: inset(50%); }
    .scale .dates, .scale .close { display: none; }
    li { position: relative; padding-block: 8px; }
    li .axis { min-height: 46px; margin-block: -8px; }
    .name { width: 58%; }

    .name small {
        display: block;
        color: var(--muted);
        font-size: var(--type-sm);
        font-weight: 400;
        white-space: normal;
    }

    .gone { padding: 0; color: transparent; }
}
</style>
