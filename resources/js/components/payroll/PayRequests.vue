<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import api, { errorText } from '@/api';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import { labelOf, LOAN_KINDS, payMoney, REQUEST_STATUS } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { shortDay } from '@/lib/employees';

/** Advances, loans and expenses of everyone: what waits for an answer, and what was decided. Deciding is on the Approvals page. */
const office = useOfficeStore();
const ui = useUiStore();
const data = ref(null);
const failed = ref('');
const base = computed(() => `/workspaces/${office.slug}/payroll`);

const quiet = () => load();
onMounted(() => {
    window.addEventListener('smack-payroll', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-payroll', quiet));

async function load() {
    try {
        data.value = (await api.get(`${base.value}/requests`)).data;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}

const all = computed(() => [
    ...data.value.loans.map((row) => ({ ...row, type: 'loan', key: `loan-${row.id}`, title: labelOf(LOAN_KINDS, row.kind), detail: [row.installments > 1 ? `${row.installments} installments` : 'Back in one go', row.reason].filter(Boolean).join(' · ') })),
    ...data.value.expenses.map((row) => ({ ...row, type: 'expense', key: `expense-${row.id}`, title: row.category, detail: [shortDay(row.spent_on), row.description].filter(Boolean).join(' · ') })),
].sort((a, b) => b.asked_at.localeCompare(a.asked_at)));
const waiting = computed(() => all.value.filter((row) => row.status === 'pending'));
const decided = computed(() => all.value.filter((row) => row.status !== 'pending'));

function openReceipt(row) {
    ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/expenses/${row.id}/receipt`, name: `Receipt.${row.receipt.extension}`, extension: row.receipt.extension, kind: row.receipt.extension === 'pdf' ? 'file' : 'image' }], index: 0 });
}
</script>

<template>
    <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load()" /></section>
    <Skeleton v-else-if="!data" height="16rem" border-radius="22px" />
    <template v-else>
        <ApprovalsHint :count="waiting.filter((row) => row.can_decide).length" />
        <section v-for="group in [{ title: 'Waiting for an answer', rows: waiting, empty: 'Nothing is waiting.' }, { title: 'Decided', rows: decided, empty: 'Nothing yet.' }]" :key="group.title" class="panel">
            <header class="card-head"><div><p class="card-kicker">Requests</p><h2>{{ group.title }}</h2></div></header>
            <ul v-if="group.rows.length" class="leave-list">
                <li v-for="row in group.rows" :key="row.key">
                    <PersonAvatar :person="row.user" />
                    <div class="setting-copy"><strong>{{ row.user.name }}</strong><small>{{ row.title }} · {{ row.detail }}</small></div>
                    <strong class="pay-amount">{{ payMoney(row.amount, row.currency) }}</strong>
                    <Button v-if="row.receipt" icon="pi pi-paperclip" size="small" severity="secondary" text rounded :aria-label="`Open the receipt of ${row.user.name}`" @click="openReceipt(row)" />
                    <Tag :value="REQUEST_STATUS[row.status].label" :severity="REQUEST_STATUS[row.status].severity" />
                </li>
            </ul>
            <div v-else class="empty-mini"><i class="pi pi-inbox" /><p>{{ group.empty }}</p></div>
        </section>
    </template>
</template>
