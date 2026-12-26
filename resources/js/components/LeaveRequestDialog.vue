<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { DAY_PARTS, daysLabel, leftLabel } from '@/lib/leave';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({
    types: { type: Array, required: true },
    approver: { type: Object, default: null },
    /** This person's own, as the Leave page has them. */
    balances: { type: Array, default: () => [] },
});
const emit = defineEmits(['sent']);
const visible = defineModel('visible', { type: Boolean, default: false });

const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const form = reactive({ type: null, start: '', end: '', half: null, reason: '' });
const quote = ref(null);
/** Before this request. Null is no limit. */
const left = ref(null);
const problem = ref('');
const busy = ref(false);
let asked = 0;

const balance = computed(() => props.balances.find((row) => row.type_id === form.type));
const oneDay = computed(() => form.start && form.start === form.end);
const ready = computed(() => form.type && form.start && form.end);
const body = computed(() => ({
    leave_type_id: form.type,
    start_date: form.start,
    end_date: form.end,
    half: oneDay.value ? form.half : null,
}));

watch(visible, (open) => {
    if (!open) return;
    Object.assign(form, { type: props.types[0]?.id ?? null, start: '', end: '', half: null, reason: '' });
    quote.value = null;
    problem.value = '';
});
// Most leave is one day, and an end before the start is never meant.
watch(() => form.start, (start) => {
    if (start && (!form.end || form.end < start)) form.end = start;
});
watch(body, async (next) => {
    asked += 1;
    const mine = asked;
    quote.value = null;
    problem.value = '';
    if (!visible.value || !ready.value) return;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/leave/preview`, next);
        if (mine !== asked) return;
        quote.value = data.quote;
        left.value = data.available_days;
    } catch (error) {
        if (mine === asked) problem.value = errorText(error);
    }
});

async function send() {
    busy.value = true;
    try {
        await api.post(`/workspaces/${office.slug}/leave/requests`, { ...body.value, reason: form.reason.trim() || null });
        visible.value = false;
        toast.add({ severity: 'success', summary: 'Leave', detail: props.approver?.id === auth.user.id ? 'Your request is waiting for your own approval.' : `Your request went to ${props.approver?.name || 'the owner'}.`, life: 3200 });
        emit('sent');
    } catch (error) {
        problem.value = errorText(error);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '30rem' }" class="smack-dialog">
        <template #header>
            <div class="dialog-title">
                <span class="dialog-icon"><i class="pi pi-calendar-minus" /></span>
                <div><strong>Ask for leave</strong><small v-if="approver">{{ approver.name }} decides</small></div>
            </div>
        </template>
        <form class="form-stack" @submit.prevent="send">
            <div class="field">
                <label for="leave-type">Type</label>
                <Select v-model="form.type" input-id="leave-type" :options="types" option-label="name" option-value="id" fluid aria-describedby="leave-left" />
                <p v-if="balance" id="leave-left" class="fine">{{ leftLabel(balance) }}</p>
            </div>
            <div class="form-grid two">
                <div class="field"><label for="leave-start">First day</label><DateField v-model="form.start" input-id="leave-start" required /></div>
                <div class="field"><label for="leave-end">Last day</label><DateField v-model="form.end" input-id="leave-end" required /></div>
            </div>
            <div v-if="oneDay" class="field">
                <span id="leave-part" class="form-label">How much of the day</span>
                <SelectButton v-model="form.half" :options="DAY_PARTS" option-label="label" option-value="value" :allow-empty="false" aria-labelledby="leave-part" />
            </div>
            <div class="field">
                <label for="leave-reason">Reason (optional)</label>
                <Textarea id="leave-reason" v-model="form.reason" rows="3" maxlength="1000" auto-resize fluid />
                <p class="fine">Only your approver, the owner and admins can read this.</p>
            </div>

            <div aria-live="polite">
                <Message v-if="problem" severity="error" :closable="false">{{ problem }}</Message>
                <Message v-else-if="quote && !quote.days" severity="warn" :closable="false">There is no working day in those dates.</Message>
                <Message v-else-if="quote?.over_days" severity="warn" :closable="false">
                    <template v-if="quote.covered_days">This is {{ daysLabel(quote.days) }}, and you have {{ daysLabel(quote.covered_days) }} left. The rest is unpaid unless your approver decides otherwise.</template>
                    <template v-else>This is {{ daysLabel(quote.days) }}, and you have no paid days left. It is unpaid unless your approver decides otherwise.</template>
                </Message>
                <Message v-else-if="quote" severity="info" :closable="false">
                    This is {{ daysLabel(quote.days) }}<template v-if="left !== null">. You will have {{ daysLabel(left - quote.days) }} left</template>.<template v-if="oneDay && form.half"> Your approver decides whether half a day is paid.</template>
                </Message>
            </div>

            <div class="dialog-actions">
                <Button label="Cancel" text severity="secondary" type="button" @click="visible = false" />
                <Button type="submit" label="Send request" :disabled="!quote?.days" :loading="busy" />
            </div>
        </form>
    </Dialog>
</template>
