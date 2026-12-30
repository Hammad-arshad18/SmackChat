<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { rejectionMail } from '@/lib/recruitment';
import RecruitAi from '@/components/recruitment/RecruitAi.vue';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** The company does not go on with a candidate, or the candidate withdrew. An email goes out only when the recruiter leaves it on. */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ application: { type: Object, required: true } });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const busy = ref(false);
const kinds = [{ value: 'rejected', label: 'We decided against' }, { value: 'withdrawn', label: 'They withdrew' }];
const form = reactive({ stage: 'rejected', reason: '', tell: false, subject: '', body: '' });
const mails = computed(() => props.application.can.email && form.stage === 'rejected');

watch(visible, (on) => {
    if (!on) return;
    const mail = rejectionMail({ candidate: props.application.candidate.name, opening: props.application.opening.title, company: office.workspace.name, sender: auth.user?.name ?? '' });
    Object.assign(form, { stage: 'rejected', reason: '', tell: props.application.can.email, subject: mail.subject, body: mail.body });
});
async function save() {
    busy.value = true;
    const tells = mails.value && form.tell;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/recruitment/applications/${props.application.ref}/end`, {
            stage: form.stage, reason: form.reason.trim() || null, ...(tells ? { email: { subject: form.subject.trim(), body: form.body.trim() } } : {}),
        });
        toast.add({ severity: 'success', summary: props.application.candidate.name, detail: tells ? 'Saved, and they were emailed.' : 'Saved.', life: 2600 });
        visible.value = false;
        emit('saved', data.application);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Candidate', detail: errorText(error), life: 5000 });
        emit('saved', null);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '36rem' }" class="smack-dialog">
        <template #header><div class="dialog-title"><div><strong>Reject or withdraw</strong><small>{{ application.candidate.name }} · {{ application.opening.title }}</small></div></div></template>
        <form class="form-stack" @submit.prevent="save">
            <SelectButton v-model="form.stage" :options="kinds" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="What happened" />
            <div class="field"><label for="end-reason">Reason (optional)</label><Textarea id="end-reason" v-model="form.reason" rows="2" maxlength="500" auto-resize fluid /><p class="fine">For the recruiters only. They stay in the pool and can be considered for another opening.</p></div>
            <template v-if="mails">
                <div class="setting recruit-tell">
                    <div class="setting-copy"><label for="end-tell">Email {{ application.candidate.name }}</label><small>To {{ application.candidate.email }}. A reply comes to you.</small></div>
                    <div class="setting-control"><ToggleSwitch v-model="form.tell" input-id="end-tell" /></div>
                </div>
                <template v-if="form.tell">
                    <div class="field"><label for="end-subject">Subject</label><InputText id="end-subject" v-model="form.subject" maxlength="160" fluid /></div>
                    <div class="field"><label for="end-body">Message</label><Textarea id="end-body" v-model="form.body" rows="9" maxlength="4000" fluid /><RecruitAi v-model="form.body" kind="email" about="rejection" :application="application.ref" :title="application.opening.title" :keep="[application.candidate.name, office.workspace.name]" /></div>
                </template>
            </template>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" text @click="visible = false" />
                <Button :label="form.stage === 'rejected' ? 'Reject' : 'Mark as withdrawn'" type="submit" severity="danger" :loading="busy" :disabled="mails && form.tell && (!form.subject.trim() || !form.body.trim())" />
            </div>
        </form>
    </Dialog>
</template>
