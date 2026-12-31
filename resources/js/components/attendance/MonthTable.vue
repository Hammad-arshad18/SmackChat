<script setup>
/**
 * A month as a calendar: the hours of each day with a bar against a full one, blue for leave and an amber
 * dot where something needs a look. A press opens the day beside it.
 */
import { computed } from 'vue';
import { minutesLabel } from '@/time';

const props = defineProps({
    // null for the days before the first, else { date, day, minutes, people, leave: { label, half }, attention, text, weekend, today, live }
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
        const full = Math.max(props.standard, 60);
        const most = Math.max(minutes, full);

        return { ...cell, short: minutes ? short(minutes) : '', normal: (Math.min(minutes, full) / most) * 100, over: (Math.max(minutes - full, 0) / most) * 100 };
    });
    while (days.length % 7) days.push(null);

    return Array.from({ length: days.length / 7 }, (_, index) => days.slice(index * 7, index * 7 + 7));
});
</script>

<template>
    <div class="month">
        <table :aria-busy="busy || undefined">
            <thead><tr><th v-for="day in WEEKDAYS" :key="day" scope="col" :aria-label="day">{{ day.slice(0, 3) }}</th></tr></thead>
            <tbody>
                <tr v-for="(week, index) in weeks" :key="index">
                    <td v-for="(day, place) in week" :key="place" :class="{ off: day?.weekend && !day.minutes, today: day?.today, chosen: day && day.date === chosen }">
                        <button v-if="day" type="button" :aria-label="day.text" :aria-current="day.today ? 'date' : undefined" :aria-pressed="day.date === chosen" :title="day.text" @click="$emit('pick', day)">
                            <span class="top"><span class="date">{{ day.day }}</span><i v-if="day.attention" class="attention" /><span v-if="day.people" class="count">{{ day.people }} in</span></span>
                            <span v-if="day.leave" class="leave"><span>{{ day.leave.label }}</span></span>
                            <span v-if="day.short" class="hours">{{ day.short }}<small v-if="day.live">so far</small></span>
                            <span v-if="day.short" class="track"><i :style="{ width: `${day.normal}%` }" /><i v-if="day.over" class="over" :style="{ width: `${day.over}%` }" /></span>
                        </button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p class="legend">
            <span><i />{{ cells.some((cell) => cell?.people) ? 'Hours of a person, on average' : 'Worked' }}, a full bar is {{ minutesLabel(standard) }}</span>
            <span v-if="weeks.some((week) => week.some((day) => day?.over))"><i class="over" />Overtime</span>
            <span v-if="cells.some((cell) => cell?.leave)"><i class="leave" />Leave</span>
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
.off { background: repeating-linear-gradient(135deg, var(--surface-2) 0 6px, transparent 6px 12px); }
.off .date { opacity: 0.7; }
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
.today { background: var(--primary-soft); }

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

.leave > span {
    display: block;
    width: fit-content;
    max-width: 100%;
    margin-top: 4px;
    padding: 0 6px;
    overflow: hidden;
    border-radius: var(--radius-xs);
    background: var(--leave-soft);
    color: var(--leave-ink);
    font-size: var(--type-sm);
    font-weight: 500;
    line-height: 18px;
    text-overflow: ellipsis;
    white-space: nowrap;
}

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
.track .over { background: var(--bar-over); }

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
.legend i.leave { border-radius: 3px; mask: none; background: var(--leave-soft); }
.legend i.attention { width: 7px; height: 7px; mask: none; border-radius: 50%; background: var(--warn); }

/* No room for words in a day: the type of leave and how many were in are in the panel. */
@container (max-width: 640px) {
    table { border-spacing: 3px; }
    td { height: 70px; border-radius: 10px; }
    button { height: 70px; padding: 5px 5px 7px; }
    th { padding: 0 5px; }
    .hours { font-size: var(--type-base); }
    .count, .hours small { display: none; }
    .leave > span { width: 100%; height: 4px; margin-top: 2px; padding: 0; border-radius: 2px; background: var(--leave); color: transparent; }
}

@media (max-width: 700px) {
    .month { padding: 0 11px; }
}
</style>
