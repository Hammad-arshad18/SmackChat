<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import DocumentDecisionDialog from '@/components/employees/DocumentDecisionDialog.vue';
import LetterWrite from '@/components/hr/LetterWrite.vue';
import LeaveDecisionDialog from '@/components/LeaveDecisionDialog.vue';
import DeductionDialog from '@/components/payroll/DeductionDialog.vue';
import PayRequestDialog from '@/components/payroll/PayRequestDialog.vue';
import SupplyDecisionDialog from '@/components/supplies/SupplyDecisionDialog.vue';
import SupplyMoneyDialog from '@/components/supplies/SupplyMoneyDialog.vue';
import { approvalLine, isStep, kindOf, kindsIn, outcomeOf } from '@/lib/approvals';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { timeAgo } from '@/time';
import { useToast } from '@/toast';

/** Everything this person decides on, whatever it is about: leave, money, payrolls, supplies, letters and documents. */
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const items = ref(null);
const failed = ref('');
const busy = ref('');
const only = ref('');
const tabs = computed(() => [{ value: 'waiting', label: office.approvals.waiting ? `Waiting (${office.approvals.waiting})` : 'Waiting' }, { value: 'decided', label: 'Decided by you' }]);
const show = computed(() => (route.query.tab === 'decided' ? 'decided' : 'waiting'));
const kinds = computed(() => kindsIn(items.value || []));
const filters = computed(() => [{ value: '', label: 'Everything', count: items.value?.length || 0 }, ...kinds.value]);
/** A kind whose last request was decided is no longer in the filter. */
const chosen = computed(() => (kinds.value.some((kind) => kind.value === only.value) ? only.value : ''));
const rows = computed(() => (items.value || []).filter((item) => !chosen.value || item.kind === chosen.value).map((item) => ({ ...item, line: approvalLine(item) })));
const groups = computed(() => (show.value === 'decided'
    ? [{ title: 'Decided by you', rows: rows.value }]
    : [{ title: 'To approve', rows: rows.value.filter((item) => !isStep(item)) }, { title: 'Approved, next step is yours', rows: rows.value.filter(isStep) }]
).filter((group) => group.rows.length));

