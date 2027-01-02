<script setup>
import { ref, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import { categoryLabel, documentPreview } from '@/lib/documents';
import { shortDay } from '@/lib/employees';
import { sizeLabel } from '@/lib/files';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

/** A document someone added, for whoever approves them: look at it, then it stays in the record or is deleted. */
const emit = defineEmits(['decided']);
const request = defineModel('request', { type: Object, default: null });

const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const problem = ref('');
const busy = ref('');
const base = () => `/workspaces/${office.slug}/employees/${request.value.user.id}`;

watch(request, () => { problem.value = ''; });

const open = () => ui.openMediaPreview({ items: [documentPreview(base(), request.value)], index: 0 });

async function decide(approve) {
    const item = request.value;
    busy.value = approve ? 'approve' : 'decline';
    problem.value = '';
    try {
        await api.post(`${base()}/documents/${item.id}/decide`, { approve });
        toast.add({ severity: 'success', summary: item.name, detail: approve ? `Approved. It is in ${item.user.name}'s record.` : 'Declined, and the file is deleted.', life: 2800 });
        request.value = null;
    } catch (error) {
        if (error.response?.status === 409) {
            // Decided by someone else, or taken back: the fresh list no longer has it.
            toast.add({ severity: 'error', summary: 'Document', detail: errorText(error), life: 5000 });
            request.value = null;
        } else {
            problem.value = errorText(error);
        }
    } finally {
        busy.value = '';
        emit('decided');
    }
}

function decline() {
    confirm.require({
        header: `Decline ${request.value.name}?`,
        message: 'The file is deleted and cannot be brought back. Whoever added it is told that it was declined.',
        rejectProps: { label: 'Keep it waiting', severity: 'secondary' },
        acceptProps: { label: 'Decline and delete', severity: 'danger' },
        accept: () => decide(false),
    });
}
</script>

<template>
    <Dialog :visible="!!request" modal :closable="!busy" :close-on-escape="!busy" :style="{ width: '29rem' }" class="smack-dialog" header="Document to approve" @update:visible="request = null">
        <template v-if="request">
            <div class="record-head"><PersonAvatar :person="request.user" size="large" /><div><h2>{{ request.user.name }}</h2><p>{{ request.name }}</p></div></div>
            <UiFacts :items="[
                { label: 'Kind', value: categoryLabel(request.category) },
                { label: 'File', value: `${request.extension.toUpperCase()}, ${sizeLabel(request.size)}` },
                { label: 'Added by', value: request.uploaded_by || 'Someone who left' },
                { label: 'Added', value: shortDay(request.uploaded_at.slice(0, 10)) },
                { label: 'Expires', value: request.expires_on ? shortDay(request.expires_on) : 'No date' },
            ]" />
            <Button label="Open the document" icon="pi pi-eye" severity="secondary" fluid class="open" :aria-label="`Open ${request.name}`" @click="open" />
            <p class="fine">Open it to check that it is what it says. Approved, it stays in the record for the people who handle documents. Declined, it is deleted.</p>
            <UiNotice v-if="problem" tone="danger" role="alert" class="problem">{{ problem }}</UiNotice>
        </template>
        <template #footer>
            <Button label="Decline" type="button" severity="secondary" :loading="busy === 'decline'" :disabled="!!busy" @click="decline" />
            <Button label="Approve" :loading="busy === 'approve'" :disabled="!!busy" @click="decide(true)" />
        </template>
    </Dialog>
</template>

<style scoped>
.record-head { margin-bottom: 8px; }
.record-head p { overflow-wrap: anywhere; }
.open { margin: 8px 0 12px; }
.problem { margin-top: 12px; }
</style>
