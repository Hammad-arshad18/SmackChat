<script setup>
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import SupplyDecisionDialog from '@/components/supplies/SupplyDecisionDialog.vue';
import SupplyForm from '@/components/supplies/SupplyForm.vue';
import SupplyItems from '@/components/supplies/SupplyItems.vue';
import SupplyMoneyDialog from '@/components/supplies/SupplyMoneyDialog.vue';
import { shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { stampTime, supplyStatus } from '@/lib/supplies';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

/** One supplies request: the decision and its signature, the money, handing it over, and printing the form. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const supply = ref(null);
const failed = ref('');
const busy = ref('');
const again = ref(false);
const base = computed(() => `/workspaces/${office.slug}/supplies/${route.params.supply}`);
const at = (iso) => stampTime(iso, office.workspace.timezone);
const facts = computed(() => [
    ['Requested by', supply.value.requested_by],
    ['Department', supply.value.department],
    ['Employee ID', supply.value.employee_number],
    ['Date', shortDay(supply.value.requested_on)],
    ['Cancelled', supply.value.cancelled_at && at(supply.value.cancelled_at)],
].filter(([, value]) => value));
/** What comes after an approval, done or not. */
const steps = computed(() => (supply.value.decision?.approved && supply.value.status !== 'cancelled' ? [
    ...(supply.value.cashier ? [{ key: 'money', label: 'Money released', done: supply.value.money }] : []),
    { key: 'issued', label: 'Items issued', done: supply.value.issued },
    { key: 'received', label: 'Received', done: supply.value.received },
] : []));

useRefresh('smack-supplies', load);
watch(() => route.params.supply, (next) => {
    if (!next) return;
    supply.value = null;
    load();
});
async function load() {
    const wanted = route.params.supply;
    try {
        const { data } = await api.get(base.value);
        if (wanted === route.params.supply) {
            supply.value = data.request;
            failed.value = '';
        }

        return true;
    } catch (error) {
        if (wanted === route.params.supply && !supply.value) failed.value = errorText(error);

        return false;
    }
}
async function send(step, body, done) {
    busy.value = step;
    try {
        supply.value = (await api.post(`${base.value}/${step}`, body)).data.request;
        // The count in the menu.
        office.refreshMembers().catch(() => {});
        toast.add({ severity: 'success', summary: supply.value.number, detail: done, life: 2800 });

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: supply.value.number, detail: errorText(error), life: 5000 });
        load();

        return false;
    } finally {
        busy.value = '';
    }
}

/** A number may have slashes in it, and a file name may not. */
const print = () => ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/pdf`, name: `${supply.value.number.replace(/[^\p{L}\p{N}.-]+/gu, '-')}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });

const deciding = ref(null);
const releasing = ref(null);
/** A dialog answers with the request as it is now, or with nothing when it did not work. */
function changed(answer) {
    if (answer) supply.value = answer;
    else load();
    office.refreshMembers().catch(() => {});
}
function cancel() {
    confirm.require({
        header: `Cancel ${supply.value.number}?`,
        message: 'Nobody has to do anything about it any more. It stays in the list as cancelled.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Cancel request', severity: 'danger' },
        accept: () => send('cancel', {}, 'The request is cancelled.'),
    });
}
</script>

<template>
    <div class="page asset-page asset-one">
        <Button label="Supplies" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push({ path: `/w/${office.slug}/supplies`, query: supply && !supply.mine ? { tab: 'all' } : {} })" />
        <section v-if="failed" class="panel"><p>{{ failed }}</p></section>
        <Skeleton v-else-if="!supply" height="16rem" border-radius="22px" />
        <template v-else>
            <section class="panel asset-head">
                <div class="asset-title"><h1>{{ supply.number }}</h1><Tag :value="supplyStatus(supply.status).label" :severity="supplyStatus(supply.status).severity" /></div>
                <p v-if="supply.approver" class="fine">Sent to {{ supply.approver }} for approval.</p>
                <div class="asset-actions">
                    <Button v-if="supply.can.decide" label="Review" icon="pi pi-verified" size="small" @click="deciding = supply" />
                    <Button v-if="supply.can.release" label="Release money" icon="pi pi-wallet" size="small" @click="releasing = supply" />
                    <Button v-if="supply.can.issue" label="Mark as issued" icon="pi pi-box" size="small" :loading="busy === 'issue'" @click="send('issue', {}, 'The items are issued.')" />
                    <Button v-if="supply.can.receive" :label="supply.mine ? 'I received it' : 'Close as received'" icon="pi pi-check" size="small" :loading="busy === 'receive'" @click="send('receive', {}, 'Received.')" />
                    <Button label="Print" icon="pi pi-print" size="small" severity="secondary" outlined @click="print" />
                    <Button v-if="supply.mine" label="Request again" size="small" severity="secondary" text @click="again = true" />
                    <Button v-if="supply.can.cancel" label="Cancel request" size="small" severity="danger" text @click="cancel" />
                </div>
            </section>
            <div class="asset-columns">
                <section class="panel">
                    <header class="card-head"><h2>{{ supply.items.length === 1 ? '1 item' : `${supply.items.length} items` }}</h2></header>
                    <SupplyItems :items="supply.items" />
                </section>
                <div class="asset-side">
                    <section v-if="supply.decision" class="panel">
                        <header class="card-head"><h2>{{ supply.decision.approved ? 'Approval' : 'Declined' }}</h2></header>
                        <div v-if="supply.decision.approved" class="supply-stamp">
                            <small>Digitally approved by</small>
                            <strong>{{ supply.decision.by }}</strong>
                            <span v-if="supply.decision.title">{{ supply.decision.title }}</span>
                            <span>{{ at(supply.decision.at) }}</span>
                            <small>Verification code <b>{{ supply.decision.code }}</b></small>
                        </div>
                        <p v-else>{{ supply.decision.by }}, {{ at(supply.decision.at) }}</p>
                        <p v-if="supply.decision.note" class="leave-reason asset-note">{{ supply.decision.note }}</p>
                    </section>
                    <section v-if="steps.length" class="panel">
                        <header class="card-head"><h2>After the approval</h2></header>
                        <ol class="asset-events">
                            <li v-for="step in steps" :key="step.key">
                                <span class="asset-event-icon"><i :class="['pi', step.done ? 'pi-check' : 'pi-clock']" aria-hidden="true" /></span>
                                <div class="setting-copy">
                                    <strong>{{ step.label }}{{ step.done?.amount ? `: ${payMoney(step.done.amount, step.done.currency)}` : '' }}</strong>
                                    <small v-if="step.done?.words">{{ step.done.words }}</small>
                                    <small>{{ step.done ? `${step.done.by}, ${at(step.done.at)}` : 'Not yet' }}</small>
                                    <button v-if="step.key === 'money' && supply.can.correct" type="button" class="text-link supply-correct" @click="releasing = supply">Correct the amount</button>
                                </div>
                            </li>
                        </ol>
                    </section>
                    <section class="panel">
                        <header class="card-head"><h2>Details</h2></header>
                        <div class="detail-rows"><div v-for="[name, value] in facts" :key="name"><span>{{ name }}</span><strong>{{ value }}</strong></div></div>
                    </section>
                </div>
            </div>
        </template>

        <SupplyDecisionDialog v-model:request="deciding" @decided="changed" />
        <SupplyMoneyDialog v-model:request="releasing" @saved="changed" />
        <SupplyForm v-model:visible="again" :from="supply" />
    </div>
</template>