useRefresh(['smack-leave', 'smack-payroll', 'smack-supplies', 'smack-hr'], load);
watch(show, () => {
    items.value = null;
    only.value = '';
    load();
});
let asked = 0;
async function load() {
    const mine = ++asked;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/approvals`, { params: { show: show.value } });
        if (mine !== asked) return true;
        items.value = data.items;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !items.value) failed.value = errorText(error);

        return false;
    }
}
/** After a decision, or when someone else was faster. */
function again() {
    load();
    office.refreshMembers().catch(() => {});
}

const leave = ref(null);
const pay = ref(null);
const deduction = ref(null);
const supply = ref(null);
const money = ref(null);
const letter = ref(null);
const paper = ref(null);
const linkOf = ({ kind, data }) => ({ payroll: `/w/${office.slug}/payroll/${data.ref}`, supplies: `/w/${office.slug}/supplies/${data.ref}` })[kind];
function review(item) {
    if (item.kind === 'leave') leave.value = item.data;
    else if (item.kind === 'supplies') supply.value = item.data;
    else if (item.kind === 'deduction') deduction.value = item.data;
    else if (item.kind === 'letter') letter.value = item.data;
    else if (item.kind === 'document') paper.value = item.data;
    // The figures of everyone do not fit in a dialog.
    else if (item.kind === 'payroll') router.push(linkOf(item));
    else pay.value = { ...item.data, type: item.kind };
}
/** The steps that need nothing but a press. */
async function step(item, name, done) {
    busy.value = item.key;
    try {
        await api.post(`/workspaces/${office.slug}/supplies/${item.data.ref}/${name}`);
        toast.add({ severity: 'success', summary: item.data.number, detail: done, life: 2800 });
    } catch (error) {
        toast.add({ severity: 'error', summary: item.data.number, detail: errorText(error), life: 5000 });
    } finally {
        busy.value = '';
        again();
    }
}
</script>

<template>
    <div class="page asset-page">
        <header class="page-head">
            <div>
                <p class="eyebrow">Needs you</p>
                <h1 class="display-title">Approvals</h1>
                <p class="lede">Every request that waits for your decision, in one place.</p>
            </div>
        </header>
        <SelectButton :model-value="show" :options="tabs" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Which approvals" @update:model-value="(value) => router.push({ query: value === 'decided' ? { tab: value } : {} })" />

        <div v-if="kinds.length > 1" class="approval-filters" role="group" aria-label="Kind of request">
            <button v-for="kind in filters" :key="kind.value" type="button" :aria-pressed="chosen === kind.value" @click="only = kind.value"><i v-if="kind.icon" :class="kind.icon" aria-hidden="true" />{{ kind.label }} <span>{{ kind.count }}</span></button>
        </div>

        <section v-if="failed" class="panel"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></section>
        <Skeleton v-else-if="!items" height="14rem" border-radius="22px" />
        <section v-else-if="!groups.length" class="panel"><div class="empty-mini"><i class="pi pi-check-circle" /><p>{{ show === 'decided' ? 'You have not decided on anything yet.' : 'Nothing waits for you.' }}</p></div></section>
        <section v-for="group in groups" v-else :key="group.title" class="panel">
            <header class="card-head"><h2>{{ group.title }}</h2></header>
            <ul class="asset-list">
                <li v-for="item in group.rows" :key="item.key" class="approval-row">
                    <span class="stat-icon"><i :class="kindOf(item.kind).icon" aria-hidden="true" /></span>
                    <div class="setting-copy">
                        <small class="approval-kind">{{ kindOf(item.kind).label }} · {{ timeAgo(item.at) }}</small>
                        <strong><RouterLink v-if="linkOf(item)" :to="linkOf(item)">{{ item.line.who }}</RouterLink><template v-else>{{ item.line.who }}</template></strong>
                        <small>{{ item.line.what }}</small>
                        <small v-if="item.line.warning" class="leave-over">{{ item.line.warning }}</small>
                    </div>
                    <strong v-if="item.line.figure" class="pay-amount">{{ item.line.figure }}</strong>
                    <span class="approval-actions">
                        <Tag v-if="show === 'decided'" :value="outcomeOf(item).label" :severity="outcomeOf(item).severity" />
                        <template v-else-if="isStep(item)">
                            <Button v-if="item.data.can.release" label="Release money" size="small" outlined :aria-label="`Release money for ${item.data.number}`" @click="money = item.data" />
                            <Button v-if="item.data.can.issue" label="Mark as issued" size="small" :aria-label="`Mark ${item.data.number} as issued`" :loading="busy === item.key" @click="step(item, 'issue', `Issued. ${item.data.requested_by} is asked to confirm.`)" />
                            <Button v-if="item.data.can.receive && !item.data.mine" label="Close as received" size="small" :aria-label="`Close ${item.data.number} as received`" :loading="busy === item.key" @click="step(item, 'receive', 'Closed as received.')" />
                        </template>
                        <Button v-else :label="item.kind === 'payroll' ? 'Open' : 'Review'" size="small" :aria-label="`Review ${kindOf(item.kind).label.toLowerCase()}: ${item.line.who}`" @click="review(item)" />
                    </span>
                </li>
            </ul>
        </section>

        <LeaveDecisionDialog v-model:request="leave" @decided="again" />
        <PayRequestDialog v-model:request="pay" @decided="again" />
        <DeductionDialog v-model:request="deduction" @decided="again" />
        <SupplyDecisionDialog v-model:request="supply" @decided="again" />
        <LetterWrite v-model:request="letter" @done="again" />
        <DocumentDecisionDialog v-model:request="paper" @decided="again" />
        <SupplyMoneyDialog v-model:request="money" @saved="again" />
    </div>
</template>
