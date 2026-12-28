<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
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
        rejectProps: { label: 'Keep it on', severity: 'secondary', text: true },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept: () => save('enabled', { enabled: false }, 'Assets are off. Nothing was deleted.'),
    });
}
</script>

<template>
    <section v-if="failed" class="panel settings-card"><p>{{ failed }}</p></section>
    <Skeleton v-else-if="!data" height="12rem" border-radius="22px" />
    <template v-else>
        <section class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>Assets</h2>
                    <p>Keep track of what the company owns: who uses it, gate passes when it leaves the office, and repairs.</p>
                </div>
                <Tag :value="data.enabled ? 'On' : 'Off'" :severity="data.enabled ? 'success' : 'secondary'" />
            </header>
            <div class="setting">
                <div class="setting-copy"><label id="assets-currency">Currency</label><small>What you usually buy in. Any other can be chosen for a single asset or repair.</small></div>
                <div class="setting-control"><Select v-model="currency" :options="allCurrencies" option-label="label" option-value="value" filter aria-labelledby="assets-currency" class="asset-currency" :loading="busy === 'currency'" @change="data.enabled && save('currency', { currency }, 'Currency saved.')" /></div>
            </div>
            <div class="settings-card-foot">
                <template v-if="data.enabled">
                    <span>{{ data.assets === 1 ? '1 asset' : `${data.assets} assets` }}</span>
                    <Button label="Turn off" size="small" severity="secondary" text :loading="busy === 'enabled'" @click="turnOff" />
                </template>
                <Button v-else label="Turn on assets" icon="pi pi-check" :loading="busy === 'enabled'" @click="save('enabled', { enabled: true, currency }, 'Assets are on.')" />
            </div>
        </section>
        <section class="panel settings-card">
            <h2>Who may do what</h2>
            <p class="asset-who">Admins may do all of it. Everyone else sees only what they were given to use, unless the owner gives them more: seeing assets, editing them, handing them out, making gate passes, and seeing prices are separate.</p>
            <div v-if="office.isOwner" class="settings-card-foot"><Button label="Open Access" icon="pi pi-key" size="small" severity="secondary" outlined @click="$router.push(`/w/${office.slug}/members/access`)" /></div>
        </section>
    </template>
</template>
