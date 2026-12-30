<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import TockMark from '@/components/TockMark.vue';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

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

onMounted(() => { if (office.manages) load(); });

function show(data) {
    assistant.value = data.assistant;
    Object.assign(form, { provider: data.assistant.provider, model: data.assistant.model, daily_messages: data.assistant.daily_messages, api_key: '' });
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
        icon: 'pi pi-key',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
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
    <section v-if="office.workspace.assistant?.enabled" class="panel settings-card">
        <header class="settings-card-head tock-intro">
            <TockMark :size="44" />
            <div>
                <h2>{{ ASSISTANT }}, wherever you are</h2>
                <p>Keep {{ ASSISTANT }} at hand while you read a chat or look at your hours.</p>
            </div>
        </header>
        <div class="setting">
            <div class="setting-copy">
                <label id="set-tock" for="set-tock-input">Show the {{ ASSISTANT }} button on every page</label>
                <small>Drag it to where it is out of your way. Only for you, on this device.</small>
            </div>
            <div class="setting-control">
                <ToggleSwitch input-id="set-tock-input" aria-labelledby="set-tock" :model-value="ui.preferences.assistantButton" @update:model-value="ui.setPreference('assistantButton', $event)" />
            </div>
        </div>
    </section>

    <template v-if="!office.manages" />

    <section v-else-if="failed" class="panel settings-card">
        <p class="fine">{{ failed }}</p>
        <div class="settings-actions"><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></div>
    </section>

    <section v-else-if="!assistant" class="panel settings-card" aria-busy="true"><Skeleton height="14rem" /></section>

    <template v-else>
        <section class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>{{ ASSISTANT }}, your company's AI assistant</h2>
                    <p>For everyone in {{ office.workspace.name }}. It answers questions about hours, leave, people and the schedule, and prepares small jobs that each person confirms.</p>
                </div>
                <Tag :value="assistant.enabled ? 'On' : 'Off'" :severity="assistant.enabled ? 'success' : 'secondary'" />
            </header>

            <dl v-if="assistant.enabled" class="settings-facts account-facts">
                <div><dt>Answers with</dt><dd>{{ running }}</dd></div>
                <div><dt>Messages this month</dt><dd>{{ assistant.this_month.messages.toLocaleString() }}</dd></div>
                <div><dt>People using it</dt><dd>{{ assistant.this_month.people.toLocaleString() }}</dd></div>
                <div><dt>Tokens this month</dt><dd>{{ assistant.this_month.tokens.toLocaleString() }}</dd></div>
            </dl>

            <form class="form-stack assistant-setup" autocomplete="off" @submit.prevent="save(true)">
                <fieldset>
                    <legend>Provider</legend>
                    <div class="assistant-options three">
                        <label v-for="item in assistant.providers" :key="item.id" class="assistant-option" :class="{ chosen: form.provider === item.id }">
                            <input type="radio" name="assistant-provider" :value="item.id" :checked="form.provider === item.id" @change="choose(item)">
                            <strong>{{ item.name }}</strong>
                            <small>{{ item.key ? `Key ${item.key}` : 'No key yet' }}</small>
                        </label>
                    </div>
                </fieldset>

                <fieldset>
                    <legend>Model</legend>
                    <div class="assistant-options">
                        <label v-for="item in provider.models" :key="item.id" class="assistant-option" :class="{ chosen: form.model === item.id }">
                            <input v-model="form.model" type="radio" name="assistant-model" :value="item.id">
                            <strong>{{ item.name }}</strong>
                            <small>{{ item.note }}</small>
                        </label>
                    </div>
                </fieldset>

                <div class="field">
                    <label for="assistant-key">{{ provider.key ? `New ${provider.name} API key` : `${provider.name} API key` }}</label>
                    <Password
                        v-model="form.api_key"
                        input-id="assistant-key"
                        :input-props="{ autocomplete: 'new-password', spellcheck: 'false', 'aria-describedby': 'assistant-key-help' }"
                        :placeholder="provider.key ? `${provider.key} is saved. Leave empty to keep it` : ''"
                        toggle-mask
                        :feedback="false"
                        fluid
                    />
                    <small id="assistant-key-help" class="fine">
                        From your company's own account: <a :href="provider.key_url" target="_blank" rel="noopener noreferrer">get a key at {{ provider.company }}</a>, which bills you for use.
                        It is tried before it is saved, stored encrypted and never shown again.
                        <button v-if="provider.key" type="button" class="text-link" @click="removeKey(provider)">Remove the saved key</button>
                    </small>
                </div>

                <div class="field assistant-limit">
                    <label for="assistant-limit">Messages per person each day</label>
                    <InputNumber v-model="form.daily_messages" input-id="assistant-limit" :min="1" :max="1000" show-buttons :use-grouping="false" />
                </div>

                <p v-if="problem" class="storage-problem" role="alert">{{ problem }}</p>
                <div class="settings-actions">
                    <Button v-if="!assistant.enabled" type="submit" :label="`Turn on with ${model?.name || provider.name}`" icon="pi pi-check" size="small" :loading="busy === 'save'" :disabled="!ready" />
                    <Button v-else type="submit" label="Save changes" icon="pi pi-check" size="small" :loading="busy === 'save'" :disabled="!ready || !changed" />
                    <Button v-if="assistant.enabled" label="Turn off" severity="danger" text size="small" :loading="busy === 'off'" @click="save(false)" />
                </div>
            </form>
        </section>

        <section class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>What it can and cannot do</h2>
                    <p>These limits are fixed. No setting and no wording in a chat changes them.</p>
                </div>
            </header>
            <ul class="assistant-rules">
                <li><i class="pi pi-eye" aria-hidden="true" /><span><strong>It sees what the person asking may see.</strong> A member cannot get a coworker's attendance through it. Of pay, assets, supplies and HR letters it only ever reads the person's own, whoever asks.</span></li>
                <li><i class="pi pi-check-square" aria-hidden="true" /><span><strong>It changes nothing by itself.</strong> Clocking in, leave, messages, channels, a status, a request for a loan, supplies or a letter, and a problem with an item wait for the person's click.</span></li>
                <li><i class="pi pi-ban" aria-hidden="true" /><span><strong>It cannot delete, remove people, or touch access, billing, storage or keys.</strong> It decides on nothing but leave, and has no way into anyone else's pay, the database or the server.</span></li>
                <li><i class="pi pi-send" aria-hidden="true" /><span><strong>Questions and what is looked up for them go to {{ provider.company }}.</strong> That can include names, hours and leave, and a person's own payslip amounts, items, requests and unread notifications when they ask about them. Never chat messages, ID numbers, addresses, bank details or leave reasons, unless someone types them in.</span></li>
            </ul>
        </section>
    </template>
</template>
