<script setup>
/**
 * Everyone of today under each other on one line of hours: a bar for what was worked, grey for a
 * break, blue for leave, and one line for now through all of them. `Worked` stands at the end.
 * It keeps its own minute, so the bars grow while someone looks.
 */
import { computed, getCurrentInstance, h, onBeforeUnmount, onMounted, ref } from 'vue';
import { clockMinutes, minutesInZone, workedSpans } from '@/lib/clock';
import { axisOf, breakSpans, hoursOn, placeOn, punchesOf, stretchOn } from '@/lib/floor';
import { formatClock, minutesLabel } from '@/time';

const props = defineProps({
    // { id, name, person, row?, leave? }: `row` is a day as the floor sends it, `leave` is { type, half }.
    people: { type: Array, required: true },
    start: { type: String, default: '09:00' },
    end: { type: String, default: '17:00' },
    zone: { type: String, default: undefined },
    // Who is open beside the list.
    chosen: { type: Number, default: null },
});
defineEmits(['pick']);
/** A line is a button only where the page does something with it. */
const picks = Boolean(getCurrentInstance().vnode.props?.onPick);
// By name it would be PrimeVue's Button, which is registered everywhere.
const Line = picks ? (_, { slots }) => h('button', { type: 'button' }, slots.default()) : 'div';

const tick = ref(Date.now());
/** How wide the line of hours is: an hour that would touch the clock is left out. */
const scale = ref(null);
const width = ref(600);
let timer;
let observer;
onMounted(() => {
    timer = setInterval(() => { tick.value = Date.now(); }, 20000);
    observer = new ResizeObserver(([entry]) => { width.value = entry.contentRect.width || 600; });
    observer.observe(scale.value);
});
onBeforeUnmount(() => {
    clearInterval(timer);
    observer?.disconnect();
});

const now = computed(() => minutesInZone(new Date(tick.value), props.zone));
const office = computed(() => ({ start: clockMinutes(props.start) ?? 540, end: clockMinutes(props.end) ?? 1020 }));

/** Half a day of leave is the half of the office hours it is for. */
function leaveSpan(half) {
    const { start, end } = office.value;
    const noon = (start + end) / 2;

    return half === 'morning' ? [start, noon] : half === 'afternoon' ? [noon, end] : [start, end];
}

const lines = computed(() => props.people.map((entry) => {
    const { row, leave } = entry;
    const punches = punchesOf(row, (iso) => minutesInZone(new Date(iso), props.zone));
    const spans = workedSpans(punches, now.value);
    const running = ['open', 'on_break'].includes(row?.status) && !row.hours_pending;
    const minutes = running ? Math.round(spans.reduce((sum, [from, to]) => sum + to - from, 0)) : row?.work_minutes;

    return {
        ...entry,
        bars: [
            ...(leave ? [{ kind: 'leave', span: leaveSpan(leave.half), says: leave.type }] : []),
            ...breakSpans(punches, now.value).map((span) => ({ kind: 'rest', span, says: 'Break' })),
            ...spans.map((span, index) => ({ kind: row?.status === 'open' && running && index === spans.length - 1 ? 'work live' : 'work', span, says: 'Worked' })),
        ],
        spans,
        worked: row?.check_in_at ? minutesLabel(minutes || 0) : '',
        says: row?.status === 'on_break' ? 'on a break' : row?.status === 'open' ? `in since ${formatClock(row.check_in_at)}` : row?.check_out_at ? `left at ${formatClock(row.check_out_at)}` : leave ? leave.type : 'not in',
    };
}));

const axis = computed(() => axisOf(office.value, lines.value.flatMap((line) => line.spans), now.value));
const hours = computed(() => hoursOn(axis.value, 6).map((hour) => ({ hour, at: placeOn(axis.value, hour * 60) })));
const near = (mark) => (Math.abs(mark.at - nowAt.value) / 100) * width.value < 54;
const nowAt = computed(() => placeOn(axis.value, now.value));
const clock = computed(() => formatClock(new Date(tick.value).toISOString()));
const hourName = (hour) => formatClock(new Date(2026, 0, 1, hour).toISOString()).replace(/:00/, '');
const placed = (span) => {
    const { left, width } = stretchOn(axis.value, span);

    return { left: `${left}%`, width: `calc(${width}% - 2px)` };
};
</script>

