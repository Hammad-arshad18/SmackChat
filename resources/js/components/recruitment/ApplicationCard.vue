<script setup>
import { computed, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api from '@/api';
import EndDialog from '@/components/recruitment/EndDialog.vue';
import FeedbackDialog from '@/components/recruitment/FeedbackDialog.vue';
import InterviewCard from '@/components/recruitment/InterviewCard.vue';
import InterviewForm from '@/components/recruitment/InterviewForm.vue';
import OfferDialog from '@/components/recruitment/OfferDialog.vue';
import UiActions from '@/components/ui/UiActions.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiState from '@/components/ui/UiState.vue';
import UiSteps from '@/components/ui/UiSteps.vue';
import UiTimeline from '@/components/ui/UiTimeline.vue';
import { ASSISTANT } from '@/lib/assistant';
import { shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { ACTIVE_STAGES, cancelledMail, eventLabel, HIRE_STATE, interviewTime, MATCH, matchSeverity, OFFER_BASES, OFFER_STATUS, sourceLabel, stageOf } from '@/lib/recruitment';
import { stampTime } from '@/lib/supplies';
import { candidateFileItem } from '@/recruitment';
import { toneOf, useChange } from '@/records';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

/**
 * One candidate's way through one opening: the stage, what the AI and the interviewers thought, the offer,
 * the hire, and what happened when. A card on their page, and with `beside` parts of the side panel.
 */
const props = defineProps({ application: { type: Object, required: true }, beside: { type: Boolean, default: false } });
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const auth = useAuthStore();
const ui = useUiStore();
const confirm = useConfirm();
const planning = ref(false);
const moving = ref(null);
const offering = ref(false);
const ending = ref(false);
const giving = ref(null);
const note = ref('');
const base = computed(() => `/workspaces/${office.slug}/recruitment/applications/${props.application.ref}`);
const can = computed(() => props.application.can);
/** The steps to a hire. Someone who was rejected or withdrew stopped after the last one they were in. */
const way = computed(() => {
    const { stage, events } = props.application;
    const all = [...ACTIVE_STAGES.map((step) => step.value), 'hired'];
    if (all.includes(stage)) return { steps: all.map((step) => stageOf(step).label), at: all.indexOf(stage), finished: stage === 'hired' };
    const last = Math.max(0, all.indexOf(events.findLast((event) => event.type === 'stage' && all.includes(event.stage))?.stage));

    return { steps: [...all.slice(0, last + 1), stage].map((step) => stageOf(step).label), at: last + 1, stopped: true };
});
const offer = computed(() => props.application.offer);
const amount = computed(() => (offer.value?.amount == null ? '' : `${payMoney(offer.value.amount, offer.value.currency)} ${OFFER_BASES.find((basis) => basis.value === offer.value.basis)?.label ?? ''}`));
const readable = computed(() => props.application.candidate.readable);
const at = (iso) => stampTime(iso, office.workspace.timezone);
const openLetter = () => ui.openMediaPreview({ items: [candidateFileItem(office, props.application.candidate.ref, offer.value.letter)], index: 0 });

const { busy, send: change } = useChange(() => props.application.candidate.name, (data) => emit('changed', data?.application ?? null), { counts: false });
const send = (step, body, done, path = `${base.value}/${step}`) => change(step, () => api.post(path, body, step === 'screen' ? { timeout: 200000 } : undefined), done);
const move = (to) => change(`to-${to}`, () => api.post(`${base.value}/move`, { stage: to }), `Moved to ${stageOf(to).label}.`);
const answer = (status, done) => change(status, () => api.post(`${base.value}/offer/answer`, { status }), done);
async function addNote() {
    if (await send('note', { note: note.value.trim() }, '')) note.value = '';
}
function hire() {
    const again = props.application.hire === 'expired';
    confirm.require({
        header: again ? 'Send the invite again?' : `Hire ${props.application.candidate.name}?`,
        message: again
            ? `A new invite goes to ${props.application.candidate.email}.`
            : `An invite to ${office.workspace.name} goes to ${props.application.candidate.email}. When they accept it they are a member here: the job title, department and first day go into their employee record, and their CV into their documents. Revoking the invite under People takes the hire back.`,
        rejectProps: { label: 'Not yet', severity: 'secondary' },
        acceptProps: { label: again ? 'Send invite' : 'Hire and invite' },
        accept: () => send('hire', {}, again ? 'A new invite was sent.' : 'Hired. The invite is on its way.'),
    });
}
function cancelInterview(interview) {
    const tells = can.value.email;
    confirm.require({
        header: `Cancel interview ${interview.round}?`,
        message: tells ? `The interviewers are told, and ${props.application.candidate.name} is emailed that it cannot take place.` : 'The interviewers are told. Tell the candidate yourself.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Cancel interview', severity: 'danger' },
        accept: () => send('cancel', tells ? { email: cancelledMail({ candidate: props.application.candidate.name, opening: props.application.opening.title, company: office.workspace.name, when: interviewTime(interview.starts_at, office.workspace.timezone), sender: auth.user?.name ?? '' }) } : {}, 'The interview is cancelled.', `/workspaces/${office.slug}/recruitment/interviews/${interview.ref}/cancel`),
    });
}
const offerFacts = computed(() => [
    { label: 'Status', value: OFFER_STATUS[offer.value.status] },
    { label: 'Job title', value: offer.value.title },
    { label: 'First day', value: shortDay(offer.value.start_on) },
    { label: 'Salary', value: amount.value },
    { label: 'Emailed', value: offer.value.sent_at && at(offer.value.sent_at) },
    offer.value.answered_at
        ? { label: 'Answered', value: `by the candidate, ${at(offer.value.answered_at)}` }
        : offer.value.link && { label: 'Can answer', value: offer.value.answer_by ? `from the email, until ${shortDay(offer.value.answer_by)}` : 'from the email' },
]);
const actions = computed(() => {
    const { stage, hire: hired, screening } = props.application;
    const others = ACTIVE_STAGES.filter((step) => step.value !== stage && step.value !== 'offer' && !(stage === 'applied' && step.value === 'shortlisted'));

    return [
        can.value.hire && { key: 'hire', label: hired === 'expired' ? 'Send invite again' : 'Hire', icon: 'pi pi-user-plus', main: true, run: hire },
        can.value.restore && { key: 'restore', label: 'Consider again', icon: 'pi pi-undo', run: () => send('restore', {}, 'Being considered again.') },
        can.value.move && stage === 'applied' && { key: 'to-shortlisted', label: 'Shortlist', icon: 'pi pi-check', run: () => move('shortlisted') },
        can.value.interview && { key: 'interview', label: 'Plan interview', icon: 'pi pi-calendar-plus', run: () => { moving.value = null; planning.value = true; } },
        can.value.end && { key: 'end', label: 'Reject or withdraw', icon: 'pi pi-ban', run: () => { ending.value = true; } },
        can.value.offer && { key: 'offer', label: offer.value ? 'Change offer' : 'Make offer', icon: 'pi pi-file-edit', run: () => { offering.value = true; } },
        can.value.screen && { key: 'screen', label: screening ? `Screen again with ${ASSISTANT}` : `Screen with ${ASSISTANT}`, icon: 'tock-icon', disabled: !readable.value, run: () => send('screen', {}, 'The CV was read.') },
        ...(can.value.move ? others.map((step) => ({ key: `to-${step.value}`, label: `Move to ${step.label}`, icon: 'pi pi-arrow-right', run: () => move(step.value) })) : []),
    ].filter(Boolean);
});
/** After the offer was made: the email of it, and the answer when a recruiter hears it. */
const answers = computed(() => (!can.value.answer ? [] : [
    can.value.send && { key: 'email', label: offer.value.sent_at ? 'Email it again' : 'Email the offer', icon: 'pi pi-send', run: () => { offering.value = true; } },
    offer.value.status !== 'accepted' && { key: 'accepted', label: 'They accepted', icon: 'pi pi-check', run: () => answer('accepted', 'The offer is accepted.') },
    offer.value.status !== 'declined' && { key: 'declined', label: 'They declined', icon: 'pi pi-times', run: () => answer('declined', 'The offer is declined.') },
    offer.value.status !== 'made' && { key: 'made', label: 'Still open', icon: 'pi pi-undo', run: () => answer('made', 'The offer is open again.') },
].filter(Boolean)));
const history = computed(() => [...props.application.events].reverse().map((event) => ({ id: event.id, title: eventLabel(event), text: event.note, sub: [event.by, at(event.at)].filter(Boolean).join(', ') })));
</script>

<template>
    <section class="application" :class="{ beside }">
        <div class="part">
            <header class="head">
                <h2><RouterLink :to="`/w/${office.slug}/recruitment/openings/${application.opening.ref}`">{{ application.opening.title }}</RouterLink></h2>
                <span class="fine">{{ [sourceLabel(application.source), `in this stage since ${shortDay(application.stage_changed_at.slice(0, 10))}`].filter(Boolean).join(', ') }}</span>
            </header>
            <UiSteps v-bind="way" />
            <p v-if="application.reason" class="said">{{ application.reason }}</p>
            <UiNotice v-if="application.hire" :tone="{ joined: 'good', expired: 'warn' }[application.hire] || 'info'" :icon="application.hire === 'invited' ? 'pi pi-send' : ''">{{ HIRE_STATE[application.hire] }}</UiNotice>
            <UiActions v-if="actions.length" :actions="actions" :of="application.opening.title" :busy="busy" :beside="beside" start :front="beside ? 2 : 4" />
            <p v-if="can.screen && !readable" class="fine">{{ ASSISTANT }} reads a CV that is a PDF with text in it, or a Word file (.docx). A scan, a photo or an old .doc file has no text it can read.</p>
            <p v-if="!can.hire && application.stage === 'offer' && can.move && !office.can('people.invite')" class="fine">Hiring sends an invite, so it also takes “Invite people”.</p>
        </div>

        <div v-if="offer" class="part">
            <h3>Offer</h3>
            <UiFacts :items="offerFacts">
                <div v-if="offer.letter"><dt>Offer letter</dt><dd><button type="button" class="text-link" @click="openLetter">{{ offer.letter.name }}</button></dd></div>
            </UiFacts>
            <p v-if="offer.sent_at && !offer.link && !offer.answered_at && offer.status === 'made'" class="fine">The buttons in the email do not answer any more: the offer changed, the day to answer by is over, or it was sent without them. Email it again, or note their answer here.</p>
            <UiActions v-if="answers.length" :actions="answers" of="the offer" :busy="busy" beside start :front="3" />
        </div>

        <div v-if="application.interviews.length" class="part">
            <h3>Interviews</h3>
            <div><InterviewCard v-for="interview in application.interviews" :key="interview.ref" :interview="interview" @feedback="giving = { ...interview, candidate: application.candidate, opening: application.opening }" @edit="moving = interview; planning = true" @cancel="cancelInterview" /></div>
        </div>

        <div v-if="application.screening" class="part opinion">
            <header class="head"><h3><i class="tock-icon" aria-hidden="true" />{{ ASSISTANT }}'s opinion</h3><UiState :tone="toneOf(matchSeverity(application.screening.rating))">{{ MATCH[application.screening.rating] }}</UiState></header>
            <p>{{ application.screening.summary }}</p>
            <div v-if="application.screening.strengths.length || application.screening.gaps.length" class="lists">
                <div v-if="application.screening.strengths.length"><h4>Shows</h4><ul><li v-for="line in application.screening.strengths" :key="line">{{ line }}</li></ul></div>
                <div v-if="application.screening.gaps.length"><h4>Does not show</h4><ul><li v-for="line in application.screening.gaps" :key="line">{{ line }}</li></ul></div>
            </div>
            <p class="fine">Written by an AI from the CV without the name and contacts, {{ at(application.screening.at) }}. It can be wrong: read the CV before you decide.</p>
        </div>

        <div class="part">
            <h3>History</h3>
            <form v-if="can.note" class="add-note" @submit.prevent="addNote">
                <Textarea v-model="note" rows="1" maxlength="2000" auto-resize placeholder="Add a note for the other recruiters" aria-label="Note" fluid />
                <Button label="Add" type="submit" severity="secondary" :loading="busy === 'note'" :disabled="!note.trim()" />
            </form>
            <UiTimeline :items="history" />
        </div>

        <InterviewForm v-model:visible="planning" :application="application" :interview="moving" @saved="emit('changed', null)" />
        <OfferDialog v-model:visible="offering" :application="application" @saved="(row) => emit('changed', row)" />
        <EndDialog v-model:visible="ending" :application="application" @saved="(row) => emit('changed', row)" />
        <FeedbackDialog v-model:interview="giving" @saved="emit('changed', null)" />
    </section>
</template>

<style scoped>
.application {
    min-width: 0;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
}

.application.beside {
    border: 0;
    border-radius: 0;
}

.part {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    padding: 16px;
}

.part + .part,
.beside .part { border-top: 1px solid var(--line); }
.beside .part { padding: 14px 20px; }

.head {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 2px 12px;
}

h2 a { text-decoration: none; }
h2 a:hover { text-decoration: underline; text-underline-offset: 2px; }
h3 { font-size: var(--type-base); }

h3 .tock-icon {
    margin-right: 7px;
    vertical-align: -2px;
}

h4 {
    margin-bottom: 2px;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
}

.said {
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.opinion p,
.opinion li { line-height: 1.5; overflow-wrap: anywhere; }

.lists {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
    gap: 12px 24px;
}

.lists ul {
    margin: 0;
    padding-left: 16px;
}

.add-note {
    display: flex;
    align-items: flex-start;
    gap: 8px;
}

.add-note :deep(.p-textarea.p-component) { min-height: var(--control); }
</style>
