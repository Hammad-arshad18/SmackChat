<script setup>
import { reactive, ref, watch } from 'vue';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { daysLabel, leaveDates } from '@/lib/leave';
import { useOfficeStore } from '@/stores/office';

const emit = defineEmits(['decided']);
const request = defineModel('request', { type: Object, default: null });

const office = useOfficeStore();
const toast = useToast();
const form = reactive({ paid: true, payOver: false, note: '' });
const problem = ref('');
const busy = ref('');

const payOptions = [{ label: 'Paid', value: true }, { label: 'Unpaid', value: false }];

watch(request, (next) => {
    if (!next) return;
    // Half a day starts on what the quota says; days past the quota start as unpaid.
    Object.assign(form, { paid: !next.over_days, payOver: false, note: '' });
    problem.value = '';
});

async function decide(approve) {
    busy.value = approve ? 'approve' : 'decline';
    problem.value = '';
    try {
        await api.post(`/workspaces/${office.slug}/leave/requests/${request.value.id}/decide`, {
            approve,
            note: form.note.trim() || null,
            ...(approve ? {
                over_days: request.value.over_days,
                ...(request.value.half ? { paid: form.paid } : { pay_over_quota: form.payOver }),
            } : {}),
        });
        toast.add({ severity: 'success', summary: 'Leave', detail: `${request.value.user.name}'s request is ${approve ? 'approved' : 'declined'}.`, life: 2800 });
        request.value = null;
    } catch (error) {
        if (error.response?.status === 409) {
            // Settled by someone else, or the balance moved: the fresh list has the right numbers.
            toast.add({ severity: 'error', summary: 'Leave', detail: errorText(error), life: 5000 });
            request.value = null;
        } else {
            problem.value = errorText(error);
        }
    } finally {
        busy.value = '';
        emit('decided');
    }
}
</script>

<template>
    <Dialog :visible="!!request" modal :style="{ width: '31rem' }" class="smack-dialog" @update:visible="request = null">
        <template #header>
            <div class="dialog-title">
                <PersonAvatar :person="request?.user" />
                <div><strong>{{ request?.user.name }}</strong><small>{{ request?.type }}</small></div>
            </div>
        </template>
        <form v-if="request" class="form-stack" @submit.prevent="decide(true)">
            <div class="shift-detail-stats leave-facts">
                <div><span>Dates</span><strong>{{ leaveDates(request.start_date, request.end_date, request.half) }}</strong></div>
                <div><span>Asks for</span><strong>{{ daysLabel(request.days) }}</strong></div>
                <div><span>Has left</span><strong>{{ request.available_days === null ? 'No limit' : daysLabel(request.available_days) }}</strong></div>
            </div>
            <blockquote v-if="request.reason" class="leave-reason">{{ request.reason }}</blockquote>
            <Message v-if="request.worked_days" severity="warn" :closable="false">
                They have worked on {{ daysLabel(request.worked_days) }} of this. Those hours become overtime.
            </Message>

            <div v-if="request.half" class="setting leave-pay">
                <div class="setting-copy">
                    <strong id="leave-half-pay">Half a day</strong>
                    <small>{{ request.over_days ? 'Their quota is used up. Paying puts them over it.' : 'Paid takes half a day from the quota. Unpaid takes nothing.' }}</small>
                </div>
                <SelectButton v-model="form.paid" :options="payOptions" option-label="label" option-value="value" :allow-empty="false" aria-labelledby="leave-half-pay" />
            </div>
            <div v-else-if="request.over_days" class="setting leave-pay">
                <div class="setting-copy">
                    <strong id="leave-over-pay">{{ daysLabel(request.over_days) }} over the quota</strong>
                    <small>{{ request.covered_days ? `The first ${daysLabel(request.covered_days)} are paid from the quota.` : 'Nothing is left in the quota.' }}</small>
                </div>
                <SelectButton v-model="form.payOver" :options="payOptions" option-label="label" option-value="value" :allow-empty="false" aria-labelledby="leave-over-pay" />
            </div>

            <div class="field">
                <label for="leave-note">Note to {{ request.user.name }} (optional)</label>
                <Textarea id="leave-note" v-model="form.note" rows="2" maxlength="500" auto-resize fluid />
            </div>
            <Message v-if="problem" severity="error" :closable="false">{{ problem }}</Message>
            <div class="dialog-actions">
                <Button label="Decline" type="button" severity="danger" text :loading="busy === 'decline'" :disabled="!!busy" @click="decide(false)" />
                <Button type="submit" label="Approve" icon="pi pi-check" :loading="busy === 'approve'" :disabled="!!busy || !request.days" />
            </div>
        </form>
    </Dialog>
</template>
