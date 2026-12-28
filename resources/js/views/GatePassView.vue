<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import { useAssetRefresh } from '@/assets';
import MoneyField from '@/components/MoneyField.vue';
import { GONE, outcomeLabel, passReason, passStatus } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { currencies, payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone } from '@/time';
import { useToast } from '@/toast';

/** One gate pass: printing it, following up on it, and receiving what comes back. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const pass = ref(null);
const failed = ref('');
const busy = ref('');
const options = ref(null);
const money = currencies();
const base = computed(() => `/workspaces/${office.slug}/gate-passes/${route.params.pass}`);
const today = computed(() => isoDateInZone(office.workspace.timezone));
const open = computed(() => pass.value?.status === 'out');
const handles = computed(() => office.can('assets.passes'));
const facts = computed(() => [
    ['Reason', passReason(pass.value.reason)],
    ['Going to', pass.value.destination],
    ['Contact', [pass.value.contact, pass.value.phone].filter(Boolean).join(', ')],
    ['Carried by', pass.value.carried_by],
    ['Left on', shortDay(pass.value.issued_on)],
    ['Expected back', pass.value.comes_back ? shortDay(pass.value.expected_on) || 'Not known yet' : 'Not coming back'],
    ['Issued by', pass.value.issued_by],
].filter(([, value]) => value));

useAssetRefresh(load);
watch(() => route.params.pass, (next) => {
    if (!next) return;
    pass.value = null;
    load();
});
async function load() {
    const wanted = route.params.pass;
    try {
        const { data } = await api.get(base.value);
        if (wanted === route.params.pass) {
            pass.value = data.pass;
            failed.value = '';
        }

        return true;
    } catch (error) {
        if (wanted === route.params.pass && !pass.value) failed.value = errorText(error);

        return false;
    }
}
async function send(key, request, done) {
    busy.value = key;
    try {
        pass.value = (await request()).data.pass;
        // The count in the menu.
        office.refreshMembers().catch(() => {});
        if (done) toast.add({ severity: 'success', summary: pass.value.number, detail: done, life: 2800 });

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: pass.value.number, detail: errorText(error), life: 5000 });
        load();

        return false;
    } finally {
        busy.value = '';
    }
}

const print = () => ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/pdf`, name: `${pass.value.number}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });

const note = ref('');
async function addNote() {
    if (await send('note', () => api.post(`${base.value}/notes`, { note: note.value.trim() }))) note.value = '';
}

const changing = ref(false);
const change = reactive({ expected_on: '', contact: '', phone: '' });
function startChange() {
    Object.assign(change, { expected_on: pass.value.expected_on || '', contact: pass.value.contact || '', phone: pass.value.phone || '' });
    changing.value = true;
}
async function saveChange() {
    if (await send('change', () => api.put(base.value, { expected_on: change.expected_on || null, contact: change.contact.trim() || null, phone: change.phone.trim() || null }), 'Saved.')) changing.value = false;
}

const receiving = ref(false);
const receivedOn = ref('');
const rows = ref([]);
/** Zero is nobody: it goes into stock. */
const STOCK = 0;
/** Back to whoever had it is part of receiving. To someone else is handing it out. */
const targetsFor = (row) => [{ value: STOCK, label: 'Into stock' }, ...office.members.filter((member) => office.can('assets.assign') || member.id === row.asset.holder?.id).map((member) => ({ value: member.id, label: member.name }))];
const outcomes = computed(() => (pass.value?.outcomes || []).map((value) => ({ value, label: outcomeLabel(value, pass.value.reason) })));
const picked = computed(() => rows.value.filter((row) => row.picked));
async function startReceive() {
    receivedOn.value = today.value;
    busy.value = 'receive';
    try {
        options.value ??= (await api.get(`/workspaces/${office.slug}/assets/options`)).data;
    } catch (error) {
        toast.add({ severity: 'error', summary: pass.value.number, detail: errorText(error), life: 4500 });

        return;
    } finally {
        busy.value = '';
    }
    rows.value = pass.value.items.filter((item) => !item.outcome).map((item) => ({
        id: item.id, asset: item.asset, picked: true, outcome: pass.value.outcomes[0],
        // Back to whoever had it, when they are still here.
        to: item.asset.holder?.here ? item.asset.holder.id : STOCK,
        office_id: pass.value.to_office_id ?? item.asset.office_id, cost: null, currency: options.value.currency, note: '',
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
        header: `Cancel ${pass.value.number}?`,
        message: 'For a gate pass that was made by mistake. Its assets go back to where they were.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Cancel gate pass', severity: 'danger' },
        accept: () => send('cancel', () => api.post(`${base.value}/cancel`), 'The gate pass is cancelled.'),
    });
}
</script>

