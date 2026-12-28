<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import { currencies } from '@/lib/payroll';
import { linesOf } from '@/lib/supplies';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Supplies requests: on or off, who approves, the numbering, the cashier, and the usual items. */
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
const data = ref(null);
const failed = ref('');
const busy = ref('');
const allCurrencies = currencies();
const prefix = ref('');
const number = ref(1);
const usual = ref('');
const url = () => `/workspaces/${office.slug}/supplies/settings`;

/** Zero is whoever owns the workspace. */
const OWNER = 0;
const owner = computed(() => office.members.find((member) => member.role === 'owner'));
const approvers = computed(() => [
    { value: OWNER, label: `${owner.value?.name || 'The owner'} (owner)` },
    ...office.members.filter((member) => member.role !== 'owner').map((member) => ({ value: member.id, label: member.name })),
]);
const numbering = computed(() => prefix.value.trim() !== data.value.prefix || number.value !== data.value.next_number);
const items = computed(() => linesOf(usual.value));
const itemsChanged = computed(() => JSON.stringify(items.value) !== JSON.stringify(data.value.usual_items));

function take(answer) {
    data.value = answer;
    prefix.value = answer.prefix;
    number.value = answer.next_number;
    usual.value = answer.usual_items.join('\n');
}
async function load() {
    try {
        take((await api.get(url())).data);
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}
/** Someone else's change does not wipe what is being typed here. */
const quiet = () => { if (!busy.value && data.value && !numbering.value && !itemsChanged.value) load(); };
onMounted(() => {
    window.addEventListener('smack-supplies', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-supplies', quiet));

async function save(key, body, done) {
    busy.value = key;
    // The other part of the page may be half typed.
    const typed = { prefix: prefix.value, number: number.value, usual: usual.value };
    const keep = { numbering: key !== 'numbering' && numbering.value, items: key !== 'items' && itemsChanged.value };
    try {
        take((await api.put(url(), body)).data);
        if (keep.numbering) {
            prefix.value = typed.prefix;
            number.value = typed.number;
        }
        if (keep.items) usual.value = typed.usual;
        toast.add({ severity: 'success', summary: 'Supplies', detail: done, life: 2600 });
        // The menu shows or hides the page.
        office.refreshMembers().catch(() => {});
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Supplies', detail: errorText(error), life: 5000 });
        // A switch or a list goes back to what is saved; typed text stays to be put right.
        data.value = { ...data.value };
    } finally {
        busy.value = '';
    }
}
function turnOff() {
    confirm.require({
        header: 'Turn supplies requests off?',
        message: 'The page is hidden for everyone, and nobody can ask or approve. Nothing is deleted: turn it on again and it is all there.',
        rejectProps: { label: 'Keep it on', severity: 'secondary', text: true },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept: () => save('enabled', { enabled: false }, 'Supplies requests are off. Nothing was deleted.'),
    });
}
const people = (names) => (names.length ? names.join(', ') : 'Nobody yet');
</script>

<template>
    <section v-if="failed" class="panel settings-card"><p>{{ failed }}</p></section>
    <Skeleton v-else-if="!data" height="12rem" border-radius="22px" />
    <template v-else>
        <section class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>Supplies requests</h2>
                    <p>Everyone can ask for office supplies. A request is approved and signed digitally, paid for, issued, and can be printed as a form.</p>
                </div>
                <Tag :value="data.enabled ? 'On' : 'Off'" :severity="data.enabled ? 'success' : 'secondary'" />
            </header>
            <div class="setting">
                <div class="setting-copy"><label id="supplies-approver">Who approves</label><small>{{ office.isOwner ? 'You can always decide too. Nobody else decides on their own request: that one comes to you.' : 'Only the owner can change this.' }}</small></div>
                <div class="setting-control"><Select v-if="office.isOwner" :model-value="data.approver_id ?? OWNER" :options="approvers" option-label="label" option-value="value" filter aria-labelledby="supplies-approver" class="asset-currency" :loading="busy === 'approver'" @update:model-value="(id) => save('approver', { approver_id: id || null }, 'The approver is saved.')" /><strong v-else>{{ data.approver }}</strong></div>
            </div>
            <div class="setting">
                <div class="setting-copy"><label for="supplies-cashier">Cashier step</label><small>The amount released is entered on each approved request and printed in numbers and words.</small></div>
                <div class="setting-control"><ToggleSwitch :model-value="data.cashier" input-id="supplies-cashier" :disabled="busy === 'cashier'" @update:model-value="(on) => save('cashier', { cashier: on }, on ? 'The cashier step is on.' : 'The cashier step is off.')" /></div>
            </div>
            <div v-if="data.cashier" class="setting">
                <div class="setting-copy"><label id="supplies-currency">Currency</label><small>What the cashier usually pays in. Another can be chosen each time.</small></div>
                <div class="setting-control"><Select :model-value="data.currency" :options="allCurrencies" option-label="label" option-value="value" filter aria-labelledby="supplies-currency" class="asset-currency" :loading="busy === 'currency'" @update:model-value="(currency) => save('currency', { currency }, 'Currency saved.')" /></div>
            </div>
            <div class="settings-card-foot">
                <template v-if="data.enabled">
                    <span>{{ data.requests === 1 ? '1 request' : `${data.requests} requests` }}</span>
                    <Button label="Turn off" size="small" severity="secondary" text :loading="busy === 'enabled'" @click="turnOff" />
                </template>
                <Button v-else label="Turn on supplies requests" icon="pi pi-check" :loading="busy === 'enabled'" @click="save('enabled', { enabled: true }, 'Supplies requests are on.')" />
            </div>
        </section>
        <section class="panel settings-card">
            <h2>Request number</h2>
            <form class="form-stack" @submit.prevent="save('numbering', { prefix: prefix.trim(), next_number: number }, 'Numbering saved.')">
                <div class="form-grid two">
                    <div class="field"><label for="supplies-prefix">Starts with</label><InputText id="supplies-prefix" v-model="prefix" maxlength="30" placeholder="ABC/IOSRF/" autocomplete="off" fluid /></div>
                    <div class="field"><label for="supplies-number">Next number</label><InputNumber v-model="number" input-id="supplies-number" :min="1" :max="9999999" :use-grouping="false" fluid @input="({ value }) => { number = value; }" /></div>
                </div>
                <p class="fine">The next request is <strong>{{ prefix.trim() }}{{ number }}</strong>. Requests that were made keep their number.</p>
                <div class="settings-card-foot"><Button label="Save" type="submit" size="small" :loading="busy === 'numbering'" :disabled="!numbering || !number" /></div>
            </form>
        </section>
        <section class="panel settings-card">
            <h2>Usual items</h2>
            <form class="form-stack" @submit.prevent="save('items', { usual_items: items }, 'The list is saved.')">
                <div class="field"><label for="supplies-usual">One on each line</label><Textarea id="supplies-usual" v-model="usual" rows="8" auto-resize fluid /><p class="fine">People add these with one press, and can still type anything else.</p></div>
                <div class="settings-card-foot"><Button label="Save" type="submit" size="small" :loading="busy === 'items'" :disabled="!itemsChanged" /></div>
            </form>
        </section>
        <section class="panel settings-card">
            <h2>Who does the rest</h2>
            <div class="detail-rows">
                <div v-if="data.cashier"><span>Release money</span><strong>{{ people(data.cashiers) }}</strong></div>
                <div><span>Issue items</span><strong>{{ people(data.issuers) }}</strong></div>
            </div>
            <p class="asset-who">The owner and admins can do both. The owner gives them to other people under Access.</p>
            <div v-if="office.isOwner" class="settings-card-foot"><Button label="Open Access" icon="pi pi-key" size="small" severity="secondary" outlined @click="$router.push(`/w/${office.slug}/members/access`)" /></div>
        </section>
    </template>
</template>
