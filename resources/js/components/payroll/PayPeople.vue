<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import PayPerson from '@/components/payroll/PayPerson.vue';
import { BASES, payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { shortDay } from '@/lib/employees';

/** Everyone and what they earn. The person who is open stands in the address. */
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

    return (people.value || []).filter((row) => !needle || `${row.user.name} ${row.department || ''} ${row.employee_number || ''}`.toLowerCase().includes(needle));
});
const open = computed(() => people.value?.find((row) => row.user.ref === route.query.person) || null);
const show = (row) => router.push({ query: { ...route.query, person: row.user.ref } });
const close = () => router.push({ query: { ...route.query, person: undefined } });
const pay = (row) => (row.terms ? `${payMoney(row.terms.amount, row.terms.currency)} ${BASES.find((basis) => basis.value === row.terms.basis).each}` : 'No salary set');
</script>

<template>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load()" /></section>
    <Skeleton v-else-if="!people" height="16rem" border-radius="22px" />
    <section v-else class="panel">
        <header class="card-head">
            <div><p class="card-kicker">People</p><h2>Salaries</h2></div>
            <InputText v-model="search" placeholder="Search people" aria-label="Search people" class="pay-search" />
        </header>
        <DataTable :value="rows" data-key="user.id" paginator :rows="25" :always-show-paginator="false" scrollable row-hover class="attendance-table pay-table" @row-click="show($event.data)">
            <Column header="Person" field="user.name" sortable>
                <template #body="{ data: row }">
                    <button type="button" class="table-person pay-open" @click.stop="show(row)"><PersonAvatar :person="row.user" /><span><strong>{{ row.user.name }}</strong><small>{{ row.member ? row.department || row.user.title || '' : 'Left' }}</small></span></button>
                </template>
            </Column>
            <Column header="Salary"><template #body="{ data: row }"><span :class="{ muted: !row.terms }">{{ pay(row) }}</span><small v-if="row.next_change" class="pay-soon">Changes {{ shortDay(row.next_change) }}</small></template></Column>
            <Column header="Bank details"><template #body="{ data: row }"><Tag v-if="row.terms" :value="row.account_ready ? 'Set' : 'Missing'" :severity="row.account_ready ? 'success' : 'warn'" /></template></Column>
            <Column header="Owes"><template #body="{ data: row }">{{ row.owes.map((part) => payMoney(part.amount, part.currency)).join(' + ') || '—' }}</template></Column>
            <template #empty><div class="table-empty"><i class="pi pi-users" /><p>Nobody by that name.</p></div></template>
        </DataTable>
        <Drawer v-if="open" :visible="true" position="right" class="pay-drawer" :header="open.user.name" @update:visible="close">
            <PayPerson :key="open.user.id" :row="open" @changed="load" />
        </Drawer>
    </section>
</template>
