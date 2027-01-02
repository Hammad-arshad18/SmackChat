<script setup>
/** What can be done with a gate pass, with the dialogs it takes: receiving what comes back, its date and contact, printing and cancelling it. */
import { computed, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import UiActions from '@/components/ui/UiActions.vue';
import { GONE, outcomeLabel } from '@/lib/assets';
import { currencies } from '@/lib/payroll';
import { useChange } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone } from '@/time';
import { useToast } from '@/toast';

const props = defineProps({ pass: { type: Object, required: true }, beside: { type: Boolean, default: false } });
/** With the gate pass as it is now, or with nothing when it has to be looked up again. */
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const { busy, send } = useChange(() => props.pass.number, (data) => emit('changed', data?.pass ?? null));
const money = currencies();
const options = ref(null);
const base = computed(() => `/workspaces/${office.slug}/gate-passes/${props.pass.ref}`);
const arrives = computed(() => props.pass.reason === 'transfer');

const print = () => ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/pdf`, name: `${props.pass.number}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });

const changing = ref(false);
const change = reactive({ expected_on: '', contact: '', phone: '' });
function startChange() {
    Object.assign(change, { expected_on: props.pass.expected_on || '', contact: props.pass.contact || '', phone: props.pass.phone || '' });
    changing.value = true;
}
async function saveChange() {
    if (await send('change', () => api.put(base.value, { expected_on: change.expected_on || null, contact: change.contact.trim() || null, phone: change.phone.trim() || null }), 'Saved.')) changing.value = false;
}

const receiving = ref(false);
const loading = ref(false);
const receivedOn = ref('');
const rows = ref([]);
/** Zero is nobody: it goes into stock. */
const STOCK = 0;
/** Back to whoever had it is part of receiving. To someone else is handing it out. */
const targetsFor = (row) => [{ value: STOCK, label: 'Into stock' }, ...office.members.filter((member) => office.can('assets.assign') || member.id === row.asset.holder?.id).map((member) => ({ value: member.id, label: member.name }))];
const outcomes = computed(() => (props.pass.outcomes || []).map((value) => ({ value, label: outcomeLabel(value, props.pass.reason) })));
const picked = computed(() => rows.value.filter((row) => row.picked));
async function startReceive() {
    receivedOn.value = isoDateInZone(office.workspace.timezone);
    loading.value = true;
    try {
        options.value ??= (await api.get(`/workspaces/${office.slug}/assets/options`)).data;
    } catch (error) {
        toast.add({ severity: 'error', summary: props.pass.number, detail: errorText(error), life: 4500 });

        return;
    } finally {
        loading.value = false;
    }
    rows.value = props.pass.items.filter((item) => !item.outcome).map((item) => ({
        id: item.id, asset: item.asset, picked: true, outcome: props.pass.outcomes[0],
        // Back to whoever had it, when they are still here.
        to: item.asset.holder?.here ? item.asset.holder.id : STOCK,
        office_id: props.pass.to_office_id ?? item.asset.office_id, cost: null, currency: options.value.currency, note: '',
    }));
    receiving.value = true;
}
async function receive() {
    const items = picked.value.map((row) => {
        const gone = GONE.includes(row.outcome);

        return {
            id: row.id, outcome: row.outcome, user_id: gone || row.to === STOCK ? null : row.to, office_id: !gone && row.to === STOCK ? row.office_id : null,
            cost: row.cost, currency: row.cost === null ? null : row.currency, note: row.note.trim() || null,
        };
    });
    if (await send('receive', () => api.post(`${base.value}/receive`, { on: receivedOn.value, items }), 'Received.')) receiving.value = false;
}
function cancel() {
    confirm.require({
        header: `Cancel ${props.pass.number}?`,
        message: 'For a gate pass that was made by mistake. Its assets go back to where they were.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Cancel gate pass', severity: 'danger' },
        accept: () => send('cancel', () => api.post(`${base.value}/cancel`), 'The gate pass is cancelled.'),
    });
}

const actions = computed(() => {
    const handles = office.can('assets.passes');
    const open = props.pass.status === 'out';

    return [
        handles && open && { key: 'receive', label: arrives.value ? 'Arrived' : 'Received back', icon: 'pi pi-sign-in', main: true, run: startReceive },
        { key: 'print', label: 'Print', icon: 'pi pi-print', run: print },
        handles && open && { key: 'change', label: 'Change date or contact', icon: 'pi pi-pencil', run: startChange },
        handles && props.pass.can_cancel && { key: 'cancel', label: 'Cancel gate pass', icon: 'pi pi-times', danger: true, run: cancel },
    ].filter(Boolean);
});
</script>

