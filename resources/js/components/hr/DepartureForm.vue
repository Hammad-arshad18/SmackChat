<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { REASONS } from '@/lib/hr';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Someone leaves: who, why and when. With `departure` it changes the dates of one that is there. */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ departure: { type: Object, default: null }, former: { type: Array, default: () => [] }, person: { type: Object, default: null } });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const busy = ref(false);
const FIELDS = ['reason', 'notice_on', 'last_day', 'ended_on', 'visa_cancelled_on', 'note'];
const form = reactive({ user_id: null, reason: null, notice_on: '', last_day: '', ended_on: '', visa_cancelled_on: '', note: '' });
const people = computed(() => [
    ...office.members.filter((member) => member.role !== 'owner' && member.id !== auth.user?.id).map((member) => ({ value: member.id, label: member.name })),
    ...props.former.map((row) => ({ value: row.user.id, label: `${row.user.name} (left)` })),
]);
const chosen = computed(() => props.departure?.user || props.person);

watch(visible, (on) => {
    if (!on) return;
    form.user_id = chosen.value?.id ?? null;
    FIELDS.forEach((key) => { form[key] = props.departure?.[key] ?? (key === 'reason' ? null : ''); });
});
async function save() {
    busy.value = true;
    const body = Object.fromEntries(FIELDS.map((key) => [key, (typeof form[key] === 'string' ? form[key].trim() : form[key]) || null]));
    const base = `/workspaces/${office.slug}/hr/departures`;
    try {
        const { data } = props.departure ? await api.put(`${base}/${props.departure.ref}`, body) : await api.post(base, { ...body, user_id: form.user_id });
        toast.add({ severity: 'success', summary: data.departure.user.name, detail: 'Saved.', life: 2200 });
        visible.value = false;
        emit('saved', data.departure);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Leaving', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '34rem' }" class="smack-dialog">
        <template #header><div class="dialog-title"><div><strong>{{ chosen ? `${chosen.name} leaves` : 'Someone leaves' }}</strong><small>{{ departure ? 'Dates and reason' : 'They keep their access until you remove them under People.' }}</small></div></div></template>
        <form class="form-stack" @submit.prevent="save">
            <div v-if="!chosen" class="field"><label id="departure-person">Who leaves</label><Select v-model="form.user_id" :options="people" option-label="label" option-value="value" filter aria-labelledby="departure-person" placeholder="Choose a person" fluid /></div>
            <div class="form-grid two">
                <div class="field"><label id="departure-reason">Reason</label><Select v-model="form.reason" :options="REASONS" option-label="label" option-value="value" aria-labelledby="departure-reason" placeholder="Choose a reason" fluid /></div>
                <div class="field"><label for="departure-last">Last working day</label><DateField v-model="form.last_day" input-id="departure-last" /></div>
                <div class="field"><label for="departure-notice">Notice given on (optional)</label><DateField v-model="form.notice_on" input-id="departure-notice" /></div>
                <div class="field"><label for="departure-ended">Employment ends (optional)</label><DateField v-model="form.ended_on" input-id="departure-ended" /></div>
                <div class="field"><label for="departure-visa">Visa cancelled on (optional)</label><DateField v-model="form.visa_cancelled_on" input-id="departure-visa" /></div>
            </div>
            <div class="field"><label for="departure-note">Note (optional)</label><Textarea id="departure-note" v-model="form.note" rows="2" maxlength="2000" auto-resize fluid /><small>Only people who manage leavers see it.</small></div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="visible = false" />
                <Button :label="departure ? 'Save' : 'Start'" type="submit" :loading="busy" :disabled="!form.reason || !form.last_day || (!departure && !form.user_id)" />
            </div>
        </form>
    </Dialog>
</template>
