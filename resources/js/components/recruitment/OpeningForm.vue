<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { EMPLOYMENT_TYPES } from '@/lib/employees';
import RecruitAi from '@/components/recruitment/RecruitAi.vue';
import { useRecruitmentOptions } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** A new job opening, or with `opening` the details of one that is there. */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ opening: { type: Object, default: null } });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const toast = useToast();
const { options, loadOptions } = useRecruitmentOptions(office);
const busy = ref('');
const form = reactive({ title: '', department: '', office_id: null, employment_type: null, positions: 1, description: '', requirements: '' });
const offices = computed(() => options.value?.offices ?? []);

watch(visible, (on) => {
    if (!on) return;
    loadOptions();
    const from = props.opening;
    Object.assign(form, {
        title: from?.title ?? '', department: from?.department ?? '', office_id: from?.office?.id ?? null, employment_type: from?.employment_type ?? null,
        positions: from?.positions ?? 1, description: from?.description ?? '', requirements: from?.requirements ?? '',
    });
});
async function save(status) {
    busy.value = status || 'save';
    const body = {
        title: form.title.trim(), department: form.department.trim() || null, office_id: form.office_id, employment_type: form.employment_type,
        positions: form.positions || 1, description: form.description.trim() || null, requirements: form.requirements.trim() || null,
    };
    const base = `/workspaces/${office.slug}/recruitment/openings`;
    try {
        const { data } = props.opening ? await api.put(`${base}/${props.opening.ref}`, body) : await api.post(base, { ...body, status });
        toast.add({ severity: 'success', summary: data.opening.title, detail: props.opening ? 'Saved.' : status === 'open' ? 'The opening is open.' : 'Saved as a draft.', life: 2400 });
        visible.value = false;
        emit('saved', data.opening, data.applications);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Job opening', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '40rem' }" class="smack-dialog">
        <template #header><div class="dialog-title"><div><strong>{{ opening ? opening.title : 'New job opening' }}</strong><small>Only people who recruit see it. Nothing is published anywhere.</small></div></div></template>
        <form class="form-stack" @submit.prevent="save(opening ? '' : 'open')">
            <div class="field"><label for="opening-title">Job title</label><InputText id="opening-title" v-model="form.title" maxlength="120" autocomplete="off" fluid /></div>
            <div class="form-grid two">
                <div class="field"><label for="opening-department">Department (optional)</label><InputText id="opening-department" v-model="form.department" maxlength="80" list="opening-departments" autocomplete="off" fluid /><datalist id="opening-departments"><option v-for="name in options?.departments ?? []" :key="name" :value="name" /></datalist></div>
                <div class="field"><label id="opening-type">Employment type (optional)</label><Select v-model="form.employment_type" :options="EMPLOYMENT_TYPES" option-label="label" option-value="value" show-clear aria-labelledby="opening-type" fluid /></div>
                <div v-if="offices.length > 1" class="field"><label id="opening-office">Office (optional)</label><Select v-model="form.office_id" :options="offices" option-label="name" option-value="id" show-clear aria-labelledby="opening-office" fluid /></div>
                <div class="field"><label for="opening-positions">Positions</label><InputNumber v-model="form.positions" input-id="opening-positions" :min="1" :max="500" :use-grouping="false" fluid @input="({ value }) => { form.positions = value; }" /></div>
            </div>
            <div class="field"><label for="opening-description">What the job is (optional)</label><Textarea id="opening-description" v-model="form.description" rows="4" maxlength="6000" auto-resize fluid /><RecruitAi v-model="form.description" kind="description" :title="form.title" :department="form.department" :employment-type="form.employment_type" :other="form.requirements" /></div>
            <div class="field"><label for="opening-requirements">What it asks for (optional)</label><Textarea id="opening-requirements" v-model="form.requirements" rows="4" maxlength="6000" auto-resize fluid /><p class="fine">Skills, experience and languages. When {{ ASSISTANT }} reads a CV, it reads it against this.</p><RecruitAi v-model="form.requirements" kind="requirements" :title="form.title" :department="form.department" :employment-type="form.employment_type" :other="form.description" /></div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" text @click="visible = false" />
                <Button v-if="!opening" label="Save as draft" type="button" severity="secondary" outlined :loading="busy === 'draft'" :disabled="!form.title.trim()" @click="save('draft')" />
                <Button :label="opening ? 'Save' : 'Open it'" type="submit" :loading="busy === 'open' || busy === 'save'" :disabled="!form.title.trim()" />
            </div>
        </form>
    </Dialog>
</template>
