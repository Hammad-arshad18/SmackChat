<script setup>
/** A month of one person as a bar for each working day, darker where it was longer than a standard day, amber where shorter. */
import { computed } from 'vue';
import { formatDay, isoDate, minutesLabel } from '@/time';

const props = defineProps({
    // Days as the attendance API sends them.
    rows: { type: Array, required: true },
    // 2026-12
    month: { type: String, required: true },
    // The days of the week the office works, 1 for Monday to 7.
    workDays: { type: Array, default: () => [1, 2, 3, 4, 5] },
});

const days = computed(() => {
    const [year, month] = props.month.split('-').map(Number);
    const today = isoDate();
    const list = Array.from({ length: new Date(year, month, 0).getDate() }, (_, index) => {
        const date = new Date(year, month - 1, index + 1, 12);
        const iso = isoDate(date);
        const row = props.rows.find((one) => one.work_date === iso);
        const running = iso === today && row && row.status !== 'completed';

        return { iso, weekday: date.getDay() || 7, minutes: row?.work_minutes || 0, over: row?.overtime_minutes > 0, short: row?.short_minutes || 0, running };
    }).filter((day) => day.iso <= today && (day.minutes || props.workDays.includes(day.weekday)));
    const most = Math.max(480, ...list.map((day) => day.minutes));

    return list.map((day) => ({
        ...day,
        height: day.minutes ? Math.max(6, (day.minutes / most) * 100) : 3,
        says: `${formatDay(day.iso)}, ${day.running ? `${minutesLabel(day.minutes)} so far` : day.minutes ? minutesLabel(day.minutes) : 'no hours'}${day.short ? `, ${minutesLabel(day.short)} short` : ''}`,
    }));
});
</script>

<template>
    <div>
        <div class="bars" role="img" aria-label="Hours worked on each day of the month"><span v-for="day in days" :key="day.iso" :class="{ over: day.over, short: day.short, running: day.running, none: !day.minutes }" :style="{ height: `${day.height}%` }" :title="day.says" /></div>
        <div v-if="days.length" class="ends"><span>{{ formatDay(days[0].iso) }}</span><span>{{ formatDay(days[days.length - 1].iso) }}</span></div>
    </div>
</template>

<style scoped>
.bars {
    display: flex;
    align-items: flex-end;
    gap: 3px;
    height: 64px;
}

.bars span {
    flex: 1;
    max-width: 22px;
    border-radius: 4px;
    background: linear-gradient(to top, color-mix(in srgb, var(--bar) 70%, var(--bar-over)), var(--bar));
}

.bars .over { background: var(--bar-over); }
.bars .short { background: var(--warn); }
.bars .running { background: linear-gradient(to top, var(--bar), var(--lumen)); }
.bars .none { background: var(--bar-track); }

.ends {
    display: flex;
    justify-content: space-between;
    margin-top: 6px;
    color: var(--muted);
    font-size: var(--type-sm);
}
</style>
