<script setup>
import { computed, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import EndDialog from '@/components/recruitment/EndDialog.vue';
import FeedbackDialog from '@/components/recruitment/FeedbackDialog.vue';
import InterviewCard from '@/components/recruitment/InterviewCard.vue';
import InterviewForm from '@/components/recruitment/InterviewForm.vue';
import OfferDialog from '@/components/recruitment/OfferDialog.vue';
import { ASSISTANT } from '@/lib/assistant';
import { shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { ACTIVE_STAGES, cancelledMail, eventLabel, HIRE_STATE, interviewTime, MATCH, matchSeverity, OFFER_BASES, OFFER_STATUS, sourceLabel, stageOf } from '@/lib/recruitment';
import { stampTime } from '@/lib/supplies';
import { candidateFileItem } from '@/recruitment';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

/** One candidate's way through one opening: the stage, what the AI and the interviewers thought, the offer, the hire, and what happened when. */
const props = defineProps({ application: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const auth = useAuthStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const busy = ref('');
const planning = ref(false);
const moving = ref(null);
const offering = ref(false);
const ending = ref(false);
const giving = ref(null);
const note = ref('');
const base = computed(() => `/workspaces/${office.slug}/recruitment/applications/${props.application.ref}`);
const can = computed(() => props.application.can);
const stage = computed(() => stageOf(props.application.stage));
const offer = computed(() => props.application.offer);
const amount = computed(() => (offer.value?.amount == null ? '' : `${payMoney(offer.value.amount, offer.value.currency)} ${OFFER_BASES.find((basis) => basis.value === offer.value.basis)?.label ?? ''}`));
const readable = computed(() => props.application.candidate.readable);
const at = (iso) => stampTime(iso, office.workspace.timezone);
const openLetter = () => ui.openMediaPreview({ items: [candidateFileItem(office, props.application.candidate.ref, offer.value.letter)], index: 0 });

async function send(step, body, done, path = `${base.value}/${step}`) {
    busy.value = step;
    try {
        const { data } = await api.post(path, body, step === 'screen' ? { timeout: 200000 } : undefined);
        if (done) toast.add({ severity: 'success', summary: props.application.candidate.name, detail: done, life: 2800 });
        emit('changed', data.application ?? null);

        return true;
    } catch (error) {
        toast.add({ severity: 'error', summary: props.application.candidate.name, detail: errorText(error), life: 6000 });
        emit('changed', null);

        return false;
    } finally {
        busy.value = '';
    }
}
const move = (to) => send('move', { stage: to }, `Moved to ${stageOf(to).label}.`);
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
        rejectProps: { label: 'Not yet', severity: 'secondary', text: true },
        acceptProps: { label: again ? 'Send invite' : 'Hire and invite' },
        accept: () => send('hire', {}, again ? 'A new invite was sent.' : 'Hired. The invite is on its way.'),
    });
}
function cancelInterview(interview) {
    const tells = can.value.email;
    confirm.require({
        header: `Cancel interview ${interview.round}?`,
        message: tells ? `The interviewers are told, and ${props.application.candidate.name} is emailed that it cannot take place.` : 'The interviewers are told. Tell the candidate yourself.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Cancel interview', severity: 'danger' },
        accept: () => send('cancel', tells ? { email: cancelledMail({ candidate: props.application.candidate.name, opening: props.application.opening.title, company: office.workspace.name, when: interviewTime(interview.starts_at, office.workspace.timezone), sender: auth.user?.name ?? '' }) } : {}, 'The interview is cancelled.', `/workspaces/${office.slug}/recruitment/interviews/${interview.ref}/cancel`),
    });
}
</script>

