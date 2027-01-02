<script setup>
/**
 * A month as a calendar: the hours of each day with a bar against a full one. The colour of a day says what it
 * was: amber for less than a full day, red for a working day without hours, blue for leave, pink for a holiday
 * and stripes for a day off, each with its word. A press opens the day beside it.
 */
import { computed } from 'vue';
import { DAY_KINDS } from '@/lib/attendance';
import { minutesLabel } from '@/time';

const props = defineProps({
    // null for the days before the first, else { date, day, kind, label, minutes, full, overtime, people, short, leave, attention, text, today, live }
    cells: { type: Array, required: true },
    // Minutes of a full day.
    standard: { type: Number, default: 480 },
    // The day that is open beside it.
    chosen: { type: String, default: '' },
    busy: { type: Boolean, default: false },
});
defineEmits(['pick']);

const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
/** 7:05, so that the hours of a week stand under each other. */
const short = (minutes) => `${Math.floor(minutes / 60)}:${String(minutes % 60).padStart(2, '0')}`;

const weeks = computed(() => {
    const days = props.cells.map((cell) => {
        if (!cell) return null;
        // Of everyone's month a day shows what each of them worked, on average.
        const minutes = Math.round(cell.people ? cell.minutes / cell.people : cell.minutes);
        const full = Math.max(cell.full || props.standard, 60);
        const most = Math.max(minutes, full);
        // On a day off all of it is overtime.
        const over = cell.overtime ?? Math.max(minutes - full, 0);

        return { ...cell, few: cell.short > 0, hours: minutes ? short(minutes) : '', normal: (Math.max(minutes - over, 0) / most) * 100, over: (over / most) * 100 };
    });
    while (days.length % 7) days.push(null);

    return Array.from({ length: days.length / 7 }, (_, index) => days.slice(index * 7, index * 7 + 7));
});

/** What the colours on the screen mean, and how many days have each. */
const kinds = computed(() => Object.entries(DAY_KINDS)
    .map(([kind, label]) => ({ kind, label, days: props.cells.filter((cell) => cell?.kind === kind).length }))
    .filter((entry) => entry.days));
</script>

<template>
    <div class="month">
        <table :aria-busy="busy || undefined">
            <thead><tr><th v-for="day in WEEKDAYS" :key="day" scope="col" :aria-label="day">{{ day.slice(0, 3) }}</th></tr></thead>
            <tbody>
                <tr v-for="(week, index) in weeks" :key="index">
                    <td v-for="(day, place) in week" :key="place" :class="[day?.kind, { few: day?.few, today: day?.today, chosen: day && day.date === chosen }]">
                        <button v-if="day" type="button" :aria-label="day.text" :aria-current="day.today ? 'date' : undefined" :aria-pressed="day.date === chosen" :title="day.text" @click="$emit('pick', day)">
                            <span class="top"><span class="date">{{ day.day }}</span><i v-if="day.attention" class="attention" /><span v-if="day.today" class="word">Today</span><span v-if="day.people" class="count">{{ day.people }} in</span></span>
                            <span v-if="day.label" class="says"><span>{{ day.label }}</span></span>
                            <span v-if="day.hours" class="hours">{{ day.hours }}<small v-if="day.live">so far</small></span>
                            <span v-if="day.hours" class="track"><i :style="{ width: `${day.normal}%` }" /><i v-if="day.over" class="over" :style="{ width: `${day.over}%` }" /></span>
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p class="legend">
            <span><i />{{ cells.some((cell) => cell?.people) ? 'Hours of a person, on average' : 'Worked' }}, a full bar is {{ minutesLabel(standard) }}</span>
            <span v-if="weeks.some((week) => week.some((day) => day?.over))"><i class="over" />Overtime</span>
            <span v-for="entry in kinds" :key="entry.kind"><i class="tile" :class="entry.kind" />{{ entry.label }}, {{ entry.days }} {{ entry.days === 1 ? 'day' : 'days' }}</span>
            <span v-if="cells.some((cell) => cell?.attention)"><i class="attention" />Needs a look</span>
        </p>
    </div>
</template>

<style scoped>
.month { container-type: inline-size; padding: 0 calc(var(--edge) - 6px); }

table {
    width: 100%;
    border-collapse: separate;
    border-spacing: 6px;
    table-layout: fixed;
}

