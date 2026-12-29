<script setup>
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue';
import api from '@/api';
import { useUiStore } from '@/stores/ui';
import { attachmentIdFromUrl, attachmentRefFromUrl, cachedAttachmentBlob, fetchAttachmentBlobUrl, previewOf } from '@/lib/attachments';

/** A long log would freeze the page; the rest of it is in the download. */
const TEXT_BYTES = 512 * 1024;

const ui = useUiStore();
const index = ref(0);
const src = ref('');
const text = ref('');
const cut = ref(false);
const loading = ref(false);
const failed = ref(false);

const visible = computed({
    get: () => Boolean(ui.mediaPreview),
    set: (value) => {
        if (!value) {
            close();
        }
    },
});
const items = computed(() => ui.mediaPreview?.items || []);
const current = computed(() => items.value[index.value] || null);
const canPrev = computed(() => index.value > 0);
const canNext = computed(() => index.value < items.value.length - 1);

const preview = computed(() => previewOf(current.value));

// `sync` sets the place before `current` is looked at, so a file loads once: each opening of an employee document is logged.
watch(() => ui.mediaPreview, (opened) => { index.value = opened?.index ?? 0; }, { flush: 'sync' });
watch(current, loadCurrent);

let asked = 0;
let ownUrl = '';

/** Called again for every file, so the answer for one that was left behind is dropped. */
async function loadCurrent() {
    const mine = ++asked;
    const item = current.value;

    if (ownUrl) URL.revokeObjectURL(ownUrl);
    ownUrl = '';
    src.value = '';
    text.value = '';
    cut.value = false;
    failed.value = false;
    loading.value = Boolean(item);
    if (!item) return;

    // A file with a `load` of its own, such as one of the feed, is opened by it and belongs to this dialog like a private one.
    const own = Boolean(item.private || item.load);
    const { url, blob } = item.load ? await item.load().catch(() => ({ url: '', blob: null })) : item.private ? await loadPrivate(item) : await loadAttachment(item);
    if (mine !== asked) {
        if (own && url) URL.revokeObjectURL(url);
        return;
    }

    if (own) ownUrl = url;
    const words = url && preview.value === 'text' ? await blob.slice(0, TEXT_BYTES).text() : '';
    if (mine !== asked) return;

    text.value = words;
    cut.value = Boolean(words) && blob.size > TEXT_BYTES;
    src.value = url;
    failed.value = !url;
    loading.value = false;
}

async function loadAttachment(item) {
    const id = item.id || attachmentIdFromUrl(item.url) || attachmentRefFromUrl(item.url);
    const url = id ? await fetchAttachmentBlobUrl(id, item.ref || attachmentRefFromUrl(item.url), item.direct) : null;

    return { url: url || '', blob: url ? cachedAttachmentBlob(id) : null };
}

/** An employee document: never kept, so it cannot be opened again once access is taken away. */
async function loadPrivate(item) {
    try {
        const { data } = await api.get(item.path, { responseType: 'blob', headers: { Accept: '*/*' } });

        return { url: URL.createObjectURL(data), blob: data };
    } catch {
        return { url: '', blob: null };
    }
}

function close() {
    ui.closeMediaPreview();
}

function prev() {
    if (canPrev.value) index.value -= 1;
}

function next() {
    if (canNext.value) index.value += 1;
}

function download() {
    const item = current.value;
    if (!item || !src.value) return;

    const link = document.createElement('a');
    link.href = src.value;
    link.download = item.name || 'attachment';
    link.click();
}

function onKey(event) {
    if (!visible.value) return;

    if (event.key === 'Escape') {
        close();
    } else if (event.key === 'ArrowLeft') {
        prev();
    } else if (event.key === 'ArrowRight') {
        next();
    }
}

onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Dialog
        v-model:visible="visible"
        modal
        dismissable-mask
        :closable="false"
        class="media-preview-dialog"
        :style="{ width: 'min(96vw, 1080px)', maxWidth: '96vw' }"
    >
        <template #header>
            <div class="media-preview-head">
                <div>
                    <strong>{{ current?.name || 'Attachment' }}</strong>
                    <small v-if="items.length > 1">{{ index + 1 }} of {{ items.length }}</small>
                </div>
                <div class="media-preview-actions">
                    <template v-if="items.length > 1">
                        <Button icon="pi pi-chevron-left" text rounded aria-label="Previous" :disabled="!canPrev" @click="prev" />
                        <Button icon="pi pi-chevron-right" text rounded aria-label="Next" :disabled="!canNext" @click="next" />
                    </template>
                    <Button icon="pi pi-download" text rounded aria-label="Download" :disabled="!src" @click="download" />
                    <Button icon="pi pi-times" text rounded aria-label="Close" @click="close" />
                </div>
            </div>
        </template>

        <div v-if="current" class="media-preview-body">
            <div v-if="loading" class="media-preview-loading">
                <i class="pi pi-spin pi-spinner" />
                <span>Opening file…</span>
            </div>

            <div v-else-if="failed" class="media-preview-fallback" role="alert">
                <i class="pi pi-exclamation-circle" />
                <p>Could not open {{ current.name }}</p>
                <Button label="Try again" icon="pi pi-refresh" @click="loadCurrent" />
            </div>

            <template v-else>
                <img
                    v-if="preview === 'image'"
                    :src="src"
                    :alt="current.name"
                    class="media-preview-image"
                />
                <video
                    v-else-if="preview === 'video'"
                    :src="src"
                    class="media-preview-video"
                    controls
                    autoplay
                />
                <iframe
                    v-else-if="preview === 'pdf'"
                    :src="src"
                    class="media-preview-pdf"
                    title="PDF preview"
                />
                <div v-else-if="preview === 'text'" class="media-preview-text" tabindex="0" role="document" :aria-label="current.name">
                    <pre>{{ text }}</pre>
                    <p v-if="cut">This is the beginning of the file. Download it to read the rest.</p>
                </div>
                <div v-else class="media-preview-fallback">
                    <i class="pi pi-file" />
                    <p>{{ current.name }}</p>
                    <small>This type of file opens in its own program.</small>
                    <Button label="Download file" icon="pi pi-download" @click="download" />
                </div>
            </template>
        </div>
    </Dialog>
</template>
