<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { companyClock, INTERVIEW_KINDS, interviewMail, interviewTime, placeLabel } from '@/lib/recruitment';
import { useRecruitmentOptions } from '@/recruitment';
import RecruitAi from '@/components/recruitment/RecruitAi.vue';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';
import { isoDateInZone } from '@/time';

/** Plans an interview, or with `interview` moves one. The candidate is emailed what the recruiter reads here first. */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ application: { type: Object, required: true }, interview: { type: Object, default: null } });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const { options, loadOptions } = useRecruitmentOptions(office);
const busy = ref(false);
const form = reactive({ day: '', time: '10:00', minutes: 45, kind: 'video', place: '', note: '', panel: [], tell: true, subject: '', body: '' });
const zone = computed(() => office.workspace.timezone);
const people = computed(() => (options.value?.people ?? []).map((person) => ({ value: person.id, label: person.title ? `${person.name} · ${person.title}` : person.name })));
const mails = computed(() => props.application.can.email);
const startsAt = computed(() => (form.day && form.time ? `${form.day} ${form.time}` : ''));
/** The same moment as the server will keep, to say it in words. */
const when = computed(() => {
    if (!startsAt.value) return '';
    // What the company's clock shows is not what this device's shows: find the instant whose company time is the one typed.
    const guess = new Date(`${form.day}T${form.time}:00Z`);
    const shown = companyClock(guess.toISOString(), zone.value);
    const off = new Date(`${shown.day}T${shown.time}:00Z`) - guess;

    return interviewTime(new Date(guess - off).toISOString(), zone.value);
});
const draft = () => interviewMail({ candidate: props.application.candidate.name, opening: props.application.opening.title, company: office.workspace.name, when: when.value, kind: form.kind, place: form.place.trim(), minutes: form.minutes || 45, sender: auth.user?.name ?? '' });
let written = '';
/** The text follows the time and place until the recruiter changes a word of it. */
watch(() => [when.value, form.kind, form.place, form.minutes], () => {
    if (form.body !== written) return;
    const mail = draft();
    form.subject = mail.subject;
    form.body = written = mail.body;
});

watch(visible, (on) => {
    if (!on) return;
    loadOptions();
    const from = props.interview;
    const clock = from ? companyClock(from.starts_at, zone.value) : { day: isoDateInZone(zone.value), time: '10:00' };
    Object.assign(form, {
        day: clock.day, time: clock.time, minutes: from?.minutes ?? 45, kind: from?.kind ?? 'video', place: from?.place ?? '', note: from?.note ?? '',
        panel: from ? from.panel.map((seat) => seat.user?.id).filter(Boolean) : [],
        // A change of the note or the panel is nothing to write to the candidate about. A new time is: the recruiter turns it on.
        tell: mails.value && !from,
    });
    const mail = draft();
    form.subject = mail.subject;
    form.body = written = mail.body;
});
async function save() {
    busy.value = true;
    const body = {
        starts_at: startsAt.value, minutes: form.minutes || 45, kind: form.kind, place: form.place.trim() || null, note: form.note.trim() || null, panel: form.panel,
        ...(mails.value && form.tell ? { email: { subject: form.subject.trim(), body: form.body.trim() } } : {}),
    };
    const base = `/workspaces/${office.slug}/recruitment`;
    try {
        const { data } = props.interview ? await api.put(`${base}/interviews/${props.interview.ref}`, body) : await api.post(`${base}/applications/${props.application.ref}/interviews`, body);
        toast.add({ severity: 'success', summary: props.application.candidate.name, detail: `${props.interview ? 'Saved.' : 'The interview is planned.'} ${mails.value && form.tell ? 'The candidate was emailed.' : props.interview ? 'The candidate was not emailed.' : 'Tell the candidate yourself.'}`, life: 3200 });
        visible.value = false;
        emit('saved', data.interview);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Interview', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '40rem' }" class="smack-dialog">
        <template #header><div class="dialog-title"><div><strong>{{ interview ? `Interview ${interview.round}` : 'Plan an interview' }}</strong><small>{{ application.candidate.name }} · {{ application.opening.title }}</small></div></div></template>
        <form class="form-stack" @submit.prevent="save">
            <div class="form-grid two">
                <div class="field"><label for="interview-day">Day</label><DateField v-model="form.day" input-id="interview-day" /></div>
                <div class="field"><label for="interview-time">Time</label><DateField v-model="form.time" input-id="interview-time" time /></div>
                <div class="field"><label id="interview-kind">How</label><Select v-model="form.kind" :options="INTERVIEW_KINDS" option-label="label" option-value="value" aria-labelledby="interview-kind" fluid /></div>
                <div class="field"><label for="interview-minutes">Minutes</label><InputNumber v-model="form.minutes" input-id="interview-minutes" :min="5" :max="600" :step="15" :use-grouping="false" fluid @input="({ value }) => { form.minutes = value; }" /></div>
            </div>
            <p v-if="when" class="fine">{{ when }}, by the clock of {{ office.workspace.name }} ({{ zone }}).</p>
            <div class="field"><label for="interview-place">{{ placeLabel(form.kind) }}</label><InputText id="interview-place" v-model="form.place" maxlength="300" autocomplete="off" fluid /></div>
            <div class="field"><label id="interview-panel">Interviewers</label><MultiSelect v-model="form.panel" :options="people" option-label="label" option-value="value" filter display="chip" :selection-limit="8" aria-labelledby="interview-panel" placeholder="Choose colleagues" fluid /><p class="fine">They are told, see the CV, and say what they thought. They do not see contacts, notes or the offer.</p></div>
            <div class="field"><label for="interview-note">For the interviewers (optional)</label><Textarea id="interview-note" v-model="form.note" rows="2" maxlength="2000" auto-resize fluid /></div>
            <template v-if="mails">
                <div class="setting recruit-tell">
                    <div class="setting-copy"><label for="interview-tell">Email {{ application.candidate.name }}</label><small>{{ interview ? 'Turn this on when the time or place changed. ' : '' }}To {{ application.candidate.email }}, with the time as a calendar file. A reply comes to you.</small></div>
                    <div class="setting-control"><ToggleSwitch v-model="form.tell" input-id="interview-tell" /></div>
                </div>
                <template v-if="form.tell">
                    <div class="field"><label for="interview-subject">Subject</label><InputText id="interview-subject" v-model="form.subject" maxlength="160" fluid /></div>
                    <div class="field"><label for="interview-body">Message</label><Textarea id="interview-body" v-model="form.body" rows="9" maxlength="4000" fluid /><RecruitAi v-model="form.body" kind="email" about="interview" :application="application.ref" :title="application.opening.title" :keep="[application.candidate.name, office.workspace.name]" /></div>
                </template>
            </template>
            <p v-else class="fine">{{ application.candidate.email ? 'Emails to candidates are turned off, so tell them yourself.' : 'There is no email for this candidate, so tell them yourself.' }}</p>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" text @click="visible = false" />
                <Button :label="interview ? 'Save' : 'Plan interview'" type="submit" :loading="busy" :disabled="!startsAt || !form.panel.length || (mails && form.tell && (!form.subject.trim() || !form.body.trim()))" />
            </div>
        </form>
    </Dialog>
</template>
