<script setup>
/** Asks before the model of the on-device AI is downloaded, once. The page says what happens after. */
import { ai } from '@/ai';

defineProps({
    busy: { type: Boolean, default: false },
});
const visible = defineModel('visible', { type: Boolean, default: false });
defineEmits(['confirm', 'cancel']);
</script>

<template>
    <Dialog v-model:visible="visible" modal header="Download offline AI" :style="{ width: '28rem' }" class="smack-dialog">
        <div class="form-stack">
            <p>
                The model ({{ ai.modelSizeHint }}) is downloaded once. After that this device can rewrite, draft and
                summarize messages by itself, without sending them anywhere. If the full model cannot run here, a
                smaller one is used.
            </p>
            <div v-if="ai.modelState === 'downloading'" class="ai-download-row">
                <span>{{ ai.downloadLabel }}</span>
                <ProgressBar :value="ai.downloadPercent" :show-value="false" class="ai-download-bar" />
            </div>
            <div class="dialog-actions">
                <Button label="Not now" severity="secondary" :disabled="busy" @click="$emit('cancel')" />
                <Button label="Download" :loading="busy" :disabled="ai.modelState === 'downloading'" @click="$emit('confirm')" />
            </div>
        </div>
    </Dialog>
</template>
