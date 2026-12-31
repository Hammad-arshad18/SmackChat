<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiSaveBar from '@/components/ui/UiSaveBar.vue';
import UiState from '@/components/ui/UiState.vue';
import { ASSISTANT } from '@/lib/assistant';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();

const assistant = ref(null);
const failed = ref('');
const problem = ref('');
const busy = ref('');
const form = reactive({ provider: '', model: '', daily_messages: 50, api_key: '' });

const url = (path = '') => `/workspaces/${office.slug}/assistant/settings${path}`;
const provider = computed(() => assistant.value.providers.find((item) => item.id === form.provider));
const model = computed(() => provider.value.models.find((item) => item.id === form.model));
const ready = computed(() => Boolean(form.api_key.trim() || provider.value.key) && form.daily_messages >= 1);
const changed = computed(() => Boolean(form.api_key.trim()) || ['provider', 'model', 'daily_messages'].some((field) => form[field] !== assistant.value[field]));
const running = computed(() => {
    const used = assistant.value.providers.find((item) => item.id === assistant.value.provider);

    return `${used.name} ${used.models.find((item) => item.id === assistant.value.model)?.name || ''}`;
});

const used = computed(() => {
    const month = assistant.value.this_month;

    return [
        { label: 'Answers with', value: running.value },
        { label: 'This month', value: `${month.messages.toLocaleString()} messages from ${month.people.toLocaleString()} ${month.people === 1 ? 'person' : 'people'}` },
        { label: 'Tokens this month', value: month.tokens.toLocaleString() },
    ];
});
/** Which provider has a key already, so that nobody has to try each of them to find out. */
const keys = computed(() => {
    const names = assistant.value.providers.filter((item) => item.key).map((item) => item.name);

    return names.length ? `A key is saved for ${names.join(' and ')}.` : 'No key is saved yet.';
});

onMounted(() => { if (office.manages) load(); });

function reset() {
    const { provider: id, model: chosen, daily_messages } = assistant.value;
    Object.assign(form, { provider: id, model: chosen, daily_messages, api_key: '' });
    problem.value = '';
}

function show(data) {
    assistant.value = data.assistant;
    reset();
    // The menu shows or hides the page at once.
    office.workspace = { ...office.workspace, assistant: data.status };
}

async function load() {
    try {
        show((await api.get(url())).data);
        failed.value = '';
    } catch (error) {
        failed.value = errorText(error);
    }
}

function choose(item) {
    if (form.provider === item.id) return;
    // Its fastest model, unless the company used another one of it.
    Object.assign(form, { provider: item.id, model: item.id === assistant.value.provider ? assistant.value.model : item.models[0].id, api_key: '' });
    problem.value = '';
}

async function save(enabled) {
    if (busy.value) return;

    const was = assistant.value.enabled;
    busy.value = enabled ? 'save' : 'off';
    problem.value = '';
    try {
        // Turning it off keeps the rest as it was saved, whatever is half filled in.
        const values = enabled
            ? { provider: form.provider, model: form.model, daily_messages: form.daily_messages, api_key: form.api_key.trim() || null }
            : { provider: assistant.value.provider, model: assistant.value.model, daily_messages: assistant.value.daily_messages };
        show((await api.put(url(), { enabled, ...values })).data);
        const summary = enabled ? (was ? `${ASSISTANT} is updated` : `${ASSISTANT} is on`) : `${ASSISTANT} is off`;
        toast.add({ severity: 'success', summary, detail: enabled && !was ? 'Everyone in the company now finds it in the menu.' : undefined, life: 3600 });
    } catch (error) {
        problem.value = errorText(error, 'Could not save that.');
    } finally {
        busy.value = '';
    }
}

function removeKey(item) {
    const inUse = assistant.value.enabled && assistant.value.provider === item.id;
    confirm.require({
        message: inUse ? `Remove the ${item.name} key? This turns ${ASSISTANT} off.` : `Remove the ${item.name} key?`,
        header: 'Remove API key',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Remove', severity: 'danger' },
        accept: async () => {
            try {
                show((await api.delete(url(`/keys/${item.id}`))).data);
                toast.add({ severity: 'success', summary: 'Key removed', life: 2600 });
            } catch (error) {
                toast.add({ severity: 'error', summary: ASSISTANT, detail: errorText(error), life: 4200 });
            }
        },
    });
}
</script>

