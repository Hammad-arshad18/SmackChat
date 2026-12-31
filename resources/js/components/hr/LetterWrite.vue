<script setup>
import { computed, nextTick, reactive, ref, useTemplateRef, watch } from 'vue';
import api, { errorText } from '@/api';
import LetterAi from '@/components/hr/LetterAi.vue';
import LetterEditor from '@/components/hr/LetterEditor.vue';
import { PLACES } from '@/lib/hr';
import { gapsIn, kindOf, letterDay, withAnswers } from '@/lib/letters';
import { firstPage } from '@/lib/pdf';
import { useOfficeStore } from '@/stores/office';
import { useAuthStore } from '@/stores/auth';
import { useToast } from '@/toast';

/**
 * Writing a letter: a new one, or `request`, which someone asked for. The template brings the text, the table of
 * details and what the AI is asked. What is not known is asked for in fields. Beside it is the page as it prints.
 */
const visible = defineModel('visible', { type: Boolean, default: false });
const request = defineModel('request', { type: Object, default: null });
const props = defineProps({ templates: { type: Array, default: () => [] }, person: { type: Object, default: null } });
const emit = defineEmits(['done']);
const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const base = computed(() => `/workspaces/${office.slug}/hr/letters`);
const shown = computed(() => visible.value || !!request.value);
const user = ref(null);
const template = ref(null);
const name = ref('');
const addressed = ref('');
const body = ref('');
const shared = ref(true);
const countersign = ref(false);
/** What the server knows of the person, by place. */
const known = ref({});
const facts = ref([]);
/** What was typed into the fields, by gap. Days are kept as days and written out in the letter. */
const typed = reactive({});
const prompt = ref('');
const legal = ref('');
let drafted = '';
const former = ref([]);
const list = ref([]);
const busy = ref('');
const drafting = ref(false);
const helping = ref(false);
const declining = ref(false);
const note = ref('');

/** Someone without access to payroll cannot start from one that says what a person earns. */
const usable = computed(() => (props.templates.length ? props.templates : list.value).filter((row) => !row.tells_pay || office.can('payroll.view')));
const people = computed(() => [
    ...office.members.filter((member) => office.isOwner || member.id !== auth.user?.id).map((member) => ({ value: member.id, label: member.name })),
    ...former.value.map((row) => ({ value: row.user.id, label: `${row.user.name} (left)` })),
]);
const about = computed(() => request.value?.user || props.person || office.members.find((member) => member.id === user.value) || former.value.find((row) => row.user.id === user.value)?.user);
const started = computed(() => Boolean(request.value || user.value));

/* ---- what still has to be said ---- */
const labelOf = (place) => PLACES.find((row) => row.value === place)?.label || place;
const gaps = computed(() => {
    const inText = gapsIn(body.value, PLACES);
    const inTable = facts.value.filter((place) => !known.value[place]).map((place) => ({ key: `{${place}}`, label: labelOf(place), optional: true })).filter((gap) => !inText.some((other) => other.key === gap.key));

    return [...inText, ...inTable].map((gap) => ({ ...gap, kind: kindOf(gap), id: `gap-${gap.key.replace(/[^a-z]+/gi, '-')}` }));
});
const answers = computed(() => Object.fromEntries(gaps.value.map((gap) => [gap.key, gap.kind === 'date' ? letterDay(typed[gap.key]) : (typed[gap.key] || '').trim()])));
/** A sentence cannot do without its detail. A row of the table can: it is not printed then. */
const open = computed(() => gaps.value.filter((gap) => !gap.optional && !answers.value[gap.key]));
const text = computed(() => withAnswers(body.value, answers.value));
const table = computed(() => facts.value.map((place) => ({ place, value: known.value[place] || answers.value[`{${place}}`] || '' })).filter((row) => row.value));
const offered = computed(() => PLACES.filter((row) => ['name', 'job_title', 'department', 'employee_number', 'nationality', 'passport_number', 'national_id', 'start_date', 'probation_end', 'contract_end', 'last_day', 'basic_pay', 'total_pay'].includes(row.value)
    && (office.can('payroll.view') || !['basic_pay', 'total_pay'].includes(row.value))));
function toggle(place) {
    // In the order they are offered, so the table reads the same on every letter.
    facts.value = offered.value.map((row) => row.value).filter((value) => (value === place ? !facts.value.includes(place) : facts.value.includes(value)));
}
const toField = (key) => document.getElementById(gaps.value.find((gap) => gap.key === key)?.id)?.focus();

