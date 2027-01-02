<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import MoneyField from '@/components/MoneyField.vue';
import { EMPLOYMENT_TYPES, labelOf } from '@/lib/employees';
import { currencies, payMoney } from '@/lib/payroll';
import { OFFER_BASES, offerDetails, offerMail } from '@/lib/recruitment';
import { CV_ACCEPT, useRecruitmentOptions } from '@/recruitment';
import UiFacts from '@/components/ui/UiFacts.vue';
import RecruitAi from '@/components/recruitment/RecruitAi.vue';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';
import { isoDateInZone } from '@/time';

/**
 * What the company offers a candidate, and the email that tells them. The amount is shown and sent only by
 * someone who may see offer amounts. The email is what stands here: the text, the table under it, the
 * letter and the two buttons, and nothing goes out while the switch is off.
 */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ application: { type: Object, required: true } });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const { options, loadOptions } = useRecruitmentOptions(office);
const allCurrencies = currencies();
const busy = ref(false);
const picker = ref(null);
const form = reactive({
    title: '', start_on: '', amount: null, currency: 'USD', basis: 'month',
    tell: false, subject: '', body: '', salary: true, answers: true, answer_by: '', letter: null, attach: true,
});
const amounts = computed(() => props.application.can.amounts);
const mails = computed(() => props.application.can.email);
const today = computed(() => isoDateInZone(office.workspace.timezone));
/** The letter that was added with an earlier email. Only people who see amounts get it. */
const kept = computed(() => props.application.offer?.letter ?? null);
const withLetter = computed(() => Boolean(form.letter) || (Boolean(kept.value) && form.attach));
const salary = computed(() => (amounts.value && form.salary && form.amount !== null
    ? `${payMoney(form.amount, form.currency)} ${OFFER_BASES.find((basis) => basis.value === form.basis)?.label ?? ''}`.trim()
    : ''));
const details = computed(() => offerDetails({
    title: form.title.trim(), department: props.application.opening.department, type: labelOf(EMPLOYMENT_TYPES, props.application.opening.employment_type),
    office: props.application.opening.office, startOn: form.start_on, salary: salary.value, answerBy: form.answer_by,
}));
const draft = () => offerMail({
    candidate: props.application.candidate.name, title: form.title.trim() || props.application.opening.title, company: office.workspace.name,
    letter: withLetter.value, answers: form.answers, answerBy: form.answer_by, sender: auth.user?.name ?? '', senderTitle: auth.user?.title ?? '',
});
let written = { subject: '', body: '' };
function propose() {
    const mail = draft();
    if (form.subject === written.subject) form.subject = mail.subject;
    if (form.body === written.body) form.body = mail.body;
    written = mail;
}
/** The text follows the offer until the recruiter changes a word of it. */
watch(() => [form.title, form.answers, form.answer_by, withLetter.value], propose);
const late = computed(() => Boolean(form.answer_by) && form.answer_by < today.value);
const ready = computed(() => !form.tell || (form.subject.trim() && form.body.trim() && !late.value));

