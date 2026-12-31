<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import AccessNote from '@/components/settings/AccessNote.vue';
import ModuleSection from '@/components/settings/ModuleSection.vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSave from '@/components/settings/SettingsSave.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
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
        rejectProps: { label: 'Keep it on', severity: 'secondary' },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept: () => save('enabled', { enabled: false }, 'Supplies requests are off. Nothing was deleted.'),
    });
}
const people = (names) => (names.length ? names.join(', ') : 'Nobody yet');
</script>

<template>
    <SettingsWait v-if="!data" :failed="failed" @retry="load" />
    <div v-else class="parts">
        <ModuleSection
            title="Supplies requests"
            about="Everyone can ask for office supplies. A request is approved and signed digitally, paid for, issued, and can be printed as a form."
            :on="data.enabled"
            :count="data.requests === 1 ? '1 request' : `${data.requests} requests`"
            turn-on="Turn on supplies requests"
            :busy="busy === 'enabled'"
            @on="save('enabled', { enabled: true }, 'Supplies requests are on.')"
            @off="turnOff"
        >
            <SettingRow label="Who approves" :help="office.isOwner ? 'You can always decide too. Nobody else decides on their own request: that one comes to you.' : 'Only the owner can change this.'" label-id="supplies-approver" :wide="office.isOwner">
                <Select v-if="office.isOwner" :model-value="data.approver_id ?? OWNER" :options="approvers" option-label="label" option-value="value" filter aria-labelledby="supplies-approver" :loading="busy === 'approver'" @update:model-value="(id) => save('approver', { approver_id: id || null }, 'The approver is saved.')" />
                <span v-else>{{ data.approver }}</span>
            </SettingRow>
            <SettingRow label="Cashier step" help="The amount released is entered on each approved request and printed in numbers and words." for="supplies-cashier">
                <ToggleSwitch :model-value="data.cashier" input-id="supplies-cashier" :disabled="busy === 'cashier'" @update:model-value="(on) => save('cashier', { cashier: on }, on ? 'The cashier step is on.' : 'The cashier step is off.')" />
            </SettingRow>
            <SettingRow v-if="data.cashier" label="Currency" help="What the cashier usually pays in. Another can be chosen each time." label-id="supplies-currency" wide>
                <Select :model-value="data.currency" :options="allCurrencies" option-label="label" option-value="value" filter aria-labelledby="supplies-currency" :loading="busy === 'currency'" @update:model-value="(currency) => save('currency', { currency }, 'Currency saved.')" />
            </SettingRow>
        </ModuleSection>
        <SettingsSection title="Request number">
            <template #about>The next request is {{ prefix.trim() }}{{ number }}. Requests that were made keep their number.</template>
            <form class="form-stack" @submit.prevent="save('numbering', { prefix: prefix.trim(), next_number: number }, 'Numbering saved.')">
                <div class="form-grid two">
                    <div class="field"><label for="supplies-prefix">Starts with</label><InputText id="supplies-prefix" v-model="prefix" maxlength="30" placeholder="ABC/IOSRF/" autocomplete="off" fluid /></div>
                    <div class="field"><label for="supplies-number">Next number</label><InputNumber v-model="number" input-id="supplies-number" :min="1" :max="9999999" :use-grouping="false" fluid @input="({ value }) => { number = value; }" /></div>
                </div>
                <SettingsSave :changed="numbering" :ready="Boolean(number)" :busy="busy === 'numbering'" />
            </form>
        </SettingsSection>
        <SettingsSection title="Usual items" about="People add these with one press, and can still type anything else.">
            <form class="form-stack" @submit.prevent="save('items', { usual_items: items }, 'The list is saved.')">
                <div class="field"><label for="supplies-usual">One on each line</label><Textarea id="supplies-usual" v-model="usual" rows="8" auto-resize fluid /></div>
                <SettingsSave :changed="itemsChanged" :busy="busy === 'items'" />
            </form>
        </SettingsSection>
        <AccessNote title="Who does the rest">
            <UiFacts :items="[data.cashier && { label: 'Release money', value: people(data.cashiers) }, { label: 'Issue items', value: people(data.issuers) }]" />
            <p>The owner and admins can do both. The owner gives them to other people under Access.</p>
        </AccessNote>
    </div>
</template>
