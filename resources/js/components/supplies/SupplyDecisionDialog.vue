<script setup>
import { computed, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import SupplyItems from '@/components/supplies/SupplyItems.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import { shortDay } from '@/lib/employees';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Approving a supplies request, which signs it, or declining it. Everything to decide on is in the dialog. */
const request = defineModel('request', { type: Object, default: null });
const emit = defineEmits(['decided']);
const office = useOfficeStore();
const toast = useToast();
const note = ref('');
const busy = ref('');
const who = computed(() => (request.value ? [request.value.number, request.value.department, shortDay(request.value.requested_on)].filter(Boolean).join(', ') : ''));

watch(request, (row) => {
    if (row) note.value = '';
});

async function decide(approve) {
    const row = request.value;
    busy.value = approve ? 'yes' : 'no';
    let answer = null;
    try {
        answer = (await api.post(`/workspaces/${office.slug}/supplies/${row.ref}/decide`, { approve, note: note.value.trim() || null })).data.request;
        toast.add({ severity: 'success', summary: row.number, detail: approve ? 'Approved and signed.' : 'Declined.', life: 2800 });
        request.value = null;
    } catch (error) {
        toast.add({ severity: 'error', summary: row.number, detail: errorText(error), life: 5000 });
        // Decided or cancelled meanwhile.
        if ([403, 409].includes(error.response?.status)) request.value = null;
    } finally {
        busy.value = '';
        emit('decided', answer);
    }
}
</script>

<template>
    <Dialog :visible="!!request" modal :style="{ width: '32rem' }" class="smack-dialog" @update:visible="request = null">
        <template #header><div class="dialog-title"><div><strong>Supplies for {{ request?.requested_by }}</strong><small>{{ who }}</small></div></div></template>
        <form v-if="request" class="form-stack" @submit.prevent="decide(true)">
            <SupplyItems :items="request.items" />
            <div class="field"><label for="supply-note">Note (optional)</label><Textarea id="supply-note" v-model="note" rows="2" maxlength="500" auto-resize fluid /><p class="fine">Shown on the request and printed on the form.</p></div>
            <UiNotice icon="pi pi-verified">Approving puts your name, the date and time, and a verification code on the form as your digital signature.</UiNotice>
            <div class="dialog-actions">
                <Button label="Decline" type="button" severity="secondary" :loading="busy === 'no'" :disabled="!!busy" @click="decide(false)" />
                <Button label="Approve and sign" icon="pi pi-check" type="submit" :loading="busy === 'yes'" :disabled="!!busy" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
/* The lines reach the edges of the dialog. */
.form-stack > :deep(.plain-table) {
    width: calc(100% + 40px);
    margin: 0 -20px;
}

.form-stack > :deep(.plain-table :is(th, td):first-child) { padding-left: 20px; }
.form-stack > :deep(.plain-table :is(th, td):last-child) { padding-right: 20px; }
</style>