watch(visible, async (on) => {
    if (!on) return;
    const offer = props.application.offer;
    Object.assign(form, {
        title: offer?.title ?? props.application.opening.title.slice(0, 80), start_on: offer?.start_on ?? '', amount: offer?.amount ?? null,
        currency: offer?.currency ?? options.value?.currency ?? 'USD', basis: offer?.basis ?? 'month',
        // Offered by default the first time. Afterwards a change of the offer is not written to the candidate unless the recruiter says so.
        tell: mails.value && !offer?.sent_at, salary: true, answers: true, answer_by: offer?.answer_by && offer.answer_by >= today.value ? offer.answer_by : '',
        letter: null, attach: true, subject: '', body: '',
    });
    written = { subject: '', body: '' };
    propose();
    await loadOptions();
    if (!offer?.currency && options.value?.currency) form.currency = options.value.currency;
});
async function chose(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) return;
    if (file.size > 10 * 1024 * 1024) {
        toast.add({ severity: 'warn', summary: 'Offer letter', detail: 'An offer letter can be up to 10 MB.', life: 5000 });

        return;
    }
    form.letter = file;
}
async function save() {
    busy.value = true;
    const base = `/workspaces/${office.slug}/recruitment/applications/${props.application.ref}/offer`;
    let saved = null;
    try {
        saved = (await api.post(base, {
            title: form.title.trim() || null, start_on: form.start_on || null,
            // Left out by someone who does not see it, so that the one that is there stays.
            ...(amounts.value ? { amount: form.amount, currency: form.amount === null ? null : form.currency, basis: form.amount === null ? null : form.basis } : {}),
        })).data.application;
        if (form.tell) {
            const body = new FormData();
            body.append('subject', form.subject.trim());
            body.append('body', form.body.trim());
            body.append('answer', form.answers ? '1' : '0');
            if (form.answer_by) body.append('answer_by', form.answer_by);
            details.value.forEach((detail, index) => {
                body.append(`details[${index}][label]`, detail.label);
                body.append(`details[${index}][value]`, detail.value);
            });
            if (form.letter) body.append('letter', form.letter);
            body.append('attach', withLetter.value ? '1' : '0');
            saved = (await api.post(`${base}/send`, body)).data.application;
        }
        toast.add({ severity: 'success', summary: props.application.candidate.name, detail: form.tell ? 'The offer is saved and was emailed.' : 'The offer is saved. Nothing was emailed.', life: 3000 });
        visible.value = false;
    } catch (error) {
        toast.add({ severity: 'error', summary: saved ? 'The offer is saved, but it was not emailed' : 'Offer', detail: errorText(error), life: 6000 });
    } finally {
        busy.value = false;
        if (saved) emit('saved', saved);
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '42rem' }" class="smack-dialog" :closable="!busy">
        <template #header><div class="dialog-title"><div><strong>Offer</strong><small>{{ application.candidate.name }}, {{ application.opening.title }}</small></div></div></template>
        <form class="form-stack" @submit.prevent="save">
            <div class="form-grid two">
                <div class="field"><label for="offer-title">Job title</label><InputText id="offer-title" v-model="form.title" maxlength="80" autocomplete="off" fluid /></div>
                <div class="field"><label for="offer-start">First day (optional)</label><DateField v-model="form.start_on" input-id="offer-start" /></div>
            </div>
            <template v-if="amounts">
                <div class="form-grid two">
                    <div class="field"><label for="offer-amount">Salary (optional)</label><MoneyField v-model="form.amount" input-id="offer-amount" :currency="form.currency" /></div>
                    <div class="field"><label id="offer-basis">For</label><Select v-model="form.basis" :options="OFFER_BASES" option-label="label" option-value="value" aria-labelledby="offer-basis" fluid /></div>
                    <div class="field"><label id="offer-currency">Currency</label><Select v-model="form.currency" :options="allCurrencies" option-label="label" option-value="value" filter aria-labelledby="offer-currency" fluid /></div>
                </div>
                <p class="fine">Only the people the owner named see the amount. It does not become their salary in Payroll: enter that there when they start.</p>
            </template>
            <p class="fine">When they join, the job title and the first day go into their employee record.</p>

            <template v-if="mails">
                <div class="setting">
                    <div class="setting-copy"><label for="offer-tell">Email the offer to {{ application.candidate.name }}</label><small>To {{ application.candidate.email }}. A reply comes to you.{{ application.offer?.sent_at ? ' It was emailed before: sending again makes the buttons of the earlier email stop working.' : '' }}</small></div>
                    <div class="setting-control"><ToggleSwitch v-model="form.tell" input-id="offer-tell" /></div>
                </div>
                <template v-if="form.tell">
                    <div class="field"><label for="offer-subject">Subject</label><InputText id="offer-subject" v-model="form.subject" maxlength="160" fluid /></div>
                    <div class="field"><label for="offer-body">Message</label><Textarea id="offer-body" v-model="form.body" rows="11" maxlength="4000" fluid /><RecruitAi v-model="form.body" kind="email" about="offer" :application="application.ref" :title="application.opening.title" :keep="[application.candidate.name, office.workspace.name]" /></div>

                    <fieldset class="under">
                        <legend>Under your message</legend>
                        <section>
                            <h3>The terms, as a table</h3>
                            <UiFacts v-if="details.length" :items="details" />
                            <p v-else class="fine">Nothing yet: fill in the offer above.</p>
                            <label v-if="amounts && form.amount !== null" class="tick"><Checkbox v-model="form.salary" binary input-id="offer-salary" /><span>Put the salary in the email</span></label>
                            <p v-if="!amounts" class="fine">The salary is not in it: you do not see offer amounts.</p>
                        </section>
                        <section>
                            <div class="answers">
                                <div class="setting-copy"><label for="offer-answers">Accept and Decline buttons</label><small>The candidate answers from the email, on a page where they confirm. You are told, and the offer shows their answer. Without them, they reply and you note the answer.</small></div>
                                <ToggleSwitch v-model="form.answers" input-id="offer-answers" />
                            </div>
                            <div class="field by"><label for="offer-by">Answer by (optional)</label><DateField v-model="form.answer_by" input-id="offer-by" /><small v-if="late" class="field-error">Choose today or a later day.</small><small v-else-if="form.answers">After that day the buttons stop working.</small></div>
                        </section>
                        <section v-if="amounts">
                            <h3>Offer letter (optional)</h3>
                            <input ref="picker" type="file" class="sr-only" :accept="`${CV_ACCEPT},${HEIC_ACCEPT}`" aria-label="Choose the offer letter" @change="chose">
                            <div class="letter">
                                <Button :label="form.letter || kept ? 'Choose another file' : 'Attach the offer letter'" icon="pi pi-paperclip" type="button" size="small" severity="secondary" @click="picker.click()" />
                                <span v-if="form.letter">{{ form.letter.name }} <button type="button" class="text-link" @click="form.letter = null">Remove</button></span>
                                <label v-else-if="kept" class="tick"><Checkbox v-model="form.attach" binary input-id="offer-attach" /><span>Attach {{ kept.name }}</span></label>
                                <span v-else class="fine">A PDF, a Word file or a picture, up to 10 MB.</span>
                            </div>
                            <p class="fine">It goes out as an attachment and is kept with the offer, for people who see offer amounts only.{{ form.letter && kept ? ` It replaces ${kept.name}.` : '' }}</p>
                        </section>
                    </fieldset>
                </template>
            </template>
            <p v-else class="fine">{{ application.candidate.email ? 'Emails to candidates are turned off, so tell them about the offer yourself.' : 'There is no email for this candidate, so tell them about the offer yourself.' }}</p>

            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" :disabled="busy" @click="visible = false" />
                <Button :label="form.tell ? 'Save and email the offer' : 'Save offer'" :icon="form.tell ? 'pi pi-send' : undefined" type="submit" :loading="busy" :disabled="!ready" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
/* What goes out with the message, in the order the candidate reads it. */
.under {
    min-width: 0;
    margin: 0;
    padding: 0;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

.under legend {
    margin-left: 10px;
    padding: 0 6px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.under > section {
    position: relative;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
    padding: 12px 16px 14px;
}

.under > section + section { border-top: 1px solid var(--line-soft); }
.under h3 { font-size: var(--type-base); }

.answers {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 24px;
}

.by { max-width: 16rem; }

.tick {
    display: flex;
    align-items: center;
    gap: 9px;
    overflow-wrap: anywhere;
}

.letter {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    overflow-wrap: anywhere;
}
</style>