<template>
    <div class="parts">
        <SettingsSection v-if="office.workspace.assistant?.enabled" title="For you">
            <SettingRow :label="`Show the ${ASSISTANT} button on every page`" help="Drag it to where it is out of your way. Only for you, on this device." for="set-tock-input" label-id="set-tock">
                <ToggleSwitch input-id="set-tock-input" aria-labelledby="set-tock" :model-value="ui.preferences.assistantButton" @update:model-value="ui.setPreference('assistantButton', $event)" />
            </SettingRow>
        </SettingsSection>

        <template v-if="office.manages">
            <SettingsWait v-if="!assistant" :failed="failed" @retry="load" />
            <template v-else>
                <SettingsSection :title="`${ASSISTANT}, your company's AI assistant`" :about="`For everyone in ${office.workspace.name}. It answers questions about hours, leave, people and the schedule, and prepares small jobs that each person confirms.`">
                    <template #end>
                        <UiState :tone="assistant.enabled ? 'in' : 'off'">{{ assistant.enabled ? 'On' : 'Off' }}</UiState>
                        <Button v-if="assistant.enabled" label="Turn off" severity="secondary" size="small" :loading="busy === 'off'" @click="save(false)" />
                    </template>
                    <UiFacts v-if="assistant.enabled" :items="used" />
                    <form autocomplete="off" @submit.prevent="ready && (changed || !assistant.enabled) && save(true)">
                        <SettingRow label="Provider" :help="keys" label-id="assistant-provider">
                            <UiSegment :model-value="form.provider" :options="assistant.providers.map((item) => ({ value: item.id, label: item.name }))" aria-labelledby="assistant-provider" @update:model-value="(id) => choose(assistant.providers.find((item) => item.id === id))" />
                        </SettingRow>
                        <SettingRow label="Model" :help="model?.note" label-id="assistant-model" wide>
                            <Select v-model="form.model" :options="provider.models" option-label="name" option-value="id" aria-labelledby="assistant-model">
                                <template #option="{ option }"><span class="model"><strong>{{ option.name }}</strong><small>{{ option.note }}</small></span></template>
                            </Select>
                        </SettingRow>
                        <SettingRow :label="provider.key ? `New ${provider.name} API key` : `${provider.name} API key`" for="assistant-key" help-id="assistant-key-help" stacked>
                            <template #help>
                                From your company's own account: <a class="text-link" :href="provider.key_url" target="_blank" rel="noopener noreferrer">get a key at {{ provider.company }}</a>, which bills you for use.
                                It is tried before it is saved, stored encrypted and never shown again.
                            </template>
                            <div class="key">
                                <Password
                                    v-model="form.api_key"
                                    input-id="assistant-key"
                                    :input-props="{ autocomplete: 'new-password', spellcheck: 'false', 'aria-describedby': 'assistant-key-help' }"
                                    :placeholder="provider.key ? `${provider.key} is saved. Leave empty to keep it` : ''"
                                    toggle-mask
                                    :feedback="false"
                                    fluid
                                />
                                <Button v-if="provider.key" label="Remove the saved key" severity="danger" text @click="removeKey(provider)" />
                            </div>
                        </SettingRow>
                        <SettingRow label="Messages per person each day" for="assistant-limit">
                            <InputNumber v-model="form.daily_messages" input-id="assistant-limit" :min="1" :max="1000" show-buttons :use-grouping="false" class="limit" />
                        </SettingRow>
                        <UiNotice v-if="problem" tone="danger" role="alert">{{ problem }}</UiNotice>
                        <div v-if="!assistant.enabled" class="turn-on"><Button type="submit" :label="`Turn on with ${model?.name || provider.name}`" :loading="busy === 'save'" :disabled="!ready" /></div>
                        <button v-else type="submit" hidden />
                    </form>
                </SettingsSection>

                <SettingsSection title="What it can and cannot do" about="These limits are fixed. No setting and no wording in a chat changes them.">
                    <SettingRow label="It sees what the person asking may see" help="A member cannot get a coworker's attendance through it. Of pay, assets, supplies and HR letters it only ever reads the person's own, whoever asks." />
                    <SettingRow label="It changes nothing by itself" help="Clocking in, leave, messages, channels, a status, a request for a loan, supplies or a letter, and a problem with an item wait for the person's click." />
                    <SettingRow label="It cannot delete, remove people, or touch access, billing, storage or keys" help="It decides on nothing but leave, and has no way into anyone else's pay, the database or the server." />
                    <SettingRow :label="`Questions and what is looked up for them go to ${provider.company}`" help="That can include names, hours and leave, and a person's own payslip amounts, items, requests and unread notifications when they ask about them. Never chat messages, ID numbers, addresses, bank details or leave reasons, unless someone types them in." />
                </SettingsSection>
                <UiSaveBar :shown="assistant.enabled && changed" :busy="busy === 'save'" :disabled="!ready" @save="save(true)" @discard="reset" />
            </template>
        </template>
    </div>
</template>

<style scoped>
.model { display: grid; }
.model strong { font-weight: 500; }
.model small { color: var(--muted); }

.key {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}

.key > :first-child { flex: 1 1 16rem; }
.limit :deep(.p-inputtext) { width: 7rem; }
.turn-on { padding-top: 14px; }
</style>
