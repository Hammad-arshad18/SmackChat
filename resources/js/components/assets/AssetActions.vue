<script setup>
/** What can be done with an asset, with the dialogs it takes: giving it, taking it back, a gate pass, a problem, its details and its end. */
import { computed, reactive, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api from '@/api';
import AssetForm from '@/components/assets/AssetForm.vue';
import GatePassForm from '@/components/assets/GatePassForm.vue';
import ReportProblem from '@/components/assets/ReportProblem.vue';
import UiActions from '@/components/ui/UiActions.vue';
import { RETIRED_REASONS } from '@/lib/assets';
import { useChange } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

const props = defineProps({ asset: { type: Object, required: true }, beside: { type: Boolean, default: false } });
/** `changed` has the asset as it is now, or nothing when it has to be looked up again. */
const emit = defineEmits(['changed', 'deleted']);
const office = useOfficeStore();
const confirm = useConfirm();
const { busy, send } = useChange(() => props.asset.name, (data) => emit('changed', data?.asset ?? null));
const base = computed(() => `/workspaces/${office.slug}/assets/${props.asset.ref}`);
const editing = ref(false);
const sending = ref(false);
const reporting = ref(null);
const offices = ref([]);
const people = computed(() => office.members.filter((member) => member.id !== props.asset.holder?.id).map((member) => ({ value: member.id, label: member.name })));

/** The small dialogs: they differ in a field or two. */
const STEPS = {
    give: { title: 'Who gets it?', path: 'give', button: 'Give', done: 'The handover is saved.' },
    back: { title: 'Take it back', path: 'take-back', button: 'Take back', done: 'It is in stock.' },
    retire: { title: 'Retire this asset', path: 'retire', button: 'Retire', done: 'It is retired.' },
    solve: { title: 'The problem is solved', path: 'problem', button: 'Solved', done: 'The problem is closed.' },
};
const step = ref('');
const form = reactive({ user_id: null, office_id: null, on: '', reason: 'scrapped', note: '' });
async function begin(name) {
    Object.assign(form, { user_id: null, office_id: props.asset.office_id, on: isoDateInZone(office.workspace.timezone), reason: 'scrapped', note: '' });
    step.value = name;
    if (name === 'back' && !offices.value.length) {
        // One office is no choice, and neither is a list that did not load.
        offices.value = (await api.get(`/workspaces/${office.slug}/assets/options`).catch(() => null))?.data.offices || [];
    }
}
async function finish() {
    const { path, done } = STEPS[step.value];
    const body = { on: form.on, note: form.note.trim() || null, user_id: form.user_id, office_id: form.office_id, reason: form.reason };
    if (await send('step', () => (step.value === 'solve' ? api.delete(`${base.value}/${path}`, { data: body }) : api.post(`${base.value}/${path}`, body)), done)) step.value = '';
}
function remove() {
    confirm.require({
        header: `Delete ${props.asset.name}?`,
        message: 'It was never used, so it is deleted with its files and cannot be brought back.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => deleting.send('delete', () => api.delete(base.value)),
    });
}
const deleting = useChange(() => props.asset.name, (data) => (data ? emit('deleted') : emit('changed', null)));

const actions = computed(() => {
    const { asset } = props;
    const can = (part) => office.can(`assets.${part}`);
    const here = ['stock', 'in_use'].includes(asset.status);

    return [
        here && can('assign') && { key: 'give', label: asset.holder ? 'Give to someone else' : 'Give to someone', icon: 'pi pi-user', main: true, run: () => begin('give') },
        here && can('assign') && asset.holder && { key: 'back', label: 'Take back', icon: 'pi pi-replay', run: () => begin('back') },
        here && can('passes') && { key: 'pass', label: 'Gate pass', icon: 'pi pi-sign-out', run: () => { sending.value = true; } },
        can('manage') && asset.status === 'retired' && { key: 'restore', label: 'Put back in stock', icon: 'pi pi-undo', run: () => send('restore', () => api.post(`${base.value}/restore`), 'It is in stock.') },
        can('manage') && { key: 'edit', label: 'Edit details', icon: 'pi pi-pencil', run: () => { editing.value = true; } },
        here && can('manage') && !asset.problem && { key: 'report', label: 'Report a problem', icon: 'pi pi-exclamation-triangle', run: () => { reporting.value = asset; } },
        here && can('manage') && { key: 'retire', label: 'Retire', icon: 'pi pi-ban', run: () => begin('retire') },
        can('manage') && asset.can_delete && { key: 'delete', label: 'Delete', icon: 'pi pi-trash', danger: true, run: remove },
    ].filter(Boolean);
});
/** For a button elsewhere on the page: the action when it can be done now, or nothing. */
const offer = (key) => actions.value.find((action) => action.key === key);
defineExpose({ begin, offer });
</script>

<template>
    <UiActions :actions="actions" :of="asset.name" :busy="busy || deleting.busy.value" :beside="beside" />

    <AssetForm v-model:visible="editing" :asset="asset" @saved="(saved) => emit('changed', saved)" />
    <GatePassForm v-model:visible="sending" :asset="asset" />
    <ReportProblem v-model:asset="reporting" @reported="emit('changed', null)" />
    <Dialog :visible="!!step" modal :style="{ width: '28rem' }" class="smack-dialog" :header="STEPS[step]?.title" @update:visible="step = ''">
        <form v-if="step" class="form-stack" @submit.prevent="finish">
            <div v-if="step === 'give'" class="field"><label id="step-person">Person</label><Select v-model="form.user_id" :options="people" option-label="label" option-value="value" filter placeholder="Choose someone" aria-labelledby="step-person" fluid /></div>
            <div v-if="step === 'back' && offices.length > 1" class="field"><label id="step-office">Kept at</label><Select v-model="form.office_id" :options="offices" option-label="name" option-value="id" aria-labelledby="step-office" fluid /></div>
            <div v-if="step === 'retire'" class="field"><span id="step-reason" class="form-label">Why?</span><UiSegment v-model="form.reason" :options="RETIRED_REASONS" aria-labelledby="step-reason" /></div>
            <div v-if="step !== 'solve'" class="field"><label for="step-date">Date</label><DateField v-model="form.on" input-id="step-date" required /></div>
            <div class="field"><label for="step-note">Note (optional)</label><InputText id="step-note" v-model="form.note" maxlength="500" :placeholder="step === 'give' ? 'With charger and bag' : ''" autocomplete="off" fluid /></div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="step = ''" />
                <Button :label="STEPS[step].button" type="submit" :loading="busy === 'step'" :disabled="(step === 'give' && !form.user_id) || (step !== 'solve' && !form.on)" />
            </div>
        </form>
    </Dialog>
</template>
