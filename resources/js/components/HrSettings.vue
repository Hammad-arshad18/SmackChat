<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import LetterAi from '@/components/hr/LetterAi.vue';
import LetterEditor from '@/components/hr/LetterEditor.vue';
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
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            if (await send('template', () => api.delete(url(`templates/${form.id}`)), 'Template deleted.')) editing.value = false;
        },
    });
}
</script>

<template>
    <section v-if="failed" class="panel settings-card"><p>{{ failed }}</p></section>
    <Skeleton v-else-if="!data" height="12rem" border-radius="22px" />
    <section v-else-if="!data.enabled" class="panel settings-card">
        <header class="settings-card-head"><div><h2>HR management</h2><p>It is off. Turn it on under Features, and choose which parts you want.</p></div></header>
        <div class="settings-card-foot"><Button label="Open Features" size="small" @click="router.push({ hash: '#features' })" /></div>
    </section>
    <template v-else>
        <section v-if="on('reminders')" class="panel settings-card">
            <header class="settings-card-head"><div><h2>Expiry reminders</h2><p>For contracts, probations, IDs, passports, visas and documents with a date. They go to people who edit employee details or handle documents.</p></div></header>
            <form class="setting" @submit.prevent="save('days', { remind_days: wantedDays }, 'Reminder days saved.')">
                <div class="setting-copy"><label for="hr-days">Days before</label><small>{{ wantedDays ? 'And always on the day itself.' : 'Numbers from 1 to 365, with commas between them.' }}</small></div>
                <div class="setting-control"><InputText id="hr-days" v-model="days" maxlength="40" autocomplete="off" :invalid="!wantedDays" /><Button label="Save" type="submit" size="small" :loading="busy === 'days'" :disabled="!wantedDays || !daysChanged" /></div>
            </form>
            <div class="setting">
                <div class="setting-copy"><label for="hr-people">Tell people about their own papers</label><small>Their ID, passport and visa. Never about their contract or probation.</small></div>
                <div class="setting-control"><ToggleSwitch :model-value="data.remind_people" input-id="hr-people" :disabled="busy === 'people'" @update:model-value="(value) => save('people', { remind_people: value }, 'Saved.')" /></div>
            </div>
        </section>
        <section v-if="on('offboarding')" class="panel settings-card">
            <h2>Clearance checklist</h2>
            <form class="form-stack" @submit.prevent="save('checklist', { checklist }, 'The checklist is saved.')">
                <div class="field"><label for="hr-steps">One step on each line</label><Textarea id="hr-steps" v-model="steps" rows="8" auto-resize fluid /><p class="fine">Everyone who leaves starts with these. A list that was started stays as it is.</p></div>
                <div class="settings-card-foot"><Button label="Save" type="submit" size="small" :loading="busy === 'checklist'" :disabled="!stepsChanged" /></div>
            </form>
        </section>
        <template v-if="on('letters')">
            <section class="panel settings-card">
                <header class="settings-card-head"><div><h2>Letter templates</h2><p>Change them to say what your company says. They are filled in for each person, and checked by someone before they are issued.</p></div><Button label="New" icon="pi pi-plus" size="small" severity="secondary" outlined aria-label="New template" @click="edit()" /></header>
                <ul v-if="data.templates.length" class="asset-list">
                    <li v-for="row in data.templates" :key="row.id"><div class="setting-copy"><strong>{{ row.name }}</strong><small>{{ row.on_request ? 'People can ask for it' : 'Only HR uses it' }}</small></div><Button label="Edit" size="small" severity="secondary" outlined :aria-label="`Edit ${row.name}`" @click="edit(row)" /></li>
                </ul>
                <div v-else class="empty-mini"><i class="pi pi-file-edit" /><p>No templates. HR can still write letters from scratch, but nobody can ask for one.</p></div>
            </section>
            <section class="panel settings-card">
                <header class="settings-card-head"><div><h2>How letters look</h2><p>In the colour of your payslip letterhead, or else of your logo. With a letterhead for payslips, letters are printed on it too.</p></div></header>
                <div class="letter-looks" role="radiogroup" aria-label="How letters look">
                    <div v-for="look in LOOKS" :key="look.value" class="letter-look" :class="{ chosen: data.letter_look === look.value }">
                        <button type="button" role="radio" :aria-checked="data.letter_look === look.value" :disabled="busy === 'look'" @click="data.letter_look !== look.value && save('look', { letter_look: look.value }, 'The look is saved. Letters open in it from now on.')">
                            <span class="letter-thumb" :class="look.value" aria-hidden="true"><i /><b /><u /><u /><u /><s /></span>
                            <strong>{{ look.label }}</strong>
                            <small>{{ look.help }}</small>
                        </button>
                        <Button label="Preview" size="small" severity="secondary" text :aria-label="`Preview ${look.label}`" @click="preview(look)" />
                    </div>
                </div>
            </section>
            <section class="panel settings-card">
                <h2>Letter number</h2>
                <form class="form-stack" @submit.prevent="save('numbering', { letter_prefix: prefix.trim(), next_letter: number }, 'Numbering saved.')">
                    <div class="form-grid two">
                        <div class="field"><label for="hr-prefix">Starts with</label><InputText id="hr-prefix" v-model="prefix" maxlength="30" placeholder="ABC/HR/" autocomplete="off" fluid /></div>
                        <div class="field"><label for="hr-number">Next number</label><InputNumber v-model="number" input-id="hr-number" :min="1" :max="9999999" :use-grouping="false" fluid @input="({ value }) => { number = value; }" /></div>
                    </div>
                    <p class="fine">The next letter is <strong>{{ prefix.trim() }}{{ number }}</strong>.</p>
                    <div class="settings-card-foot"><Button label="Save" type="submit" size="small" :loading="busy === 'numbering'" :disabled="!numbering || !number" /></div>
                </form>
            </section>
        </template>
        <section class="panel settings-card">
            <h2>Who may do what</h2>
            <p class="asset-who">Admins may see the dashboard, write letters and manage people who leave. Figures about pay are only for people who see payroll. The owner gives these to others under Access, for example with the HR set.</p>
            <div class="settings-card-foot"><Button label="Turn parts on or off" size="small" severity="secondary" text @click="router.push({ hash: '#features' })" /><Button v-if="office.isOwner" label="Open Access" icon="pi pi-key" size="small" severity="secondary" outlined @click="router.push(`/w/${office.slug}/members/access`)" /></div>
        </section>
        <Dialog v-model:visible="editing" modal :style="{ width: '42rem' }" class="smack-dialog">
            <template #header><div class="dialog-title"><div><strong>{{ form.id ? 'Edit template' : 'New template' }}</strong><small>Highlighted words are filled in for each person, or asked for when the letter is written.</small></div></div></template>
            <form class="form-stack" @submit.prevent="saveTemplate">
                <div class="field"><label for="template-name">Title</label><InputText id="template-name" v-model="form.name" maxlength="80" autocomplete="off" fluid /></div>
                <div class="field"><span class="letter-label">Text</span><LetterEditor ref="text" v-model="form.body" template /></div>
                <div class="field"><span class="letter-label">Add a detail of the person</span><div class="hr-places" role="group" aria-label="Add a detail of the person"><button v-for="item in PLACES" :key="item.value" type="button" @click="place(item.value)">{{ item.label }}</button></div></div>
                <div class="field"><label for="template-question">Ask for something when the letter is written</label><div class="hr-add"><InputText id="template-question" v-model="question" maxlength="80" placeholder="Such as: What happened" autocomplete="off" fluid @keydown.enter.prevent="ask" /><Button label="Add to text" type="button" size="small" severity="secondary" outlined :disabled="question.trim().length < 3" @click="ask" /></div></div>
                <div class="field"><label for="template-prompt">What the AI is asked</label><Textarea id="template-prompt" :model-value="promptWords(form.prompt)" rows="2" maxlength="1000" auto-resize fluid @update:model-value="(value) => { form.prompt = promptKeys(value); }" /><p class="fine">Fills in by itself when someone chooses this letter. “The employee” becomes their name.</p></div>
                <div class="field"><span class="letter-label">Details in a table on the page</span><div class="hr-places" role="group" aria-label="Details in a table"><button v-for="row in FACTS" :key="row.value" type="button" :aria-pressed="form.facts.includes(row.value)" @click="toggleFact(row.value)">{{ row.label }}</button></div></div>
                <LetterAi v-model="form.body" :name="form.name" template />
                <div class="setting">
                    <div class="setting-copy"><label for="template-countersign">The employee signs too</label><small>For a letter they have to confirm or agree to.</small></div>
                    <div class="setting-control"><ToggleSwitch v-model="form.countersign" input-id="template-countersign" /></div>
                </div>
                <div class="setting">
                    <div class="setting-copy"><label for="template-request">People can ask for it</label><small>It is listed under HR, Letters. Someone still checks and issues each one.</small></div>
                    <div class="setting-control"><ToggleSwitch v-model="form.on_request" input-id="template-request" /></div>
                </div>
                <div class="dialog-actions">
                    <Button v-if="form.id" label="Delete" type="button" severity="danger" text @click="remove" />
                    <Button label="Save" type="submit" :loading="busy === 'template'" :disabled="!form.name.trim() || !form.body.trim()" />
                </div>
            </form>
        </Dialog>
    </template>
</template>