watch(shown, (on) => {
    if (!on) return;
    [user.value, template.value, name.value, addressed.value, body.value] = [props.person?.id ?? null, null, '', '', ''];
    [shared.value, countersign.value, known.value, facts.value, prompt.value, legal.value] = [true, false, {}, [], '', ''];
    [declining.value, note.value, drafted, problem.value] = [false, '', '', ''];
    Object.keys(typed).forEach((key) => delete typed[key]);
    if (request.value) draft({ letter: request.value.ref });
    else choices();
}, { immediate: true, flush: 'post' });
async function choices() {
    if (office.hr('offboarding') && !props.person) former.value = (await api.get(`/workspaces/${office.slug}/hr/departures`).catch(() => null))?.data.former || [];
    if (!props.templates.length) list.value = (await api.get(base.value, { params: { of: 'all' } }).catch(() => null))?.data.templates || [];
}

let asked = 0;
async function draft(from) {
    const mine = ++asked;
    drafting.value = true;
    try {
        const { data } = await api.post(`${base.value}/draft`, from);
        if (mine !== asked) return;
        body.value = drafted = data.body;
        [known.value, facts.value, countersign.value, prompt.value, legal.value] = [data.known, data.facts, data.countersign, data.prompt, data.name];
    } catch (error) {
        if (mine !== asked) return;
        toast.add({ severity: 'error', summary: 'Letter', detail: errorText(error), life: 5000 });
        // Nothing to write on yet: choosing the letter again asks for it again.
        if (!request.value && !body.value) template.value = null;
    } finally {
        if (mine === asked) drafting.value = false;
    }
}
/**
 * Another person or letter. Nothing of the one before may stay, also when the next one does not load: the text says
 * what the company knows about someone, and would be issued to, or sent to the AI for, the wrong person.
 */
function startOver() {
    // An answer that is still on its way is about the one before, too. So is what the AI is writing: LetterAi goes with its key.
    asked++;
    [drafting.value, helping.value] = [false, false];
    [body.value, known.value, facts.value, countersign.value, prompt.value, legal.value] = ['', {}, [], false, '', ''];
    drafted = '';
    Object.keys(typed).forEach((key) => delete typed[key]);
    wipePage();
    again();
}
/** Asks for the text of what is chosen. */
function again() {
    const chosen = usable.value.find((row) => row.id === template.value);
    if (chosen) name.value = chosen.name;
    if (chosen && user.value) draft({ user_id: user.value, template_id: chosen.id, addressed_to: addressed.value.trim() || null });
}
/** An address alone does not cost anyone what they wrote. */
const address = () => { if (body.value === drafted) again(); };

/* ---- the page as it prints ---- */
const page = useTemplateRef('page');
const drawing = ref(false);
const problem = ref('');
let round = 0;
let timer = null;
const content = computed(() => ({
    ...(request.value ? { letter: request.value.ref } : { user_id: user.value, name: name.value.trim() || null }),
    body: text.value, facts: table.value, countersign: countersign.value,
}));
watch([content, shown, declining], () => {
    clearTimeout(timer);
    if (shown.value && started.value && !declining.value && body.value) timer = setTimeout(draw, 450);
}, { deep: true });
async function draw() {
    const mine = ++round;
    drawing.value = true;
    try {
        const { data: bytes } = await api.post(`${base.value}/preview`, content.value, { responseType: 'blob' });
        const canvas = await firstPage(bytes, 1500);
        await nextTick();
        if (mine !== round || !page.value) return;
        page.value.width = canvas.width;
        page.value.height = canvas.height;
        page.value.getContext('2d').drawImage(canvas, 0, 0);
        problem.value = '';
    } catch {
        if (mine === round) problem.value = 'The preview could not be made. Change something to try again.';
    } finally {
        if (mine === round) drawing.value = false;
    }
}
/** Nor does the page on the screen stay, or one that is being drawn. */
function wipePage() {
    clearTimeout(timer);
    round++;
    drawing.value = false;
    page.value?.getContext('2d').clearRect(0, 0, page.value.width, page.value.height);
}
/** The head of the paper is bare until someone enters where the company is. */
const bareHead = computed(() => office.can('workspace.manage') && !Object.values(office.workspace.paper || {}).some(Boolean));