<template>
    <UiActions :actions="actions" :of="pass.number" :busy="loading ? 'receive' : busy" :beside="beside" :front="2" />

    <Dialog v-model:visible="changing" modal :style="{ width: '28rem' }" class="smack-dialog" header="Change date or contact">
        <form class="form-stack" @submit.prevent="saveChange">
            <div v-if="pass.comes_back" class="field"><label for="change-date">Expected back</label><DateField v-model="change.expected_on" input-id="change-date" /></div>
            <div class="field"><label for="change-contact">Contact</label><InputText id="change-contact" v-model="change.contact" maxlength="120" autocomplete="off" fluid /></div>
            <div class="field"><label for="change-phone">Phone</label><InputText id="change-phone" v-model="change.phone" type="tel" maxlength="40" autocomplete="off" fluid /></div>
            <div class="dialog-actions"><Button label="Cancel" type="button" severity="secondary" @click="changing = false" /><Button label="Save" type="submit" :loading="busy === 'change'" /></div>
        </form>
    </Dialog>

    <Dialog v-model:visible="receiving" modal :style="{ width: '36rem' }" class="smack-dialog" :header="arrives ? 'What arrived?' : 'What came back?'">
        <form class="form-stack" @submit.prevent="receive">
            <div class="field"><label for="receive-date">Date</label><DateField v-model="receivedOn" input-id="receive-date" required /></div>
            <fieldset v-for="row in rows" :key="row.id" class="received">
                <legend class="sr-only">{{ row.asset.name }}</legend>
                <div class="received-head">
                    <Checkbox v-if="rows.length > 1" v-model="row.picked" binary :input-id="`receive-${row.id}`" />
                    <component :is="rows.length > 1 ? 'label' : 'span'" :for="rows.length > 1 ? `receive-${row.id}` : undefined"><strong>{{ row.asset.name }}</strong> <small class="muted">{{ row.asset.tag }}</small></component>
                </div>
                <div v-if="row.picked" class="form-grid two">
                    <div class="field"><label :id="`outcome-${row.id}`">Result</label><Select v-model="row.outcome" :options="outcomes" option-label="label" option-value="value" :aria-labelledby="`outcome-${row.id}`" fluid /></div>
                    <div v-if="!GONE.includes(row.outcome)" class="field"><label :id="`to-${row.id}`">Goes to</label><Select v-model="row.to" :options="targetsFor(row)" option-label="label" option-value="value" filter :aria-labelledby="`to-${row.id}`" fluid /></div>
                    <div v-if="!GONE.includes(row.outcome) && row.to === STOCK && options.offices.length > 1" class="field"><label :id="`office-${row.id}`">Kept at</label><Select v-model="row.office_id" :options="options.offices" option-label="name" option-value="id" :aria-labelledby="`office-${row.id}`" fluid /></div>
                    <div v-if="pass.reason === 'repair' && office.can('assets.prices')" class="field">
                        <label :for="`cost-${row.id}`">Repair cost</label>
                        <div class="money-row">
                            <MoneyField :key="row.currency" v-model="row.cost" :input-id="`cost-${row.id}`" :currency="row.currency" />
                            <Select v-model="row.currency" :options="money" option-label="label" option-value="value" filter :aria-label="`Currency for ${row.asset.name}`"><template #value="{ value }">{{ value }}</template></Select>
                        </div>
                    </div>
                    <div class="field"><label :for="`note-${row.id}`">Note</label><InputText :id="`note-${row.id}`" v-model="row.note" maxlength="500" :placeholder="pass.reason === 'repair' ? 'New screen' : ''" autocomplete="off" fluid /></div>
                </div>
            </fieldset>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="receiving = false" />
                <Button :label="rows.length > 1 ? `Save ${picked.length} of ${rows.length}` : 'Save'" type="submit" :loading="busy === 'receive'" :disabled="!picked.length || !receivedOn" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.received {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    min-width: 0;
    margin: 0;
    padding: 16px 0 0;
    border: 0;
    border-top: 1px solid var(--line);
}

.received-head {
    display: flex;
    align-items: center;
    gap: 10px;
}
</style>
