<script setup>
import { computed, onMounted, onBeforeUnmount, ref, watch } from 'vue';
import api from '@/api';
import MessageBody from '@/components/MessageBody.vue';
import PersonAvatar from '@/components/PersonAvatar.vue';
import { timeAgo } from '@/time';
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
/** A picture or a video is shown on black, edge to edge. A document gets a sheet to lie on. */
const immersive = computed(() => ['image', 'video'].includes(preview.value));
/** The post these pictures are of, when they were opened from the feed: who, when and what it says. */
const about = computed(() => ui.mediaPreview?.about || null);
/** Past this many, dots say nothing any more: the count does. */
const DOTS = 12;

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

/** A finger that went sideways further than it went up or down turns the page. */
let touch = null;
function touchStart(event) {
    const [point] = event.touches;
    touch = event.touches.length === 1 ? { x: point.clientX, y: point.clientY } : null;
}
function touchEnd(event) {
    if (!touch) return;
    const [point] = event.changedTouches;
    const across = point.clientX - touch.x;
    const down = point.clientY - touch.y;
    touch = null;
    if (Math.abs(across) < 48 || Math.abs(across) < Math.abs(down) * 1.5) return;
    if (across < 0) next();
    else prev();
}

/** The dark around a picture closes it, as the edge of a dialog does. */
function stageClick(event) {
    if (event.target === event.currentTarget) close();
}

onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));
</script>

<template>
    <Dialog
        v-model:visible="visible"
        modal
        :closable="false"
        :show-header="false"
        :draggable="false"
        class="media-preview-dialog"
        :aria-label="current?.name || 'Attachment'"
    >
        <div v-if="current" class="lightbox" :class="{ immersive, 'with-about': about }">
            <div class="lightbox-main">
                <header class="lightbox-bar">
                    <Button icon="pi pi-times" rounded aria-label="Close" class="lightbox-button" @click="close" />
                    <div class="lightbox-title">
                        <strong>{{ current.name || 'Attachment' }}</strong>
                        <small v-if="items.length > 1">{{ index + 1 }} of {{ items.length }}</small>
                    </div>
                    <Button icon="pi pi-download" rounded aria-label="Download" class="lightbox-button" :disabled="!src" @click="download" />
                </header>

                <div class="lightbox-stage" @click="stageClick" @touchstart.passive="touchStart" @touchend.passive="touchEnd">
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
                            :key="src"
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

                    <button v-if="canPrev" type="button" class="lightbox-turn previous" aria-label="Previous" @click="prev"><i class="pi pi-chevron-left" aria-hidden="true" /></button>
                    <button v-if="canNext" type="button" class="lightbox-turn next" aria-label="Next" @click="next"><i class="pi pi-chevron-right" aria-hidden="true" /></button>
                </div>

                <footer v-if="items.length > 1 || about" class="lightbox-foot">
                    <div v-if="about" class="lightbox-caption">
                        <strong>{{ about.author.name }}</strong>
                        <span v-if="about.text">{{ about.text }}</span>
                    </div>
                    <div v-if="items.length > 1 && items.length <= DOTS" class="lightbox-dots">
                        <button
                            v-for="(item, place) in items"
                            :key="place"
                            type="button"
                            :class="{ on: place === index }"
                            :aria-label="`${item.name}, ${place + 1} of ${items.length}`"
                            :aria-current="place === index ? 'true' : undefined"
                            @click="index = place"
                        />
                    </div>
                </footer>
            </div>

            <aside v-if="about" class="lightbox-about" aria-label="The post">
                <header>
                    <PersonAvatar :person="about.author" size="large" />
                    <div>
                        <strong>{{ about.author.name }}</strong>
                        <small><time :datetime="about.at">{{ timeAgo(about.at) }}</time></small>
                    </div>
                </header>
                <div v-if="about.document" class="feed-body"><MessageBody :node="about.document" /></div>
            </aside>
        </div>
    </Dialog>
</template>