/* ---- issuing ---- */
function close() {
    clearTimeout(timer);
    round++;
    visible.value = false;
    request.value = null;
}
async function send(key, path, data, done) {
    busy.value = key;
    try {
        await api.post(path, data);
        toast.add({ severity: 'success', summary: request.value?.name || name.value, detail: done, life: 2800 });
        close();
        emit('done');
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Letter', detail: errorText(error), life: 6000 });
        // Settled by someone else meanwhile.
        if (request.value && error.response?.status === 409) {
            close();
            emit('done');
        }
    } finally {
        busy.value = '';
    }
}
function issue() {
    if (open.value.length) return toField(open.value[0].key);
    const written = { body: text.value, facts: table.value, countersign: countersign.value };

    return request.value
        ? send('issue', `${base.value}/${request.value.ref}/decide`, { issue: true, ...written }, 'Issued. They can open it now.')
        : send('issue', base.value, { user_id: user.value, template_id: template.value, name: name.value.trim(), addressed_to: addressed.value.trim() || null, shared: shared.value, ...written }, shared.value ? 'Issued. They can open it now.' : 'Issued. It is not shared with them.');
}
const decline = () => send('decline', `${base.value}/${request.value.ref}/decide`, { issue: false, note: note.value.trim() || null }, 'Declined.');
</script>

<template>
    <Dialog :visible="shown" modal :style="{ width: declining ? '34rem' : '76rem' }" class="smack-dialog" @update:visible="close">
        <template #header>
            <div class="dialog-title"><div>
                <strong>{{ request ? `${request.name} for ${request.user.name}` : person ? `Letter to ${person.name}` : 'Write a letter' }}</strong>
                <small v-if="request && (request.addressed_to || request.purpose)">{{ [request.addressed_to ? `For ${request.addressed_to}` : '', request.purpose].filter(Boolean).join('. ') }}</small>
            </div></div>
        </template>
        <form v-if="declining" id="letter-decline" class="form-stack" @submit.prevent="decline">
            <div class="field"><label for="letter-note">Why (optional)</label><Textarea id="letter-note" v-model="note" rows="3" maxlength="500" auto-resize fluid /><small>{{ request?.user.name }} sees this.</small></div>
        </form>
        <form v-else id="letter-write" class="desk" @submit.prevent="issue">
            <div class="form-stack">
                <div v-if="!request" class="form-grid two">
                    <div v-if="!person" class="field"><label id="letter-person">Person</label><Select v-model="user" :options="people" option-label="label" option-value="value" filter aria-labelledby="letter-person" placeholder="Choose a person" fluid @change="startOver" /></div>
                    <div class="field"><label id="letter-template">Letter</label><Select v-model="template" :options="usable" option-label="name" option-value="id" aria-labelledby="letter-template" placeholder="Choose a letter" fluid @change="startOver" /></div>
                    <div class="field"><label for="letter-name">Title</label><InputText id="letter-name" v-model="name" maxlength="80" autocomplete="off" fluid /></div>
                    <div class="field"><label for="letter-addressed">Addressed to (optional)</label><InputText id="letter-addressed" v-model="addressed" maxlength="160" placeholder="Such as a bank or an embassy" autocomplete="off" fluid @change="address" /></div>
                </div>

                <fieldset v-if="gaps.length" class="gaps" :class="{ waits: open.length }">
                    <legend>{{ open.length || gaps.every((gap) => gap.optional) ? 'Fill in for this letter' : 'Filled in for this letter' }}</legend>
                    <div class="form-grid two">
                        <div v-for="gap in gaps" :key="gap.key" class="field" :class="{ wide: gap.kind === 'long' }">
                            <label :for="gap.id">{{ gap.label }}{{ gap.optional ? ' (optional)' : '' }}</label>
                            <DateField v-if="gap.kind === 'date'" v-model="typed[gap.key]" :input-id="gap.id" />
                            <Textarea v-else-if="gap.kind === 'long'" :id="gap.id" v-model="typed[gap.key]" rows="2" maxlength="1500" auto-resize fluid />
                            <InputText v-else :id="gap.id" v-model="typed[gap.key]" maxlength="200" autocomplete="off" fluid />
                        </div>
                    </div>
                </fieldset>

                <LetterAi v-if="started" :key="`${user}-${template}`" v-model="body" :prompt="prompt" :text="text" :name="request?.name || name" :user-id="user" :letter="request?.ref" :addressed="addressed" :keep="[legal, about?.name, request?.addressed_to || addressed, office.workspace.name]" @busy="(on) => { helping = on; }" />

                <div class="field">
                    <span class="form-label">Text</span>
                    <LetterEditor v-model="body" :answers="answers" :disabled="drafting || helping || !started" @gap="toField" />
                </div>

                <details v-if="started" class="more">
                    <summary><i class="pi pi-chevron-right" aria-hidden="true" />Details on the page<span>{{ facts.length ? facts.map(labelOf).join(', ') : 'none' }}</span></summary>
                    <div class="places" role="group" aria-label="Details on the page"><button v-for="row in offered" :key="row.value" type="button" :aria-pressed="facts.includes(row.value)" @click="toggle(row.value)">{{ row.label }}</button></div>
                    <div class="setting">
                        <div class="setting-copy"><label for="letter-countersign">The employee signs too</label><small>Adds a second line for their signature and the date.</small></div>
                        <div class="setting-control"><ToggleSwitch v-model="countersign" input-id="letter-countersign" /></div>
                    </div>
                    <div v-if="!request" class="setting">
                        <div class="setting-copy"><label for="letter-shared">Share it with them</label><small>They are told, and open it under HR, Letters.</small></div>
                        <div class="setting-control"><ToggleSwitch v-model="shared" input-id="letter-shared" /></div>
                    </div>
                </details>
            </div>

            <figure class="paper" :aria-busy="drawing">
                <canvas ref="page" role="img" :aria-label="`${request?.name || name || 'The letter'} as it prints`" />
                <i v-if="drawing || drafting || helping" class="pi pi-spinner pi-spin" aria-hidden="true" />
                <figcaption v-if="problem" class="danger-text">{{ problem }}</figcaption>
                <figcaption v-else-if="!body">Choose a person and a letter to see the page.</figcaption>
                <figcaption v-else-if="bareHead"><RouterLink :to="`/w/${office.slug}/settings#workspace`" @click="close">Add your address and phone</RouterLink> for the head of the page.</figcaption>
                <figcaption v-else>This is what will be printed.</figcaption>
            </figure>
        </form>
        <template #footer>
            <template v-if="declining">
                <Button label="Back" severity="secondary" @click="declining = false" />
                <Button label="Decline" type="submit" form="letter-decline" severity="danger" :loading="busy === 'decline'" />
            </template>
            <template v-else>
                <span class="fine tell">{{ open.length ? `Still to fill in: ${open.map((gap) => gap.label).join(', ')}` : 'An issued letter cannot be changed, only withdrawn.' }}</span>
                <Button v-if="request" label="Decline" severity="secondary" :disabled="!!busy" @click="declining = true" />
                <Button v-else label="Cancel" severity="secondary" @click="close" />
                <Button label="Issue letter" type="submit" form="letter-write" :loading="busy === 'issue'" :disabled="drafting || helping || !text.trim() || (!request && (!user || !name.trim()))" />
            </template>
        </template>
    </Dialog>
