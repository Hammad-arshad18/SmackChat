<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import PayPerson from '@/components/payroll/PayPerson.vue';
import UiBar from '@/components/ui/UiBar.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiState from '@/components/ui/UiState.vue';
import { BASES, payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { shortDay } from '@/lib/employees';
import { openBeside } from '@/page';

/** Everyone and what they earn, with the pay of one person beside it. Who is open stands in the address. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const people = ref(null);
const failed = ref('');
const search = ref('');

const quiet = () => load();
onMounted(() => {
    window.addEventListener('smack-payroll', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', quiet));

async function load() {
    try {
        people.value = (await api.get(`/workspaces/${office.slug}/payroll/people`)).data.people;
        failed.value = '';
    } catch (error) {
        if (!people.value) failed.value = errorText(error);
    }
}

const rows = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return (people.value || []).filter((row) => !needle || `${row.user.name} ${row.department || ''} ${row.employee_number || ''}`.toLowerCase().includes(needle))
        .map((row) => ({ ...row, name: row.user.name, about: row.member ? row.department || row.user.title || '' : 'Left the company' }));
});
const open = computed(() => people.value?.find((row) => row.user.ref === route.query.person) || null);
const show = (row) => openBeside(router, route, 'person', row.user.ref);
const close = () => openBeside(router, route, 'person', undefined);
const pay = (row) => (row.terms ? `${payMoney(row.terms.amount, row.terms.currency)} ${BASES.find((basis) => basis.value === row.terms.basis).each}` : 'No salary set');
</script>

<template>
    <UiNotice v-if="failed" tone="danger">{{ failed }}<template #end><Button label="Try again" size="small" severity="secondary" @click="load()" /></template></UiNotice>
    <Skeleton v-else-if="!people" height="16rem" />
    <template v-else>
        <UiBar>
            <UiSearch v-model="search" placeholder="Find a person" />
            <span class="count-note">{{ rows.length === people.length ? `${people.length} people` : `${rows.length} of ${people.length} people` }}</span>
        </UiBar>
        <div class="table-wrap">
            <DataTable :value="rows" data-key="user.id" paginator :rows="50" :always-show-paginator="false" removable-sort class="opens" :table-style="{ minWidth: '540px' }" :row-class="(row) => ({ 'is-open': row.user.id === open?.user.id })" @row-click="show($event.data)">
                <Column header="Name" field="name" sortable>
                    <template #body="{ data: row }">
                        <button type="button" class="who" :aria-label="`Open the pay of ${row.name}`" @click.stop="show(row)"><PersonAvatar :person="row.user" /><span class="two-lines"><strong>{{ row.name }}</strong><small>{{ row.about }}</small></span></button>
                    </template>
                </Column>
                <Column header="Bank details"><template #body="{ data: row }"><UiState v-if="row.terms" :tone="row.account_ready ? 'in' : 'warn'">{{ row.account_ready ? 'Set' : 'Missing' }}</UiState></template></Column>
                <Column header="Owes" class="num" header-class="num"><template #body="{ data: row }">{{ row.owes.map((part) => payMoney(part.amount, part.currency)).join(' and ') }}</template></Column>
                <Column header="Salary" class="num" header-class="num">
                    <template #body="{ data: row }"><span :class="{ muted: !row.terms }">{{ pay(row) }}</span><small v-if="row.next_change" class="soon">Changes {{ shortDay(row.next_change) }}</small></template>
                </Column>
                <template #empty>Nobody by that name.</template>
            </DataTable>
        </div>
    </template>
    <Teleport v-if="open" to="#pay-peek" defer>
        <UiPeek :key="open.user.id" title="Pay" wide class="pay-peek" @close="close">
            <div class="peek-part first"><div class="record-head"><PersonAvatar :person="open.user" size="large" /><div><h2>{{ open.user.name }}</h2><p>{{ [open.user.title, open.department].filter(Boolean).join(', ') || (open.member ? '' : 'Left the company') }}</p></div></div></div>
            <PayPerson :row="open" @changed="load" />
        </UiPeek>
    </Teleport>
</template>

<style scoped>
.soon {
    display: block;
    color: var(--muted);
}

.pay-peek { --pay-side: 20px; }
</style>
