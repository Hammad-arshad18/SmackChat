<script setup>
import { reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { RATINGS } from '@/lib/recruitment';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** What an interviewer thought of a candidate. `interview` is the one it is about, or null while closed. */
const interview = defineModel('interview', { type: Object, default: null });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const toast = useToast();
const busy = ref(false);
const form = reactive({ rating: null, feedback: '' });

watch(interview, (row) => {
    if (!row) return;
    form.rating = row.mine?.rating ?? null;
    form.feedback = row.mine?.feedback ?? '';
});
async function save() {
    busy.value = true;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/recruitment/interviews/${interview.value.ref}/feedback`, { rating: form.rating, feedback: form.feedback.trim() });
        toast.add({ severity: 'success', summary: interview.value.candidate.name, detail: 'Your feedback is saved.', life: 2400 });
        interview.value = null;
        // The count in the menu.
        office.refreshMembers().catch(() => {});
        emit('saved', data.interview);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Feedback', detail: errorText(error), life: 5000 });
        emit('saved', null);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog :visible="Boolean(interview)" modal :style="{ width: '34rem' }" class="smack-dialog" @update:visible="(on) => { if (!on) interview = null; }">
        <template #header><div class="dialog-title"><div><strong>{{ interview?.candidate.name }}</strong><small>What you thought, for {{ interview?.opening.title }}</small></div></div></template>
        <form v-if="interview" class="form-stack" @submit.prevent="save">
            <div class="field"><label id="feedback-rating">Would you hire them?</label><SelectButton v-model="form.rating" :options="RATINGS" option-label="label" option-value="value" class="payroll-tabs recruit-rating" aria-labelledby="feedback-rating" /></div>
            <div class="field"><label for="feedback-text">Why</label><Textarea id="feedback-text" v-model="form.feedback" rows="6" maxlength="4000" auto-resize fluid /><p class="fine">Say what you saw of their work and skills. The recruiters read it, and the other interviewers once they gave their own. The candidate never does, also not once they work here.</p></div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" text @click="interview = null" />
                <Button :label="interview.mine?.given ? 'Save' : 'Give feedback'" type="submit" :loading="busy" :disabled="!form.rating || !form.feedback.trim()" />
            </div>
        </form>
    </Dialog>
</template>