th {
    height: 22px;
    padding: 0 12px;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
    text-align: left;
}

td {
    height: 94px;
    padding: 0;
    border-radius: 14px;
    background: var(--surface-2);
    vertical-align: top;
    transition: background var(--motion-fast) ease;
}

td:empty { background: none; }
.off { background: repeating-linear-gradient(135deg, var(--surface-3) 0 5px, transparent 5px 11px); }
.short { background: var(--warn-soft); }
.absent { background: var(--danger-soft); }
.leave { background: var(--leave-soft); }
.holiday { background: var(--holiday-soft); }
td.chosen { background: var(--selected); box-shadow: inset 0 0 0 1.5px var(--primary); }

button {
    display: flex;
    flex-direction: column;
    width: 100%;
    height: 94px;
    padding: 9px 12px 11px;
    overflow: hidden;
    border: 0;
    border-radius: inherit;
    background: none;
    color: var(--text);
    font: inherit;
    text-align: left;
    cursor: pointer;
}

td:not(.chosen) button:hover { background: var(--hover-strong); }
button:focus-visible { outline-offset: -2px; }

.top {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.count { margin-left: auto; }
.today:is(.live, .worked, .empty) { background: var(--primary-soft); }

.today .date {
    margin: -2px 0 -2px -6px;
    padding: 1px 7px;
    border-radius: 10px;
    background: var(--primary);
    color: var(--on-primary);
    font-weight: 600;
}

.attention {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--warn);
}

/* What the day was, in a word. */
.says {
    display: flex;
    margin-top: 2px;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
    line-height: 18px;
}

.says > span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.short .says, .unclear .says, .few:not(.holiday, .off) .says { color: var(--warn-ink); }
.absent .says { color: var(--danger-ink); }
.leave .says { color: var(--leave-ink); }
.holiday .says { color: var(--holiday-ink); }

.hours {
    margin-top: auto;
    font-size: var(--type-lg);
    font-weight: 550;
    letter-spacing: -0.025em;
    line-height: 1.3;
}

.hours small { margin-left: 6px; color: var(--muted); font-size: var(--type-sm); font-weight: 400; letter-spacing: 0; }

.track {
    display: flex;
    flex: none;
    height: 10px;
    margin-top: 5px;
    overflow: hidden;
    background: var(--bar-track);
    /* Cut into ticks: time is drawn that way everywhere. */
    mask: repeating-linear-gradient(90deg, #000 0 3px, transparent 3px 5px);
}

.track i { background: var(--bar); }
.short .track i { background: var(--warn); }
.track i.over { background: var(--bar-over); }

.legend {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 18px;
    padding: 8px 6px 0;
    color: var(--muted);
    font-size: var(--type-sm);
}

.legend span {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

.legend i { width: 13px; height: 10px; background: var(--bar); mask: repeating-linear-gradient(90deg, #000 0 3px, transparent 3px 5px); }
.legend i.over { background: var(--bar-over); }
.legend i.tile { width: 14px; height: 14px; border-radius: 4px; mask: none; box-shadow: inset 0 0 0 1px var(--line); }
.legend i.off { background: repeating-linear-gradient(135deg, var(--surface-4) 0 2px, transparent 2px 5px); }
.legend i.short { background: var(--warn-soft); }
.legend i.absent { background: var(--danger-soft); }
.legend i.leave { background: var(--leave-soft); }
.legend i.holiday { background: var(--holiday-soft); }
.legend i.attention { width: 7px; height: 7px; mask: none; border-radius: 50%; background: var(--warn); }

/* No room for words in a day: a line in its colour stands for them, and the panel has them. */
@container (max-width: 640px) {
    table { border-spacing: 3px; }
    td { height: 70px; border-radius: 10px; }
    button { height: 70px; padding: 5px 5px 7px; }
    th { padding: 0 5px; }
    .hours { font-size: var(--type-base); }
    .count, .word, .hours small { display: none; }
    .says { height: 4px; margin-top: 3px; border-radius: 2px; background: var(--faint); }
    .says > span { width: 0; }
    .short .says, .unclear .says { background: var(--warn); }
    .absent .says { background: var(--danger); }
    .leave .says { background: var(--leave); }
    .holiday .says { background: var(--holiday); }
    .off .says { background: none; }
}

@media (max-width: 700px) {
    .month { padding: 0 11px; }
}
</style>
