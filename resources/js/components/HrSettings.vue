<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import LetterAi from '@/components/hr/LetterAi.vue';
import LetterEditor from '@/components/hr/LetterEditor.vue';
import AccessNote from '@/components/settings/AccessNote.vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSave from '@/components/settings/SettingsSave.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiState from '@/components/ui/UiState.vue';
import { daysFrom, LOOKS, PLACES, promptKeys, promptWords } from '@/lib/hr';
import { linesOf } from '@/lib/supplies';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

/** How the parts of HR management that are on work: reminder days, the clearance checklist, and letters. */
const office = useOfficeStore();
const router = useRouter();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const data = ref(null);
const failed = ref('');
const busy = ref('');
const days = ref('');
const steps = ref('');
const prefix = ref('');
const number = ref(1);
const url = (path) => `/workspaces/${office.slug}/hr/${path}`;
const on = (feature) => data.value.enabled && data.value.features.includes(feature);
const wantedDays = computed(() => daysFrom(days.value));
const daysChanged = computed(() => JSON.stringify(wantedDays.value) !== JSON.stringify(data.value.remind_days));
const checklist = computed(() => linesOf(steps.value));
const stepsChanged = computed(() => JSON.stringify(checklist.value) !== JSON.stringify(data.value.checklist));
const numbering = computed(() => prefix.value.trim() !== data.value.letter_prefix || number.value !== data.value.next_letter);

function take(answer, only = null) {
    data.value = answer;
    // Saving one part leaves what is half typed in another.
    if (!only || only === 'days') days.value = answer.remind_days.join(', ');
    if (!only || only === 'checklist') steps.value = answer.checklist.join('\n');
    if (!only || only === 'numbering') [prefix.value, number.value] = [answer.letter_prefix, answer.next_letter];
}
async function load() {
    try {
        take((await api.get(url('settings'))).data);
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}
const quiet = () => { if (!busy.value && data.value && !daysChanged.value && !stepsChanged.value && !numbering.value) load(); };
onMounted(() => {
    window.addEventListener('smack-hr', quiet);
    load();
});
onBeforeUnmount(() => window.removeEventListener('smack-hr', quiet));

async function send(key, request, done) {
    busy.value = key;
    try {
        take((await request()).data, key);
        toast.add({ severity: 'success', summary: 'HR management', detail: done, life: 2600 });

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'HR management', detail: errorText(error), life: 5000 });
        data.value = { ...data.value };

        return false;
    } finally {
        busy.value = '';
    }
}
const save = (key, body, done) => send(key, () => api.put(url('settings'), body), done);

