<script setup>
/**
 * What someone has of each kind of leave this year: a line for each, with a tick for each day. Days go from the
 * quota to waiting when they are approved, and from there to used as they pass. What was only asked for is apart.
 */
import { computed } from 'vue';
import { daysLabel } from '@/lib/leave';
import { shareOf } from '@/lib/figures';

const props = defineProps({
    // As the API has them: { type_id, name, quota, carried, used, taken, upcoming, pending, lent, remaining }
    balances: { type: Array, required: true },
    year: { type: Number, required: true },
});

const whole = (row) => row.quota + row.carried;
/** Days taken from this year because next year's were not there yet. Only in a year that has some. */
const lends = computed(() => props.balances.some((row) => row.lent));
const carries = computed(() => props.balances.some((row) => row.carried));
const asks = computed(() => props.balances.some((row) => row.pending));

function left(row) {
    if (row.remaining === null) return 'No limit';
    // A type with no days of its own, such as unpaid leave.
    if (!whole(row) && !row.remaining) return 'Unpaid';

    return row.remaining < 0 ? `${daysLabel(-row.remaining)} over` : daysLabel(row.remaining);
}
/** On a phone, where the columns have no room. */
const says = (row) => [
    row.quota ? `${row.taken} of ${whole(row)} used` : `${row.taken} used`,
    row.upcoming && `${row.upcoming} waiting`,
    row.pending && `${row.pending} pending`,
    row.lent && `${row.lent} taken in ${props.year + 1}`,
    row.carried && `${row.carried} from ${props.year - 1}`,
].filter(Boolean).join(', ');
</script>

<template>
    <div class="table-wrap">
        <table class="plain-table">
            <thead>
                <tr>
                    <th scope="col">Type</th>
                    <th scope="col" class="num wide">Quota</th>
                    <th v-if="carries" scope="col" class="num wide">From {{ year - 1 }}</th>
                    <th v-if="asks" scope="col" class="num wide" title="Asked for and not decided yet">Pending</th>
                    <th scope="col" class="num wide" title="Approved and still to come">Waiting</th>
                    <th scope="col" class="num wide" title="Days of leave that have been">Used</th>
                    <th v-if="lends" scope="col" class="num wide">Taken in {{ year + 1 }}</th>
                    <th scope="col" class="share"><span class="sr-only">Share used</span></th>
                    <th scope="col" class="num">Left</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in balances" :key="row.type_id">
                    <th scope="row">{{ row.name }}<small>{{ says(row) }}</small></th>
                    <td class="num wide" :class="{ muted: !row.quota }">{{ row.quota === null ? 'No limit' : row.quota }}</td>
                    <td v-if="carries" class="num wide" :class="{ muted: !row.carried }">{{ row.carried }}</td>
                    <td v-if="asks" class="num wide" :class="{ muted: !row.pending }">{{ row.pending }}</td>
                    <td class="num wide" :class="{ muted: !row.upcoming }">{{ row.upcoming }}</td>
                    <td class="num wide" :class="{ muted: !row.taken }">{{ row.taken }}</td>
                    <td v-if="lends" class="num wide" :class="{ muted: !row.lent }">{{ row.lent }}</td>
                    <td class="share"><span v-if="whole(row)" class="track" :style="{ '--days': Math.min(Math.ceil(whole(row)), 60) }" aria-hidden="true"><i :style="{ width: `${shareOf(row.taken + row.lent, whole(row)) * 100}%` }" /><i class="waiting" :style="{ width: `${shareOf(row.upcoming, whole(row)) * 100}%` }" /><i class="asked" :style="{ width: `${shareOf(row.pending, whole(row)) * 100}%` }" /></span></td>
                    <td class="num left" :class="{ 'danger-text': row.remaining < 0 }">{{ left(row) }}</td>
                </tr>
            </tbody>
        </table>
        <p class="legend"><span><i />Used</span><span><i class="waiting" />Waiting: approved, still to come</span><span v-if="asks"><i class="asked" />Pending: not decided yet</span></p>
    </div>
</template>

<style scoped>
tbody th { font-weight: 500; }
.left { font-weight: 600; white-space: nowrap; }
/* A day is as wide in every row, so a longer row is more leave. */
.share { width: 30%; }

.track {
    display: flex;
    width: calc(var(--days) * 12px);
    max-width: 100%;
    height: 14px;
    overflow: hidden;
    background: var(--bar-track);
    mask: linear-gradient(90deg, #000 calc(100% - min(3px, 34%)), transparent 0) 0 0 / calc(100% / var(--days)) 100%;
}

.track i { flex: none; background: var(--leave); }
.track .waiting,
.legend .waiting { opacity: 0.5; }
.track .asked,
.legend .asked { background: var(--warn); opacity: 0.6; }

.legend {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 18px;
    padding: 10px 12px 0;
    color: var(--muted);
    font-size: var(--type-sm);
}

.legend span { display: inline-flex; align-items: center; gap: 6px; }
.legend i { width: 13px; height: 10px; background: var(--leave); mask: repeating-linear-gradient(90deg, #000 0 3px, transparent 3px 5px); }
.share { padding-inline: 20px !important; }

small {
    display: none;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 400;
}

@media (max-width: 700px) {
    .wide { display: none; }
    small { display: block; }
    .share { width: 24%; padding-inline: 8px !important; }
    .track { width: 100%; }
}
</style>
