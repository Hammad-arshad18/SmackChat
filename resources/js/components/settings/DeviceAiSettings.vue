<script setup>
/** The AI that runs in this browser: which model it is, and downloading or deleting it. It is not Tock. */
import { computed, onMounted, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { ai, aiEngineLabel, initAiCapabilities, prepareModel, redownloadLocalModel, removeDownloadedLocalModel } from '@/ai';
import { errorText } from '@/api';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiState from '@/components/ui/UiState.vue';
import { useToast } from '@/toast';

const toast = useToast();
const confirm = useConfirm();
const aiBusy = ref(false);
/* The label of a local model ends with its size, which has its own line here. */
const aiEngineName = computed(() => aiEngineLabel().replace(/\s*\(.*\)$/, ''));
const aiStatusLabel = computed(() => {
    if (ai.engine === 'unavailable') {
        return 'Not supported here';
    }

    if (ai.modelState === 'ready') {
        return 'Ready';
    }

    if (ai.modelState === 'downloading') {
        return `Downloading ${ai.downloadPercent}%`;
    }

    return 'Not downloaded';
});
const aiCanDownload = computed(() => ai.engine === 'transformers-local' && ai.modelState === 'not-downloaded');
const aiCanDelete = computed(() => ai.engine === 'transformers-local' && (ai.modelState === 'ready' || ai.hasLocalCache));
const aiCanRedownload = computed(() => ai.engine === 'transformers-local' && ai.modelState === 'ready');

const facts = computed(() => [
    { label: 'Engine', value: aiEngineName.value },
    { label: 'Model size', value: ai.engine === 'transformers-local' ? ai.modelSizeHint : null },
    { label: 'Leaves your device', value: 'Nothing' },
]);

onMounted(async () => {
    try {
        await initAiCapabilities();
    } catch {
        /* the section just reports "not supported" */
    }
});

async function downloadAiModel() {
    if (aiBusy.value) {
        return;
    }

    aiBusy.value = true;
    const downloading = ai.modelState !== 'ready';
    const stop = downloading
        ? toast.followPercent('ai-model', 'Downloading model', () => ai.downloadPercent)
        : null;

    try {
        await prepareModel();
        stop?.();
        if (downloading) {
            toast.finish('ai-model', {
                summary: 'Offline AI ready',
                detail: 'The model is cached on this device. Future sessions reuse it.',
                life: 3200,
            });
        } else {
            toast.add({
                severity: 'success',
                summary: 'Offline AI ready',
                detail: 'The model is cached on this device. Future sessions reuse it.',
                life: 3200,
            });
        }
    } catch (error) {
        stop?.();
        const failed = {
            severity: 'warn',
            summary: 'Offline AI',
            detail: errorText(error, 'Could not start the offline AI model on this device.'),
            life: 4600,
        };
        if (downloading) {
            toast.finish('ai-model', failed);
        } else {
            toast.add(failed);
        }
    } finally {
        aiBusy.value = false;
    }
}

function deleteAiModel() {
    confirm.require({
        message: 'Delete the downloaded offline AI model from this device? Your messages are untouched, and you can download it again later.',
        header: 'Delete downloaded model',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            await removeDownloadedLocalModel();
            toast.add({ severity: 'success', summary: 'Model deleted', detail: 'Disk space is free again.', life: 2600 });
        },
    });
}

function redownloadAiModel() {
    confirm.require({
        message: 'Delete the downloaded model and download the fastest one for this browser? The model downloads again, once.',
        header: 'Re-download offline AI',
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Re-download', severity: 'primary' },
        accept: async () => {
            aiBusy.value = true;
            const stop = toast.followPercent('ai-model', 'Downloading model', () => ai.downloadPercent);

            try {
                await redownloadLocalModel();
                stop();
                toast.finish('ai-model', {
                    summary: 'Offline AI ready',
                    detail: 'The fastest model for this browser is cached on this device.',
                    life: 3200,
                });
            } catch (error) {
                stop();
                toast.finish('ai-model', {
                    severity: 'warn',
                    summary: 'Offline AI',
                    detail: errorText(error, 'Could not start the offline AI model on this device.'),
                    life: 4600,
                });
            } finally {
                aiBusy.value = false;
            }
        },
    });
}
</script>

<template>
    <SettingsSection title="On-device AI" about="Rewrites, drafts, summaries and Ask AI run inside this browser tab.">
        <template #end><UiState :tone="ai.modelState === 'ready' ? 'in' : 'off'">{{ aiStatusLabel }}</UiState></template>
        <UiFacts :items="facts" />
        <SettingRow v-if="ai.modelState === 'downloading'" :label="ai.downloadLabel || 'Downloading'" stacked>
            <ProgressBar :value="ai.downloadPercent" :show-value="false" class="progress" aria-label="Model download" />
        </SettingRow>
        <SettingRow v-if="aiCanDownload" label="Offline model" help="Downloads once and stays in this browser.">
            <Button label="Download offline AI" size="small" :loading="aiBusy" @click="downloadAiModel" />
        </SettingRow>
        <SettingRow v-if="aiCanRedownload" label="Start again" help="Deletes the model, then downloads the fastest one this browser can run.">
            <Button label="Delete and download again" severity="secondary" size="small" :disabled="aiBusy" @click="redownloadAiModel" />
        </SettingRow>
        <SettingRow v-if="aiCanDelete" label="Free up space" help="Removes the model from this device. You can download it again later.">
            <Button label="Delete downloaded model" severity="danger" text size="small" :disabled="aiBusy" @click="deleteAiModel" />
        </SettingRow>
        <div class="about">
            <p v-if="ai.engine === 'gemini-nano' && ai.modelState === 'not-downloaded'">SmackChat offers to download Chrome's model the first time you use an AI tool in a chat.</p>
            <p>
                Message text is end-to-end encrypted and is never sent to the server for the model to read.
                When you ask AI to draft a message it is posted, and a clock change runs immediately.
            </p>
        </div>
    </SettingsSection>
</template>

<style scoped>
.progress.p-progressbar { height: 6px; }

.about {
    display: grid;
    gap: 8px;
    padding-top: 14px;
    border-top: 1px solid var(--line-soft);
    color: var(--muted);
    line-height: 1.5;
}

.about p { max-width: 66ch; }
</style>
