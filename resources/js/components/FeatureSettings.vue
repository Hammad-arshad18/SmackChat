<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { HR_FEATURES } from '@/lib/hr';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/**
 * Everything a company can turn on beside chat, in groups, so that one that needs only chat sees none of it.
 * Each is set up in its own section, which is there while it is on.
 */
const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();
const busy = ref('');
const hr = ref(null);
const failed = ref('');
const settingsOf = (path) => `/workspaces/${office.slug}/${path}/settings`;
const setsUpHr = computed(() => office.can('hr.setup'));

async function load() {
    if (!setsUpHr.value) return;
    try {
        hr.value = (await api.get(settingsOf('hr'))).data;
        failed.value = '';
    } catch (error) {
        if (!hr.value) failed.value = errorText(error);
    }
}
const quiet = () => { if (!busy.value) load(); };
onMounted(() => {
    ['smack-hr', 'smack-payroll'].forEach((name) => window.addEventListener(name, quiet));
    load();
});
onBeforeUnmount(() => ['smack-hr', 'smack-payroll'].forEach((name) => window.removeEventListener(name, quiet)));

const modules = computed(() => [
    { key: 'payroll', title: 'Payroll', needs: 'payroll.setup', icon: 'pi pi-wallet', help: 'Salaries, payslips, approval, advances, expenses and final settlements.', off: 'Nobody can open payroll or their payslips until it is on again.', setUpFirst: true },
    { key: 'assets', title: 'Assets', needs: 'assets.setup', icon: 'pi pi-box', help: 'What the company owns, who has it, and gate passes.', off: 'The page and everyone\'s items are hidden, and nobody is reminded of late gate passes.' },
    { key: 'supplies', title: 'Office supplies', needs: 'supplies.setup', icon: 'pi pi-shopping-bag', help: 'Requests that are approved, paid for, issued and printed.', off: 'The page is hidden for everyone, and nobody can ask or approve.' },
    { key: 'recruitment', title: 'Recruitment', needs: 'recruitment.setup', icon: 'pi pi-user-plus', help: 'Job openings, candidates and their CVs, interviews, offers, and hiring someone into the company.', off: 'The pages are hidden for everyone, nobody is asked for interview feedback, and no candidate is deleted.' },
].filter((row) => office.can(row.needs)).map((row) => ({ ...row, on: Boolean(office.workspace[row.key]?.enabled) })));

/** Not pay and not the office: what the company shares with itself. */
const social = computed(() => [
    { key: 'feed', title: 'Feed', needs: 'feed.setup', icon: 'pi pi-images', help: 'A place where people post words, pictures and documents, and others react and comment. Not end to end encrypted like chat.', off: 'The page is hidden for everyone, and nobody can post or comment.' },
].filter((row) => office.can(row.needs)).map((row) => ({ ...row, on: Boolean(office.workspace[row.key]?.enabled) })));

async function save(key, path, body, title, on) {
    busy.value = key;
    try {
        const { data } = await api.put(settingsOf(path), body);
        if (path === 'hr') hr.value = data;
        toast.add({ severity: 'success', summary: title, detail: on ? 'Turned on.' : 'Turned off. Nothing was deleted.', life: 2600 });
        // The menu shows or hides the pages.
        await office.refreshMembers().catch(() => {});
    } catch (error) {
        toast.add({ severity: 'error', summary: title, detail: errorText(error), life: 5000 });
        // The switch goes back to what is saved.
        if (hr.value) hr.value = { ...hr.value };
    } finally {
        busy.value = '';
    }
}
function ask(title, message, accept) {
    confirm.require({
        header: `Turn ${title} off?`,
        message: `${message} Nothing is deleted: turn it on again and it is all there.`,
        rejectProps: { label: 'Keep it on', severity: 'secondary', text: true },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept,
    });
}
function turnModule(row, on) {
    if (!on) ask(row.title, row.off, () => save(row.key, row.key, { enabled: false }, row.title, false));
    // Its currency stays once there is a payroll, so it is chosen first.
    else if (row.setUpFirst) router.push({ hash: `#${row.key}` });
    else save(row.key, row.key, { enabled: true }, row.title, true);
}
function turnHr(on) {
    if (on) save('hr', 'hr', { enabled: true }, 'HR management', true);
    else ask('HR management', 'Its pages are hidden for everyone, and nobody is reminded of what expires.', () => save('hr', 'hr', { enabled: false }, 'HR management', false));
}
function turnPart(part, on) {
    const features = HR_FEATURES.map((item) => item.value).filter((value) => (value === part.value ? on : hr.value.features.includes(value)));
    save(part.value, 'hr', { features }, part.label, on);
}
/** Why a part that is on does nothing yet. */
const lacks = (part) => {
    if (part.value !== 'gratuity' || !hr.value.features.includes('gratuity')) return '';
    if (!hr.value.payroll_on) return 'Waiting for Payroll: turn it on below and enter salaries.';

    return hr.value.service_pay_set ? '' : 'Say in Payroll how many days of pay each year is worth, under “When someone leaves”.';
};
</script>