<template>
    <section class="panel recruit-application">
        <header class="card-head">
            <div class="setting-copy">
                <h2><RouterLink :to="`/w/${office.slug}/recruitment/openings/${application.opening.ref}`">{{ application.opening.title }}</RouterLink></h2>
                <small>{{ [sourceLabel(application.source), `in this stage since ${shortDay(application.stage_changed_at.slice(0, 10))}`].filter(Boolean).join(' · ') }}</small>
            </div>
            <Tag :value="stage.label" :severity="stage.severity" />
        </header>

        <div v-if="can.move" class="recruit-stages" role="group" aria-label="Stage">
            <button v-for="step in ACTIVE_STAGES" :key="step.value" type="button" :class="{ on: step.value === application.stage }" :disabled="busy !== '' || step.value === application.stage" @click="step.value === 'offer' ? offering = true : move(step.value)">{{ step.label }}</button>
        </div>
        <p v-if="application.reason" class="leave-reason asset-note">{{ application.reason }}</p>
        <p v-if="application.hire" :class="['settings-note', 'recruit-hire', application.hire]"><i :class="['pi', application.hire === 'joined' ? 'pi-check-circle' : application.hire === 'expired' ? 'pi-exclamation-triangle' : 'pi-send']" aria-hidden="true" /><span>{{ HIRE_STATE[application.hire] }}</span></p>

        <div v-if="can.interview || can.offer || can.hire || can.screen || can.restore || can.end" class="asset-actions">
            <Button v-if="can.interview" label="Plan interview" icon="pi pi-calendar-plus" size="small" severity="secondary" outlined @click="moving = null; planning = true" />
            <Button v-if="can.offer" :label="offer ? 'Change offer' : 'Make offer'" icon="pi pi-file-edit" size="small" severity="secondary" outlined @click="offering = true" />
            <Button v-if="can.hire" :label="application.hire === 'expired' ? 'Send invite again' : 'Hire'" icon="pi pi-user-plus" size="small" :loading="busy === 'hire'" @click="hire" />
            <Button v-if="can.screen" :label="application.screening ? `Screen again with ${ASSISTANT}` : `Screen with ${ASSISTANT}`" icon="tock-icon" size="small" severity="secondary" outlined :loading="busy === 'screen'" :disabled="!readable" @click="send('screen', {}, 'The CV was read.')" />
            <Button v-if="can.restore" label="Consider again" icon="pi pi-undo" size="small" severity="secondary" outlined :loading="busy === 'restore'" @click="send('restore', {}, 'Being considered again.')" />
            <Button v-if="can.end" label="Reject or withdraw" size="small" severity="danger" text @click="ending = true" />
        </div>
        <p v-if="can.screen && !readable" class="fine">{{ ASSISTANT }} reads a CV that is a PDF with text in it, or a Word file (.docx). A scan, a photo or an old .doc file has no text it can read.</p>
        <p v-if="!can.hire && application.stage === 'offer' && can.move && !office.can('people.invite')" class="fine">Hiring sends an invite, so it also takes “Invite people”.</p>

        <div v-if="application.screening" class="recruit-screening">
            <header><strong><i class="tock-icon" aria-hidden="true" /> {{ ASSISTANT }}'s opinion</strong><Tag :value="MATCH[application.screening.rating]" :severity="matchSeverity(application.screening.rating)" /></header>
            <p>{{ application.screening.summary }}</p>
            <div v-if="application.screening.strengths.length"><small>Shows</small><ul><li v-for="line in application.screening.strengths" :key="line">{{ line }}</li></ul></div>
            <div v-if="application.screening.gaps.length"><small>Does not show</small><ul><li v-for="line in application.screening.gaps" :key="line">{{ line }}</li></ul></div>
            <small>Written by an AI from the CV without the name and contacts, {{ at(application.screening.at) }}. It can be wrong: read the CV before you decide.</small>
        </div>

        <div v-if="offer" class="recruit-block">
            <h3>Offer</h3>
            <div class="detail-rows">
                <div><span>Status</span><strong>{{ OFFER_STATUS[offer.status] }}</strong></div>
                <div v-if="offer.title"><span>Job title</span><strong>{{ offer.title }}</strong></div>
                <div v-if="offer.start_on"><span>First day</span><strong>{{ shortDay(offer.start_on) }}</strong></div>
                <div v-if="amount"><span>Salary</span><strong>{{ amount }}</strong></div>
                <div v-if="offer.sent_at"><span>Emailed</span><strong>{{ at(offer.sent_at) }}</strong></div>
                <div v-if="offer.answered_at"><span>Answered by the candidate</span><strong>{{ at(offer.answered_at) }}</strong></div>
                <div v-else-if="offer.link"><span>Waiting for their answer</span><strong>{{ offer.answer_by ? `until ${shortDay(offer.answer_by)}` : 'from the email' }}</strong></div>
                <div v-if="offer.letter"><span>Offer letter</span><strong><button type="button" class="text-link" @click="openLetter">{{ offer.letter.name }}</button></strong></div>
            </div>
            <p v-if="offer.sent_at && !offer.link && !offer.answered_at && offer.status === 'made'" class="fine">The buttons in the email do not answer any more: the offer changed, the day to answer by is over, or it was sent without them. Email it again, or note their answer here.</p>
            <div v-if="can.answer" class="asset-actions">
                <Button v-if="can.send" :label="offer.sent_at ? 'Email it again' : 'Email the offer'" icon="pi pi-send" size="small" :severity="offer.sent_at ? 'secondary' : undefined" :outlined="Boolean(offer.sent_at)" @click="offering = true" />
                <Button v-if="offer.status !== 'accepted'" label="They accepted" size="small" severity="secondary" outlined :loading="busy === 'offer/answer'" @click="send('offer/answer', { status: 'accepted' }, 'The offer is accepted.')" />
                <Button v-if="offer.status !== 'declined'" label="They declined" size="small" severity="secondary" text :loading="busy === 'offer/answer'" @click="send('offer/answer', { status: 'declined' }, 'The offer is declined.')" />
                <Button v-if="offer.status !== 'made'" label="Still open" size="small" severity="secondary" text @click="send('offer/answer', { status: 'made' }, 'The offer is open again.')" />
            </div>
        </div>

        <div v-if="application.interviews.length" class="recruit-block">
            <h3>Interviews</h3>
            <div class="recruit-interviews">
                <InterviewCard v-for="interview in application.interviews" :key="interview.ref" :interview="interview" manage @feedback="giving = { ...interview, candidate: application.candidate, opening: application.opening }" @edit="moving = interview; planning = true" @cancel="cancelInterview" />
            </div>
        </div>

        <div class="recruit-block">
            <h3>History</h3>
            <form v-if="can.note" class="recruit-note" @submit.prevent="addNote">
                <Textarea v-model="note" rows="1" maxlength="2000" auto-resize placeholder="Add a note for the other recruiters" aria-label="Note" fluid />
                <Button label="Add" type="submit" size="small" severity="secondary" outlined :loading="busy === 'note'" :disabled="!note.trim()" />
            </form>
            <ol class="asset-events">
                <li v-for="event in [...application.events].reverse()" :key="event.id">
                    <span class="asset-event-icon"><i :class="['pi', event.type === 'note' ? 'pi-comment' : 'pi-circle-fill']" aria-hidden="true" /></span>
                    <div class="setting-copy">
                        <strong>{{ eventLabel(event) }}</strong>
                        <p v-if="event.note" class="recruit-feedback">{{ event.note }}</p>
                        <small>{{ [event.by, at(event.at)].filter(Boolean).join(', ') }}</small>
                    </div>
                </li>
            </ol>
        </div>

        <InterviewForm v-model:visible="planning" :application="application" :interview="moving" @saved="emit('changed', null)" />
        <OfferDialog v-model:visible="offering" :application="application" @saved="(row) => emit('changed', row)" />
        <EndDialog v-model:visible="ending" :application="application" @saved="(row) => emit('changed', row)" />
        <FeedbackDialog v-model:interview="giving" @saved="emit('changed', null)" />
    </section>
</template>
