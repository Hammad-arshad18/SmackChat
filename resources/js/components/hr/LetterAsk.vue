<script setup>
import { ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Asking HR for a letter. */
const visible = defineModel('visible', { type: Boolean, default: false });
defineProps({ templates: { type: Array, required: true } });
const emit = defineEmits(['asked']);
const office = useOfficeStore();
const toast = useToast();
const template = ref(null);
const addressed = ref('');
const purpose = ref('');
const busy = ref(false);

watch(visible, (on) => {
    if (on) [template.value, addressed.value, purpose.value] = [null, '', ''];
});
async function send() {
    busy.value = true;
    try {
        await api.post(`/workspaces/${office.slug}/hr/letters/ask`, { template_id: template.value, addressed_to: addressed.value.trim() || null, purpose: purpose.value.trim() || null });
        toast.add({ severity: 'success', summary: 'Letter', detail: 'HR has your request. You are told when it is ready.', life: 3200 });
        visible.value = false;
        emit('asked');
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Letter', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '30rem' }" class="smack-dialog">
        <template #header><div class="dialog-title"><div><strong>Ask for a letter</strong><small>HR writes and signs it, and you open it here.</small></div></div></template>
        <form class="form-stack" @submit.prevent="send">
            <div class="field"><label id="ask-letter">Which letter</label><Select v-model="template" :options="templates" option-label="name" option-value="id" aria-labelledby="ask-letter" placeholder="Choose a letter" fluid /></div>
            <div class="field"><label for="ask-addressed">Who it is for (optional)</label><InputText id="ask-addressed" v-model="addressed" maxlength="160" placeholder="Such as a bank or an embassy" autocomplete="off" fluid /></div>
            <div class="field"><label for="ask-purpose">What you need it for (optional)</label><Textarea id="ask-purpose" v-model="purpose" rows="2" maxlength="500" auto-resize fluid /></div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" text @click="visible = false" />
                <Button label="Send to HR" type="submit" :loading="busy" :disabled="!template" />
            </div>
        </form>
    </Dialog>
</template>