<template>
    <section v-if="setsUpHr" class="panel settings-card">
        <p v-if="failed">{{ failed }}</p>
        <Skeleton v-else-if="!hr" height="6rem" border-radius="14px" />
        <template v-else>
            <header class="settings-card-head">
                <div><h2 id="feature-hr">HR management</h2><p>For companies that look after their employees here. Off, nobody sees any of it.</p></div>
                <ToggleSwitch :model-value="hr.enabled" aria-labelledby="feature-hr" :disabled="busy === 'hr'" @update:model-value="turnHr" />
            </header>
            <template v-if="hr.enabled">
                <div v-for="part in HR_FEATURES" :key="part.value" class="setting feature-row">
                    <span class="stat-icon"><i :class="part.icon" aria-hidden="true" /></span>
                    <div class="setting-copy"><label :for="`feature-${part.value}`">{{ part.label }}</label><small>{{ part.help }}</small><small v-if="lacks(part)" class="asset-problem">{{ lacks(part) }}</small></div>
                    <div class="setting-control"><ToggleSwitch :model-value="hr.features.includes(part.value)" :input-id="`feature-${part.value}`" :disabled="busy === part.value" @update:model-value="(on) => turnPart(part, on)" /></div>
                </div>
                <div class="settings-card-foot"><span>Reminder days, checklist and letter templates</span><Button label="Set up HR" size="small" severity="secondary" outlined @click="router.push({ hash: '#hr' })" /></div>
            </template>
        </template>
    </section>
    <section v-if="modules.length" class="panel settings-card">
        <header class="settings-card-head"><div><h2>Pay, office and hiring</h2><p>Each works by itself.</p></div></header>
        <div v-for="row in modules" :key="row.key" class="setting feature-row">
            <span class="stat-icon"><i :class="row.icon" aria-hidden="true" /></span>
            <div class="setting-copy"><label :for="`feature-${row.key}`">{{ row.title }}</label><small>{{ row.help }}</small></div>
            <div class="setting-control">
                <Button v-if="row.on" label="Set up" size="small" severity="secondary" text :aria-label="`Set up ${row.title}`" @click="router.push({ hash: `#${row.key}` })" />
                <ToggleSwitch :model-value="row.on" :input-id="`feature-${row.key}`" :disabled="busy === row.key" @update:model-value="(on) => turnModule(row, on)" />
            </div>
        </div>
    </section>
    <section v-if="social.length" class="panel settings-card">
        <header class="settings-card-head"><div><h2>Company life</h2><p>What people share with the whole company.</p></div></header>
        <div v-for="row in social" :key="row.key" class="setting feature-row">
            <span class="stat-icon"><i :class="row.icon" aria-hidden="true" /></span>
            <div class="setting-copy"><label :for="`feature-${row.key}`">{{ row.title }}</label><small>{{ row.help }}</small></div>
            <div class="setting-control">
                <Button v-if="row.on" label="Set up" size="small" severity="secondary" text :aria-label="`Set up ${row.title}`" @click="router.push({ hash: `#${row.key}` })" />
                <ToggleSwitch :model-value="row.on" :input-id="`feature-${row.key}`" :disabled="busy === row.key" @update:model-value="(on) => turnModule(row, on)" />
            </div>
        </div>
    </section>
    <section v-if="office.manages" class="panel settings-card">
        <header class="settings-card-head">
            <div><h2>{{ ASSISTANT }}</h2><p>The assistant that answers questions. It needs an API key of your company.</p></div>
            <Button :label="office.workspace.assistant?.enabled ? 'Set up' : 'Turn on'" size="small" severity="secondary" outlined @click="router.push({ hash: '#assistant' })" />
        </header>
    </section>
</template>