<template>
    <div class="floor-wrap">
        <div class="floor">
            <div class="scale">
                <span class="name">Name</span>
                <span ref="scale" class="axis" aria-hidden="true">
                    <span v-for="mark in hours" :key="mark.hour" :style="{ left: `${mark.at}%` }" :class="{ near: near(mark) }">{{ hourName(mark.hour) }}</span>
                    <strong :style="{ left: `${Math.min(nowAt, 96)}%` }">{{ clock }}</strong>
                </span>
                <span class="sum">Worked</span>
            </div>
            <component
                :is="Line"
                v-for="line in lines"
                :key="line.id"
                class="line"
                :class="{ 'is-open': chosen === line.id }"
                @click="$emit('pick', line)"
            >
                <span class="name"><PersonAvatar :person="line.person" :name="line.name" /><span>{{ line.name }}<span class="sr-only">, {{ line.says }}</span></span></span>
                <span class="axis" aria-hidden="true">
                    <span v-for="mark in hours" :key="mark.hour" class="grid" :style="{ left: `${mark.at}%` }" />
                    <span v-for="(bar, index) in line.bars" :key="index" class="stretch" :class="bar.kind" :style="placed(bar.span)" :title="bar.says">{{ bar.kind === 'leave' ? bar.says : '' }}</span>
                    <span class="now" :style="{ left: `${nowAt}%` }" />
                </span>
                <span class="sum">{{ line.worked }}</span>
            </component>
        </div>
    </div>
</template>

<style scoped>
.floor-wrap { overflow-x: auto; }
.floor { min-width: 560px; }

.scale,
.line {
    display: flex;
    align-items: center;
    width: 100%;
    /* A page whose lists reach its edges gives it the edge of the page. */
    padding: 0 var(--row-edge, 16px);
    border: 0;
    border-bottom: 1px solid var(--line-soft);
    border-radius: 0;
    background: transparent;
    color: var(--text);
    font: inherit;
    text-align: left;
}

.scale {
    height: 30px;
    border-bottom-color: var(--line);
    color: var(--muted);
    font-size: var(--type-sm);
}

.scale .axis > * {
    position: absolute;
    transform: translateX(-50%);
    white-space: nowrap;
}

.scale strong { color: var(--ink); }
/* The hour makes room for the clock that stands beside it. */
.scale .near { opacity: 0; }

.line { height: 46px; }
.line:last-child { border-bottom: 0; }
.line:hover { background: var(--hover); }
.line.is-open { background: var(--selected); }
button.line { cursor: pointer; }
button.line:focus-visible { outline-offset: -2px; }

.name {
    display: flex;
    flex: none;
    align-items: center;
    gap: 9px;
    width: 172px;
    padding-right: 12px;
}

.line .name { font-weight: 500; }

.name > span:last-child {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.axis {
    position: relative;
    flex: 1;
    min-width: 0;
}

.scale .axis { height: 18px; }

.line .axis {
    align-self: stretch;
    overflow: hidden;
}

.sum {
    flex: none;
    width: 72px;
    text-align: right;
}

.grid,
.now {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 1px;
    background: var(--line-soft);
}

.now { background: var(--now); opacity: 0.55; }

.stretch {
    position: absolute;
    top: 14px;
    height: 18px;
    min-width: 2px;
    overflow: hidden;
    padding-left: 8px;
    border-radius: 9px;
    background: linear-gradient(90deg, var(--bar-deep), var(--bar));
    color: var(--leave-ink);
    font-size: var(--type-sm);
    font-weight: 500;
    line-height: 18px;
    white-space: nowrap;
}

/* Still going on: it runs out into light at now. */
.stretch.live {
    border-radius: 9px 3px 3px 9px;
    background: linear-gradient(90deg, var(--bar-deep), var(--bar) 55%, var(--lumen));
}

.stretch:not(.leave) { padding: 0; }
.stretch.rest { background: var(--bar-rest); }
.stretch.rest { border-radius: 3px; }
.stretch.leave { background: repeating-linear-gradient(115deg, var(--leave-soft) 0 7px, color-mix(in srgb, var(--leave) 9%, var(--leave-soft)) 7px 14px); }

@media (max-width: 700px) {
    .floor { min-width: 480px; }
    .name { width: 132px; }
}
</style>