<template>
    <div class="page asset-page asset-one">
        <Button label="Gate passes" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push({ path: `/w/${office.slug}/assets`, query: { tab: 'passes' } })" />
        <section v-if="failed" class="panel"><p>{{ failed }}</p></section>
        <Skeleton v-else-if="!pass" height="16rem" border-radius="22px" />
        <template v-else>
            <section class="panel asset-head">
                <div class="asset-title"><h1>{{ pass.number }}</h1><Tag :value="passStatus(pass, today).label" :severity="passStatus(pass, today).severity" /></div>
                <div class="asset-actions">
                    <Button v-if="handles && open" :label="pass.reason === 'transfer' ? 'Arrived' : 'Received back'" icon="pi pi-sign-in" size="small" :loading="busy === 'receive'" @click="startReceive" />
                    <Button label="Print" icon="pi pi-print" size="small" severity="secondary" outlined @click="print" />
                    <Button v-if="handles && open" label="Change date or contact" size="small" severity="secondary" text @click="startChange" />
                    <Button v-if="handles && pass.can_cancel" label="Cancel gate pass" size="small" severity="danger" text @click="cancel" />
                </div>
            </section>
            <div class="asset-columns">
                <div class="asset-side">
                    <section class="panel">
                        <header class="card-head"><h2>{{ pass.items.length === 1 ? 'Asset' : `${pass.items.length} assets` }}</h2></header>
                        <ul class="asset-list">
                            <li v-for="item in pass.items" :key="item.id">
                                <div class="setting-copy">
                                    <strong><RouterLink :to="`/w/${office.slug}/assets/${item.asset.ref}`">{{ item.asset.name }}</RouterLink></strong>
                                    <small>{{ [item.asset.tag, item.asset.serial, item.asset.holder ? `used by ${item.asset.holder.name}` : ''].filter(Boolean).join(' · ') }}</small>
                                    <small v-if="open && pass.reason === 'repair' && item.asset.warranty_until >= today" class="asset-covered">Under warranty until {{ shortDay(item.asset.warranty_until) }}</small>
                                    <small v-if="item.outcome">{{ shortDay(item.settled_on) }}{{ item.note ? ` · ${item.note}` : '' }}</small>
                                </div>
                                <strong v-if="item.cost !== null" class="pay-amount">{{ payMoney(item.cost, item.currency) }}</strong>
                                <Tag v-if="item.outcome" :value="outcomeLabel(item.outcome, pass.reason)" :severity="['back', 'fixed'].includes(item.outcome) ? 'success' : 'warn'" />
                                <Tag v-else-if="open" value="Out" severity="info" />
                            </li>
                        </ul>
                    </section>
                    <section class="panel">
                        <header class="card-head"><h2>Follow-up</h2></header>
                        <form v-if="handles" class="asset-follow" @submit.prevent="addNote">
                            <InputText v-model="note" maxlength="1000" placeholder="Called the shop, waiting for the part" aria-label="Follow-up note" autocomplete="off" fluid />
                            <Button label="Add" type="submit" :loading="busy === 'note'" :disabled="!note.trim()" />
                        </form>
                        <p v-else-if="!pass.notes.length" class="fine">No notes yet.</p>
                        <ol v-if="pass.notes.length" class="asset-events">
                            <li v-for="row in pass.notes" :key="row.id">
                                <span class="asset-event-icon"><i class="pi pi-comment" aria-hidden="true" /></span>
                                <div class="setting-copy"><strong>{{ row.note }}</strong><small>{{ shortDay(row.on) }} · {{ row.by }}</small></div>
                            </li>
                        </ol>
                    </section>
                </div>
                <section class="panel">
                    <header class="card-head"><h2>Details</h2></header>
                    <div class="detail-rows"><div v-for="[name, value] in facts" :key="name"><span>{{ name }}</span><strong>{{ value }}</strong></div></div>
                    <p v-if="pass.note" class="leave-reason asset-note">{{ pass.note }}</p>
                </section>
            </div>
        </template>

        <Dialog v-model:visible="changing" modal :style="{ width: '28rem' }" class="smack-dialog" header="Change date or contact">
            <form class="form-stack" @submit.prevent="saveChange">
                <div v-if="pass.comes_back" class="field"><label for="change-date">Expected back</label><DateField v-model="change.expected_on" input-id="change-date" /></div>
                <div class="field"><label for="change-contact">Contact</label><InputText id="change-contact" v-model="change.contact" maxlength="120" autocomplete="off" fluid /></div>
                <div class="field"><label for="change-phone">Phone</label><InputText id="change-phone" v-model="change.phone" type="tel" maxlength="40" autocomplete="off" fluid /></div>
                <div class="dialog-actions"><Button label="Cancel" type="button" text severity="secondary" @click="changing = false" /><Button label="Save" type="submit" :loading="busy === 'change'" /></div>
            </form>
        </Dialog>

        <Dialog v-model:visible="receiving" modal :style="{ width: '36rem' }" class="smack-dialog" :header="pass?.reason === 'transfer' ? 'What arrived?' : 'What came back?'">
            <form class="form-stack" @submit.prevent="receive">
                <div class="field"><label for="receive-date">Date</label><DateField v-model="receivedOn" input-id="receive-date" required /></div>
                <fieldset v-for="row in rows" :key="row.id" class="asset-receive">
                    <legend class="sr-only">{{ row.asset.name }}</legend>
                    <div class="asset-receive-head">
                        <Checkbox v-if="rows.length > 1" v-model="row.picked" binary :input-id="`receive-${row.id}`" />
                        <component :is="rows.length > 1 ? 'label' : 'span'" :for="rows.length > 1 ? `receive-${row.id}` : undefined"><strong>{{ row.asset.name }}</strong> <small>{{ row.asset.tag }}</small></component>
                    </div>
                    <div v-if="row.picked" class="form-grid two">
                        <div class="field"><label :id="`outcome-${row.id}`">Result</label><Select v-model="row.outcome" :options="outcomes" option-label="label" option-value="value" :aria-labelledby="`outcome-${row.id}`" fluid /></div>
                        <div v-if="!GONE.includes(row.outcome)" class="field"><label :id="`to-${row.id}`">Goes to</label><Select v-model="row.to" :options="targetsFor(row)" option-label="label" option-value="value" filter :aria-labelledby="`to-${row.id}`" fluid /></div>
                        <div v-if="!GONE.includes(row.outcome) && row.to === STOCK && options.offices.length > 1" class="field"><label :id="`office-${row.id}`">Kept at</label><Select v-model="row.office_id" :options="options.offices" option-label="name" option-value="id" :aria-labelledby="`office-${row.id}`" fluid /></div>
                        <div v-if="pass.reason === 'repair' && office.can('assets.prices')" class="field">
                            <label :for="`cost-${row.id}`">Repair cost</label>
                            <div class="asset-price">
                                <MoneyField :key="row.currency" v-model="row.cost" :input-id="`cost-${row.id}`" :currency="row.currency" />
                                <Select v-model="row.currency" :options="money" option-label="label" option-value="value" filter :aria-label="`Currency for ${row.asset.name}`"><template #value="{ value }">{{ value }}</template></Select>
                            </div>
                        </div>
                        <div class="field"><label :for="`note-${row.id}`">Note</label><InputText :id="`note-${row.id}`" v-model="row.note" maxlength="500" :placeholder="pass.reason === 'repair' ? 'New screen' : ''" autocomplete="off" fluid /></div>
                    </div>
                </fieldset>
                <div class="dialog-actions">
                    <Button label="Cancel" type="button" text severity="secondary" @click="receiving = false" />
                    <Button :label="rows.length > 1 ? `Save ${picked.length} of ${rows.length}` : 'Save'" type="submit" :loading="busy === 'receive'" :disabled="!picked.length || !receivedOn" />
                </div>
            </form>
        </Dialog>
    </div>
</template>
