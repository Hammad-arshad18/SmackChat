<script setup>
/**
 * "Team today" as the app shows it, on an example day: the sign-in page and the front page have it for
 * people who are not in the app yet. The names are invented and nothing here moves. The real one is
 * FloorLine.vue, which this follows.
 */
import { computed } from 'vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import { clockText } from '@/lib/clock';
import { placeOn, stretchOn } from '@/lib/floor';

const props = defineProps({
    // How many people are on it.
    most: { type: Number, default: 10 },
});

const NOW = 14 * 60 + 36;
const AXIS = { from: 7 * 60, to: 18 * 60 };
const HOURS = [9, 11, 13, 17].map((hour) => ({ hour, at: placeOn(AXIS, hour * 60) }));
/** When each came in, their break, or their leave. A break with no end is still going on. */
const TEAM = [
    { id: 6, name: 'Ada Lovell', at: 588 },
    { id: 1, name: 'Lin Torres', at: 540 },
    { id: 2, name: 'Grace Holm', at: 510, rest: [750, 795] },
    { id: 3, name: 'Omar Farid', at: 525, rest: [780, 827] },
    { id: 4, name: 'Noor Khan', leave: [540, 1020], says: 'Annual leave' },
    { id: 5, name: 'Sam Okoro', at: 782, leave: [540, 780], says: 'Morning leave' },
    { id: 12, name: 'Yuki Mori', at: 532, rest: [850, NOW] },
    { id: 7, name: 'Elena Rossi', at: 537, rest: [750, 795] },
    { id: 8, name: 'David Chen', at: 450, rest: [720, 765] },
    { id: 9, name: 'Priya Nair', leave: [540, 1020], says: 'Sick leave' },
];

const rows = computed(() => TEAM.slice(0, props.most).map(({ at, rest, leave, says, ...person }) => {
    const work = !at ? [] : rest ? [[at, rest[0]], [rest[1], NOW]] : [[at, NOW]];
    const worked = work.reduce((sum, [from, to]) => sum + to - from, 0);

    return {
        ...person,
        worked: worked ? clockText(worked).replace(/^0/, '') : '',
        bars: [
            ...(leave ? [{ kind: 'leave', span: leave, says }] : []),
            ...(rest ? [{ kind: 'rest', span: rest }] : []),
            ...work.filter(([from, to]) => to > from).map((span) => ({ kind: 'work', span })),
        ],
    };
}));
const placed = (span) => {
    const { left, width } = stretchOn(AXIS, span);

    return { left: `${left}%`, width: `calc(${width}% - 2px)` };
};
</script>

<template>
    <UiPanel flush as="div" title="Team today">
        <template #actions><span class="muted">14:36</span></template>
        <div class="line scale">
            <span class="name">Name</span>
            <span class="axis"><span v-for="mark in HOURS" :key="mark.hour" :style="{ left: `${mark.at}%` }">{{ mark.hour }}:00</span></span>
            <span class="sum">Worked</span>
        </div>
        <div v-for="row in rows" :key="row.id" class="line">
            <span class="name"><PersonAvatar :person="row" /><span>{{ row.name }}</span></span>
            <span class="axis">
                <span v-for="mark in HOURS" :key="mark.hour" class="grid" :style="{ left: `${mark.at}%` }" />
                <span v-for="(bar, index) in row.bars" :key="index" class="stretch" :class="bar.kind" :style="placed(bar.span)">{{ bar.says }}</span>
                <span class="grid now" :style="{ left: `${placeOn(AXIS, NOW)}%` }" />
            </span>
            <span class="sum">{{ row.worked }}</span>
        </div>
    </UiPanel>
</template>

<style scoped>
.line {
    display: flex;
    align-items: center;
    height: 44px;
    padding: 0 16px;
    border-bottom: 1px solid var(--line-soft);
}

.line:last-child { border-bottom: 0; }

.scale {
    height: 30px;
    border-bottom-color: var(--line);
    color: var(--muted);
    font-size: var(--type-sm);
}

.name {
    display: flex;
    flex: none;
    align-items: center;
    gap: 9px;
    width: 150px;
}

.line:not(.scale) .name { font-weight: 500; }

.name > span:last-child {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.axis {
    position: relative;
    flex: 1;
    align-self: stretch;
    min-width: 0;
    overflow: hidden;
}

.scale .axis > span {
    position: absolute;
    line-height: 30px;
    transform: translateX(-50%);
}

.sum {
    flex: none;
    width: 56px;
    text-align: right;
}

.grid {
    position: absolute;
    top: 0;
    bottom: 0;
    width: 1px;
    background: var(--line-soft);
}

.grid.now { background: var(--now); }

.stretch {
    position: absolute;
    top: 13px;
    height: 18px;
    overflow: hidden;
    border-radius: 9px;
    background: linear-gradient(90deg, var(--bar-deep), var(--bar) 55%, var(--lumen));
    font-size: var(--type-sm);
    font-weight: 500;
    line-height: 18px;
    white-space: nowrap;
}

.stretch.rest { border-radius: 3px; background: var(--bar-rest); }

.stretch.leave {
    padding-left: 8px;
    background: repeating-linear-gradient(115deg, var(--leave-soft) 0 7px, color-mix(in srgb, var(--leave) 9%, var(--leave-soft)) 7px 14px);
    color: var(--leave-ink);
}

@media (max-width: 640px) {
    .name { width: 118px; }
    .sum { width: 48px; }
    .scale .axis > span:nth-child(even) { display: none; }
}
</style>
