<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import AccessNote from '@/components/settings/AccessNote.vue';
import ModuleSection from '@/components/settings/ModuleSection.vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import { currencies } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Whether the company keeps its assets here. */
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
const data = ref(null);
const failed = ref('');
const busy = ref('');
const currency = ref('USD');
const allCurrencies = currencies();
const url = () => `/workspaces/${office.slug}/assets/settings`;

async function load() {
    try {
        data.value = (await api.get(url())).data;
        currency.value = data.value.currency;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}
const quiet = () => { if (!busy.value) load(); };
onMounted(() => {
    window.addEventListener('smack-assets', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-assets', quiet));

async function save(key, body, done) {
    busy.value = key;
    try {
        data.value = (await api.put(url(), body)).data;
        toast.add({ severity: 'success', summary: 'Assets', detail: done, life: 2600 });
        // The menu shows or hides the page.
        office.refreshMembers().catch(() => {});
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Assets', detail: errorText(error), life: 5000 });
    } finally {
        currency.value = data.value.currency;
        busy.value = '';
    }
}
function turnOff() {
    confirm.require({
        header: 'Turn assets off?',
        message: 'The page and everyone\'s items are hidden, and nobody is reminded of late gate passes. Nothing is deleted: turn it on again and it is all there.',
        rejectProps: { label: 'Keep it on', severity: 'secondary' },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept: () => save('enabled', { enabled: false }, 'Assets are off. Nothing was deleted.'),
    });
}
</script>

<template>
    <SettingsWait v-if="!data" :failed="failed" @retry="load" />
    <div v-else class="parts">
        <ModuleSection
            title="Assets"
            about="Keep track of what the company owns: who uses it, gate passes when it leaves the office, and repairs."
            :on="data.enabled"
            :count="data.assets === 1 ? '1 asset' : `${data.assets} assets`"
            turn-on="Turn on assets"
            :busy="busy === 'enabled'"
            @on="save('enabled', { enabled: true, currency }, 'Assets are on.')"
            @off="turnOff"
        >
            <SettingRow label="Currency" help="What you usually buy in. Any other can be chosen for a single asset or repair." label-id="assets-currency" wide>
                <Select v-model="currency" :options="allCurrencies" option-label="label" option-value="value" filter aria-labelledby="assets-currency" :loading="busy === 'currency'" @change="data.enabled && save('currency', { currency }, 'Currency saved.')" />
            </SettingRow>
        </ModuleSection>
        <AccessNote>
            <p>Admins may do all of it. Everyone else sees only what they were given to use, unless the owner gives them more: seeing assets, editing them, handing them out, making gate passes, and seeing prices are separate.</p>
        </AccessNote>
    </div>
</template>
