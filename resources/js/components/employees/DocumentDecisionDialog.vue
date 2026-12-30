<script setup>
import { ref, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { categoryLabel, documentPreview, isPicture } from '@/lib/documents';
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
        rejectProps: { label: 'Keep it waiting', severity: 'secondary', text: true },
        acceptProps: { label: 'Decline and delete', severity: 'danger' },
        accept: () => decide(false),
    });
}
</script>

<template>
    <Dialog :visible="!!request" modal :closable="!busy" :close-on-escape="!busy" :style="{ width: '31rem' }" class="smack-dialog" @update:visible="request = null">
        <template #header>
            <div class="dialog-title">
                <PersonAvatar :person="request?.user" />
                <div><strong>{{ request?.user.name }}</strong><small>Document to approve</small></div>
            </div>
        </template>
        <div v-if="request" class="form-stack">
            <div class="document-review">
                <span class="stat-icon blue"><i :class="isPicture(request.extension) ? 'pi pi-image' : 'pi pi-file'" aria-hidden="true" /></span>
                <div class="setting-copy">
                    <strong>{{ request.name }}</strong>
                    <small>{{ categoryLabel(request.category) }} · {{ request.extension.toUpperCase() }}, {{ sizeLabel(request.size) }}</small>
                </div>
                <Button label="Open" icon="pi pi-eye" size="small" severity="secondary" outlined :aria-label="`Open ${request.name}`" @click="open" />
            </div>
            <div class="shift-detail-stats leave-facts">
                <div><span>Added by</span><strong>{{ request.uploaded_by || 'Someone who left' }}</strong></div>
                <div><span>Added</span><strong>{{ shortDay(request.uploaded_at.slice(0, 10)) }}</strong></div>
                <div><span>Expires</span><strong>{{ request.expires_on ? shortDay(request.expires_on) : 'No date' }}</strong></div>
            </div>
            <p class="fine">Open it to check that it is what it says. Approved, it stays in the record for the people who handle documents. Declined, it is deleted.</p>
            <Message v-if="problem" severity="error" :closable="false">{{ problem }}</Message>
            <div class="dialog-actions">
                <Button label="Decline" type="button" severity="danger" text :loading="busy === 'decline'" :disabled="!!busy" @click="decline" />
                <Button label="Approve" icon="pi pi-check" :loading="busy === 'approve'" :disabled="!!busy" @click="decide(true)" />
            </div>
        </div>
    </Dialog>
</template>
