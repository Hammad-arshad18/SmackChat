<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import AccessNote from '@/components/settings/AccessNote.vue';
import ModuleSection from '@/components/settings/ModuleSection.vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import { ASSISTANT } from '@/lib/assistant';
import { currencies } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Recruitment: on or off, how long people who were not hired are kept, and whether SmackChat emails candidates. */
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
const data = ref(null);
const failed = ref('');
const busy = ref('');
const allCurrencies = currencies();
const NEVER = 0;
const keeps = [3, 6, 12, 24, 36].map((months) => ({ value: months, label: months === 12 ? 'One year' : months > 12 ? `${months / 12} years` : `${months} months` })).concat({ value: NEVER, label: 'Until someone deletes them' });
const url = () => `/workspaces/${office.slug}/recruitment/settings`;

async function load() {
    try {
        data.value = (await api.get(url())).data;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}
const quiet = () => { if (!busy.value) load(); };
onMounted(() => {
    window.addEventListener('smack-recruitment', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-recruitment', quiet));

async function save(key, body, done) {
    busy.value = key;
    try {
        data.value = (await api.put(url(), body)).data;
        toast.add({ severity: 'success', summary: 'Recruitment', detail: done, life: 2600 });
        // The menu shows or hides the page.
        office.refreshMembers().catch(() => {});
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Recruitment', detail: errorText(error), life: 5000 });
        // A switch goes back to what is saved.
        data.value = { ...data.value };
    } finally {
        busy.value = '';
    }
}
function turnOff() {
    confirm.require({
        header: 'Turn recruitment off?',
        message: 'The pages are hidden for everyone, nobody is asked for interview feedback, and no candidate is deleted while it is off. Nothing is deleted: turn it on again and it is all there.',
        rejectProps: { label: 'Keep it on', severity: 'secondary' },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept: () => save('enabled', { enabled: false }, 'Recruitment is off. Nothing was deleted.'),
    });
}
const count = (number, one, many) => (number === 1 ? `1 ${one}` : `${number} ${many}`);
</script>

<template>
    <SettingsWait v-if="!data" :failed="failed" @retry="load" />
    <div v-else class="parts">
        <ModuleSection
            title="Recruitment"
            about="Job openings, the candidates for each, interviews with colleagues, an offer, and a hire that becomes an employee here."
            :on="data.enabled"
            :count="`${count(data.openings, 'opening', 'openings')}, ${count(data.candidates, 'candidate', 'candidates')}`"
            turn-on="Turn on recruitment"
            :busy="busy === 'enabled'"
            @on="save('enabled', { enabled: true }, 'Recruitment is on.')"
            @off="turnOff"
        >
            <SettingRow label="Keep people who were not hired for" help="Counted from the last thing that happened to them. After that the profile, the CV and everything written about them is deleted. Someone who is still considered, or was hired, stays." label-id="recruitment-keep" wide>
                <Select :model-value="data.keep_months ?? NEVER" :options="keeps" option-label="label" option-value="value" aria-labelledby="recruitment-keep" :loading="busy === 'keep'" @update:model-value="(months) => save('keep', { keep_months: months || null }, 'Saved.')" />
            </SettingRow>
            <SettingRow label="Email candidates" help="The time of an interview with a calendar file, and that someone else was chosen. The recruiter reads and changes each one before it goes, and a reply goes to them." for="recruitment-emails">
                <ToggleSwitch :model-value="data.email_candidates" input-id="recruitment-emails" :disabled="busy === 'emails'" @update:model-value="(on) => save('emails', { email_candidates: on }, on ? 'Candidates can be emailed.' : 'No candidate is emailed from here.')" />
            </SettingRow>
            <SettingRow label="Currency of offers" help="What an offer usually is in. Another can be chosen each time." label-id="recruitment-currency" wide>
                <Select :model-value="data.currency" :options="allCurrencies" option-label="label" option-value="value" filter aria-labelledby="recruitment-currency" :loading="busy === 'currency'" @update:model-value="(currency) => save('currency', { currency }, 'Currency saved.')" />
            </SettingRow>
        </ModuleSection>
        <SettingsSection title="What leaves SmackChat">
            <div class="words">
                <p>CVs are files the server can read, in your company's storage. They are not end to end encrypted like chat.</p>
                <p>When a recruiter presses “Screen with {{ ASSISTANT }}”, the text of that CV goes to the AI provider your company chose for {{ ASSISTANT }}. The candidate's name, email, phone numbers, links and location are taken out first, and so are lines about age, gender, nationality and the like, as far as they can be told apart from the rest: a street address in a sentence, or a name spelled another way than in the profile, can stay. Nothing is sent unless someone presses the button, and the opinion that comes back moves nobody.</p>
            </div>
        </SettingsSection>
        <AccessNote title="Who does what">
            <p>The owner and admins recruit. The owner gives it to other people under Access, and offer amounts to an admin too. Hiring someone also takes “Invite people”.</p>
            <p>A colleague who interviews needs nothing: they see the candidates they talk to, and only their CV.</p>
            <p>When someone who was hired joins, their CV goes into their documents and waits there for approval, like any document, unless whoever hired them approves documents.</p>
        </AccessNote>
    </div>
</template>

<style scoped>
.words {
    display: grid;
    gap: 10px;
    padding-top: 12px;
    color: var(--muted);
    line-height: 1.55;
}

.words p { max-width: 72ch; }
</style>