</template>

<style scoped>
/* The form, and the page beside it. */
.desk {
    display: grid;
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
    align-items: start;
    gap: 24px;
}

.gaps {
    min-width: 0;
    margin: 0;
    padding: 12px 14px 14px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

.gaps.waits { border-color: var(--warn-line); background: var(--warn-soft); }

.gaps legend {
    float: left;
    width: 100%;
    margin-bottom: 10px;
    padding: 0;
    color: var(--ink);
    font-weight: 600;
}

.gaps .form-grid { clear: both; }
.gaps .wide { grid-column: 1 / -1; }

.more { border-block: 1px solid var(--line); }

.more summary {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 11px 0;
    color: var(--ink);
    font-weight: 500;
    list-style: none;
    cursor: pointer;
}

.more summary::-webkit-details-marker { display: none; }
.more summary .pi { color: var(--muted); font-size: 14px; transition: transform var(--motion-fast) ease; }
.more[open] summary .pi { transform: rotate(90deg); }

.more summary span {
    flex: 1;
    min-width: 0;
    margin-left: 8px;
    overflow: hidden;
    color: var(--muted);
    font-weight: 400;
    text-align: right;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* Small words to press: a detail of the person that is on the page, or not. */
.places {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    padding-bottom: 14px;
}

.places button {
    height: var(--control-sm);
    padding: 0 10px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    cursor: pointer;
    transition: background var(--motion-fast) ease;
}

.places button:hover { background: var(--hover); }

.places button[aria-pressed="true"] {
    border-color: var(--primary);
    background: var(--primary-soft);
    color: var(--primary);
}

.paper {
    position: sticky;
    top: 0;
    display: grid;
    justify-items: center;
    gap: 8px;
    min-width: 0;
    margin: 0;
}

/* A page before it is drawn has the shape of one. */
.paper canvas {
    height: min(64dvh, 760px);
    max-width: 100%;
    aspect-ratio: 210 / 297;
    border: 1px solid var(--line);
    border-radius: 3px;
    background: var(--surface-2);
}

.paper > .pi {
    position: absolute;
    top: 12px;
    right: 12px;
    color: var(--primary);
}

.paper figcaption { color: var(--muted); font-size: var(--type-sm); text-align: center; }
.paper figcaption.danger-text { color: var(--danger); }

.tell {
    flex: 1;
    align-self: center;
    min-width: 0;
    margin-right: auto;
}

@media (max-width: 1080px) {
    .desk { grid-template-columns: minmax(0, 1fr); }
    .paper { position: relative; }
    .paper canvas { width: 100%; height: auto; }
}
</style>
