<script setup>
/** What a gate pass took along, and what became of each. A repair cost is only there for someone who sees prices. */
import { computed } from 'vue';
import UiState from '@/components/ui/UiState.vue';
import { outcomeLabel } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

const props = defineProps({ pass: { type: Object, required: true }, beside: { type: Boolean, default: false } });
const office = useOfficeStore();
const today = computed(() => isoDateInZone(office.workspace.timezone));
const open = computed(() => props.pass.status === 'out');
const costs = computed(() => props.pass.items.some((item) => item.cost !== null));
const covered = (item) => open.value && props.pass.reason === 'repair' && item.asset.warranty_until >= today.value;
const state = (item) => (item.outcome ? outcomeLabel(item.outcome, props.pass.reason) : open.value ? 'Out' : '');
const tone = (item) => (!item.outcome ? 'leave' : ['back', 'fixed'].includes(item.outcome) ? 'in' : 'warn');
const settled = (item) => (item.outcome ? [shortDay(item.settled_on), item.note].filter(Boolean).join(', ') : '');
</script>

<template>
    <ul v-if="beside" class="items">
        <li v-for="item in pass.items" :key="item.id">
            <RouterLink :to="`/w/${office.slug}/assets/${item.asset.ref}`">{{ item.asset.name }}</RouterLink>
            <small>{{ [item.asset.tag, item.asset.holder ? `used by ${item.asset.holder.name}` : ''].filter(Boolean).join(', ') }}</small>
            <small v-if="covered(item)" class="covered">Under warranty until {{ shortDay(item.asset.warranty_until) }}</small>
            <UiState v-if="state(item)" :tone="tone(item)">{{ state(item) }}<template v-if="item.cost !== null">, {{ payMoney(item.cost, item.currency) }}</template></UiState>
            <small v-if="settled(item)">{{ settled(item) }}</small>
        </li>
    </ul>
    <div v-else class="scroll">
        <table class="plain-table">
            <thead><tr><th>Tag</th><th>Name</th><th>Used by</th><th>State</th><th v-if="costs" class="num">Cost</th></tr></thead>
            <tbody>
                <tr v-for="item in pass.items" :key="item.id">
                    <td class="nowrap">{{ item.asset.tag }}</td>
                    <td><span class="two-lines"><RouterLink :to="`/w/${office.slug}/assets/${item.asset.ref}`">{{ item.asset.name }}</RouterLink><small>{{ item.asset.serial }}</small></span><small v-if="covered(item)" class="covered">Under warranty until {{ shortDay(item.asset.warranty_until) }}</small></td>
                    <td class="nowrap"><span v-if="item.asset.holder" class="who"><PersonAvatar :person="item.asset.holder" />{{ item.asset.holder.name }}</span></td>
                    <td><span class="two-lines"><UiState v-if="state(item)" :tone="tone(item)">{{ state(item) }}</UiState><small v-if="settled(item)" class="under">{{ settled(item) }}</small></span></td>
                    <td v-if="costs" class="num nowrap">{{ item.cost === null ? '' : payMoney(item.cost, item.currency) }}</td>
                </tr>
            </tbody>
        </table>
    </div>
</template>

<style scoped>
.items {
    margin: 0;
    padding: 0;
    list-style: none;
}

.items li {
    display: grid;
    justify-items: start;
    gap: 1px;
    padding: 8px 0;
    overflow-wrap: anywhere;
}

.items li + li { border-top: 1px solid var(--line-soft); }
.items small { color: var(--muted); }

a {
    font-weight: 500;
    text-decoration: none;
}

a:hover {
    text-decoration: underline;
    text-underline-offset: 2px;
}

small.covered { color: var(--success); }

.scroll { overflow-x: auto; }
.plain-table { min-width: 560px; }
.plain-table :is(th, td):first-child { padding-left: 16px; }
.plain-table :is(th, td):last-child { padding-right: 16px; }
.plain-table tbody tr:last-child > td { border-bottom: 0; }
</style>