const preview = (look) => ui.openMediaPreview({ items: [{ private: true, path: url(`letters/sample?look=${look.value}`), name: `${look.label}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });

/* ---- letter templates ---- */
const editing = ref(false);
const EMPTY = { id: null, name: '', body: '', prompt: '', facts: [], countersign: false, on_request: false };
const form = reactive({ ...EMPTY });
const question = ref('');
const FACTS = PLACES.filter((place) => !['company', 'today', 'addressed_to'].includes(place.value));
const text = ref(null);
function edit(row = null) {
    Object.assign(form, { ...EMPTY, ...row, facts: [...(row?.facts || [])] });
    question.value = '';
    editing.value = true;
}
const place = (key) => text.value?.add(`{${key}}`);
/** Something that is different each time, such as what happened. Whoever writes the letter gets a field for it. */
function ask() {
    const label = question.value.replace(/[[\]{}]/g, '').trim();
    if (label.length < 3) return;
    text.value?.add(`[${label}]`);
    question.value = '';
}
const toggleFact = (key) => { form.facts = FACTS.map((row) => row.value).filter((value) => (value === key ? !form.facts.includes(key) : form.facts.includes(value))); };
async function saveTemplate() {
    const body = { name: form.name.trim(), body: form.body, prompt: form.prompt.trim() || null, facts: form.facts, countersign: form.countersign, on_request: form.on_request };
    if (await send('template', () => (form.id ? api.put(url(`templates/${form.id}`), body) : api.post(url('templates'), body)), 'Template saved.')) editing.value = false;
}
function remove() {
    confirm.require({
        header: `Delete ${form.name}?`,
        message: 'Letters that were made from it stay as they are.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            if (await send('template', () => api.delete(url(`templates/${form.id}`)), 'Template deleted.')) editing.value = false;
        },
    });
}
</script>

<template>
    <SettingsWait v-if="!data" :failed="failed" @retry="load" />
    <SettingsSection v-else-if="!data.enabled" title="HR management" about="It is off. Turn it on under Features, and choose which parts you want.">
        <template #end><UiState>Off</UiState><Button label="Open Features" size="small" severity="secondary" @click="router.push({ hash: '#features' })" /></template>
    </SettingsSection>
    <div v-else class="parts">
        <SettingsSection v-if="on('reminders')" title="Expiry reminders" about="For contracts, probations, IDs, passports, visas and documents with a date. They go to people who edit employee details or handle documents.">
            <form @submit.prevent="save('days', { remind_days: wantedDays }, 'Reminder days saved.')">
                <SettingRow label="Days before" :help="wantedDays ? 'And always on the day itself.' : 'Numbers from 1 to 365, with commas between them.'" for="hr-days" wide>
                    <InputText id="hr-days" v-model="days" maxlength="40" autocomplete="off" :invalid="!wantedDays" />
                    <Button label="Save" type="submit" :severity="wantedDays && daysChanged ? undefined : 'secondary'" :loading="busy === 'days'" :disabled="!wantedDays || !daysChanged" />
                </SettingRow>
            </form>
            <SettingRow label="Tell people about their own papers" help="Their ID, passport and visa. Never about their contract or probation." for="hr-people">
                <ToggleSwitch :model-value="data.remind_people" input-id="hr-people" :disabled="busy === 'people'" @update:model-value="(value) => save('people', { remind_people: value }, 'Saved.')" />
            </SettingRow>
        </SettingsSection>

        <SettingsSection v-if="on('offboarding')" title="Clearance checklist" about="Everyone who leaves starts with these steps. A list that was started stays as it is.">
            <form class="form-stack" @submit.prevent="save('checklist', { checklist }, 'The checklist is saved.')">
                <div class="field"><label for="hr-steps">One step on each line</label><Textarea id="hr-steps" v-model="steps" rows="8" auto-resize fluid /></div>
                <SettingsSave :changed="stepsChanged" :busy="busy === 'checklist'" />
            </form>
        </SettingsSection>

        <template v-if="on('letters')">
            <SettingsSection title="Letter templates" about="Change them to say what your company says. They are filled in for each person, and checked by someone before they are issued.">
                <template #end><Button label="New template" icon="pi pi-plus" size="small" severity="secondary" @click="edit()" /></template>
                <div v-if="data.templates.length" class="table-wrap">
                    <table class="plain-table">
                        <thead><tr><th scope="col">Letter</th><th scope="col">Who uses it</th><th scope="col"><span class="sr-only">Edit</span></th></tr></thead>
                        <tbody>
                            <tr v-for="row in data.templates" :key="row.id" class="opens" @click="edit(row)">
                                <th scope="row">{{ row.name }}</th>
                                <td class="muted">{{ row.on_request ? 'People can ask for it' : 'Only HR' }}</td>
                                <td class="does"><Button icon="pi pi-pencil" size="small" severity="secondary" text :aria-label="`Edit ${row.name}`" @click.stop="edit(row)" /></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <UiEmpty v-else icon="pi pi-file-edit">No templates. HR can still write letters from scratch, but nobody can ask for one.</UiEmpty>
            </SettingsSection>

            <SettingsSection title="How letters look" about="In the colour of your payslip letterhead, or else of your logo. With a letterhead for payslips, letters are printed on it too.">
                <div class="looks" role="radiogroup" aria-label="How letters look">
                    <div v-for="look in LOOKS" :key="look.value" class="look">
                        <button type="button" role="radio" :aria-checked="data.letter_look === look.value" :disabled="busy === 'look'" @click="data.letter_look !== look.value && save('look', { letter_look: look.value }, 'The look is saved. Letters open in it from now on.')">
                            <!-- Paper is white in the dark as well. -->
                            <span class="sheet app-light" :class="look.value" aria-hidden="true"><i /><b /><u /><u /><u /><s /></span>
                            <span><strong>{{ look.label }}</strong><small>{{ look.help }}</small></span>
                        </button>
                        <Button label="Preview" size="small" severity="secondary" :aria-label="`Preview ${look.label}`" @click="preview(look)" />
                    </div>
                </div>
            </SettingsSection>

            <SettingsSection title="Letter number">
                <template #about>The next letter is {{ prefix.trim() }}{{ number }}.</template>
                <form class="form-stack" @submit.prevent="save('numbering', { letter_prefix: prefix.trim(), next_letter: number }, 'Numbering saved.')">
                    <div class="form-grid two">
                        <div class="field"><label for="hr-prefix">Starts with</label><InputText id="hr-prefix" v-model="prefix" maxlength="30" placeholder="ABC/HR/" autocomplete="off" fluid /></div>
                        <div class="field"><label for="hr-number">Next number</label><InputNumber v-model="number" input-id="hr-number" :min="1" :max="9999999" :use-grouping="false" fluid @input="({ value }) => { number = value; }" /></div>
                    </div>
                    <SettingsSave :changed="numbering" :ready="Boolean(number)" :busy="busy === 'numbering'" />
                </form>
            </SettingsSection>
        </template>

        <SettingsSection title="Parts of HR" about="The dashboard, reminders, letters, offboarding and the gratuity estimate each have a switch under Features.">
            <template #end><Button label="Open Features" size="small" severity="secondary" @click="router.push({ hash: '#features' })" /></template>
        </SettingsSection>
        <AccessNote>
            <p>Admins may see the dashboard, write letters and manage people who leave. Figures about pay are only for people who see payroll. The owner gives these to others under Access, for example with the HR set.</p>
        </AccessNote>

        <Dialog v-model:visible="editing" modal :style="{ width: '42rem' }" class="smack-dialog">
            <template #header><div class="dialog-title"><div><strong>{{ form.id ? 'Edit template' : 'New template' }}</strong><small>Highlighted words are filled in for each person, or asked for when the letter is written.</small></div></div></template>
            <form class="form-stack" @submit.prevent="saveTemplate">
                <div class="field"><label for="template-name">Title</label><InputText id="template-name" v-model="form.name" maxlength="80" autocomplete="off" fluid /></div>
                <div class="field"><span class="form-label">Text</span><LetterEditor ref="text" v-model="form.body" template /></div>
                <div class="field">
                    <span class="form-label">Add a detail of the person</span>
                    <div class="picks" role="group" aria-label="Add a detail of the person"><Button v-for="item in PLACES" :key="item.value" :label="item.label" icon="pi pi-plus" type="button" size="small" severity="secondary" @click="place(item.value)" /></div>
                </div>
                <div class="field">
                    <label for="template-question">Ask for something when the letter is written</label>
                    <div class="ask"><InputText id="template-question" v-model="question" maxlength="80" placeholder="Such as: What happened" autocomplete="off" fluid @keydown.enter.prevent="ask" /><Button label="Add to text" type="button" severity="secondary" :disabled="question.trim().length < 3" @click="ask" /></div>
                </div>
                <div class="field">
                    <label for="template-prompt">What the AI is asked</label>
                    <Textarea id="template-prompt" :model-value="promptWords(form.prompt)" rows="2" maxlength="1000" auto-resize fluid @update:model-value="(value) => { form.prompt = promptKeys(value); }" />
                    <p class="fine">Fills in by itself when someone chooses this letter. “The employee” becomes their name.</p>
                </div>
                <div class="field">
                    <span class="form-label">Details in a table on the page</span>
                    <div class="picks" role="group" aria-label="Details in a table"><Button v-for="row in FACTS" :key="row.value" :label="row.label" :icon="form.facts.includes(row.value) ? 'pi pi-check' : undefined" type="button" size="small" severity="secondary" :class="{ chosen: form.facts.includes(row.value) }" :aria-pressed="form.facts.includes(row.value)" @click="toggleFact(row.value)" /></div>
                </div>
                <LetterAi v-model="form.body" :name="form.name" template />
                <div>
                    <div class="switch-row">
                        <div><strong id="template-countersign">The employee signs too</strong><small>For a letter they have to confirm or agree to.</small></div>
                        <ToggleSwitch v-model="form.countersign" aria-labelledby="template-countersign" />
                    </div>
                    <div class="switch-row">
                        <div><strong id="template-request">People can ask for it</strong><small>It is listed under HR, Letters. Someone still checks and issues each one.</small></div>
                        <ToggleSwitch v-model="form.on_request" aria-labelledby="template-request" />
                    </div>
                </div>
                <div class="dialog-actions">
                    <Button v-if="form.id" label="Delete" type="button" severity="danger" text class="first" @click="remove" />
                    <Button label="Cancel" type="button" severity="secondary" @click="editing = false" />
                    <Button label="Save" type="submit" :loading="busy === 'template'" :disabled="!form.name.trim() || !form.body.trim()" />
                </div>
            </form>
        </Dialog>
    </div>
</template>

<style scoped>
.looks {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 16px;
    padding-top: 16px;
}

.look {
    display: grid;
    align-content: start;
    justify-items: start;
    gap: 10px;
}

.look > button:first-child {
    display: grid;
    gap: 10px;
    width: 100%;
    padding: 0;
    border: 0;
    background: none;
    color: var(--text);
    font: inherit;
    text-align: left;
    cursor: pointer;
}

.look strong,
.look small { display: block; }
.look strong { font-weight: 500; }
.look small { color: var(--muted); }

/* A page in small, on a grey ground. */
.sheet {
    display: grid;
    align-content: start;
    gap: 6px;
    height: 132px;
    padding: 14px 16px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-md);
    background: var(--canvas);
}

.look > button:hover .sheet { border-color: var(--faint); }

.look > button[aria-checked="true"] .sheet {
    border-color: var(--primary);
    box-shadow: 0 0 0 1px var(--primary);
}

.sheet > * {
    display: block;
    height: 4px;
    border-radius: 1px;
    background: var(--line-strong);
}

.sheet i { width: 34px; height: 7px; margin-bottom: 12px; background: var(--muted); }
.sheet b { width: 52px; height: 6px; margin-bottom: 3px; background: var(--primary); }
.sheet s { width: 40px; height: 1px; margin-top: 16px; background: var(--ink); }
.sheet.modern { border-left: 5px solid var(--primary); }
.sheet.classic { justify-items: center; }
.sheet.classic u { width: 100%; }
.sheet.classic s { justify-self: start; }
.sheet:is(.classic, .plain) b { background: var(--ink); }
.sheet.plain i { visibility: hidden; }

.picks {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.picks .chosen.p-button.p-component {
    border-color: var(--primary);
    background: var(--selected);
}

.ask {
    display: flex;
    gap: 8px;
}

.first { margin-right: auto; }
</style>
