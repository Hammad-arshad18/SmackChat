<script setup>
/**
 * Every file opens here, over the whole window. A document stands as a sheet on our ground, light or dark as
 * the rest of the app, with its tools under it. A picture or a video of a chat or the feed is looked at from
 * edge to edge and dark in both themes, with the post beside it, or under it on a narrow screen.
 */
import { computed, onMounted, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import api from '@/api';
import MessageBody from '@/components/MessageBody.vue';
import FileMark from '@/components/chat/FileMark.vue';
import PersonAvatar from '@/components/PersonAvatar.vue';
import PdfView from '@/components/viewer/PdfView.vue';
import PictureView from '@/components/viewer/PictureView.vue';
import ViewerTools from '@/components/viewer/ViewerTools.vue';
import { sizeLabel } from '@/lib/files';
import { canPrint, printFile } from '@/lib/print';
import { zoomStep } from '@/lib/zoom';
import { timeAgo } from '@/time';
import { useToast } from '@/toast';
import { useUiStore } from '@/stores/ui';
import { attachmentIdFromUrl, attachmentRefFromUrl, cachedAttachmentBlob, fetchAttachmentBlobUrl, previewOf } from '@/lib/attachments';

/** A long log would freeze the page; the rest of it is in the download. */
const TEXT_BYTES = 512 * 1024;

const ui = useUiStore();
const toast = useToast();
const index = ref(0);
const src = ref('');
const text = ref('');
const cut = ref(false);
const file = shallowRef(null);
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
/** A picture of a chat or the feed, which is looked at. One of someone's papers is read, like a PDF. */
const dark = computed(() => Boolean(current.value) && (preview.value === 'video' || (preview.value === 'image' && !current.value.private)));
/** What can be made larger and turned. */
const handled = computed(() => !dark.value && !loading.value && !failed.value && ['pdf', 'image'].includes(preview.value));
const zoom = ref(null);
const rotation = ref(0);
const scale = ref(1);
const page = ref(1);
const pages = ref(0);
const pdfView = ref(null);
const facts = computed(() => [
    current.value?.extension?.toUpperCase(),
    file.value && sizeLabel(file.value.size),
    pages.value > 1 && `${pages.value} pages`,
    items.value.length > 1 && `${index.value + 1} of ${items.value.length}`,
].filter(Boolean).join(', '));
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
    file.value = null;
    zoom.value = null;
    rotation.value = 0;
    scale.value = 1;
    page.value = 1;
    pages.value = 0;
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
    file.value = blob;
    src.value = url;
    failed.value = !url || (preview.value === 'pdf' && !blob);
    loading.value = false;
}

async function loadAttachment(item) {
    const id = item.id || attachmentIdFromUrl(item.url) || attachmentRefFromUrl(item.url);
    const url = id ? await fetchAttachmentBlobUrl(id, item.ref || attachmentRefFromUrl(item.url), item.direct || item.sealed) : null;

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

const print = () => printFile({ kind: preview.value, src: src.value, text: text.value })
    .catch(() => toast.add({ severity: 'warn', summary: 'This did not print', detail: 'Download the file and print it from there.', life: 4000 }));

function onKey(event) {
    if (!visible.value || event.target.closest?.('input')) return;
    if (handled.value && !event.metaKey && !event.ctrlKey && ['+', '=', '-', '0'].includes(event.key)) {
        zoom.value = event.key === '0' ? null : zoomStep(scale.value, event.key === '-' ? -1 : 1);

        return;
    }

    if (event.key === 'Escape') {
        close();
    } else if (zoom.value !== null) {
        // The arrows move what is larger than the window.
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
    // What is larger than the window is moved with a finger.
    touch = event.touches.length === 1 && zoom.value === null ? { x: point.clientX, y: point.clientY } : null;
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
        class="viewer-dialog"
        :aria-label="current?.name || 'Attachment'"
    >
        <!-- A dark one takes the dark values of every colour with it. -->
        <div v-if="current" class="viewer" :class="{ 'app-dark': dark, paper: !dark, 'with-post': about }">
            <div class="viewer-main">
                <header>
                    <FileMark v-if="!dark" :file="current" />
                    <div class="viewer-title">
                        <strong>{{ current.name || 'Attachment' }}</strong>
                        <small>{{ facts }}</small>
                    </div>
                    <button v-if="!dark && !failed && canPrint(preview)" type="button" class="icon-btn print" aria-label="Print" v-tooltip.bottom="'Print'" :disabled="!src" @click="print"><i class="pi pi-print" aria-hidden="true" /></button>
                    <button type="button" class="icon-btn" aria-label="Download" v-tooltip.bottom="'Download'" :disabled="!src" @click="download"><i class="pi pi-download" aria-hidden="true" /></button>
                    <button type="button" class="icon-btn" aria-label="Close" v-tooltip.bottom="'Close'" @click="close"><i class="pi pi-times" aria-hidden="true" /></button>
                </header>

                <div class="viewer-stage" :class="{ open: handled }" @click="stageClick" @touchstart.passive="touchStart" @touchend.passive="touchEnd">
                    <div v-if="loading" class="viewer-says" role="status">
                        <i class="pi pi-spin pi-spinner" aria-hidden="true" />
                        <span>Opening file…</span>
                    </div>

                    <div v-else-if="failed" class="viewer-says card" role="alert">
                        <FileMark :file="current" />
                        <p>Could not open {{ current.name }}</p>
                        <small v-if="src">It can still be downloaded and opened in its own program.</small>
                        <Button v-if="src" label="Download file" icon="pi pi-download" @click="download" />
                        <Button v-else label="Try again" severity="secondary" @click="loadCurrent" />
                    </div>

                    <template v-else>
                        <img v-if="dark && preview === 'image'" :key="src" :src="src" :alt="current.name" class="viewer-picture">
                        <video v-else-if="preview === 'video'" :src="src" class="viewer-picture" controls autoplay />
                        <PictureView v-else-if="preview === 'image'" :key="src" v-model:scale="scale" :src="src" :name="current.name" :zoom="zoom" :rotation="rotation" @failed="failed = true" />
                        <PdfView v-else-if="preview === 'pdf'" :key="src" ref="pdfView" v-model:page="page" v-model:pages="pages" v-model:scale="scale" :blob="file" :zoom="zoom" :rotation="rotation" @failed="failed = true" />
                        <div v-else-if="preview === 'text'" class="viewer-sheet words" tabindex="0" role="document" :aria-label="current.name">
                            <pre>{{ text }}</pre>
                            <p v-if="cut">This is the beginning of the file. Download it to read the rest.</p>
                        </div>
                        <div v-else class="viewer-says card">
                            <FileMark :file="current" />
                            <p>{{ current.name }}</p>
                            <small>This type of file opens in its own program.</small>
                            <Button label="Download file" icon="pi pi-download" @click="download" />
                        </div>
                    </template>

                    <ViewerTools v-if="handled && (preview !== 'pdf' || pages)" v-model:zoom="zoom" class="viewer-tools" :page="page" :pages="pages" :scale="scale" @go="pdfView?.go($event)" @turn="rotation = (rotation + 90) % 360" />
                    <button v-if="canPrev" type="button" class="viewer-turn previous" aria-label="Previous" @click="prev"><i class="pi pi-chevron-left" aria-hidden="true" /></button>
                    <button v-if="canNext" type="button" class="viewer-turn next" aria-label="Next" @click="next"><i class="pi pi-chevron-right" aria-hidden="true" /></button>
                </div>

                <footer v-if="items.length > 1 || about">
                    <p v-if="about" class="viewer-caption"><strong>{{ about.author.name }}</strong> <span v-if="about.text">{{ about.text }}</span></p>
                    <div v-if="items.length > 1 && items.length <= DOTS" class="viewer-dots">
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

            <aside v-if="about" aria-label="The post">
                <div class="who">
                    <PersonAvatar :person="about.author" size="large" />
                    <span class="two-lines"><strong>{{ about.author.name }}</strong><small><time :datetime="about.at">{{ timeAgo(about.at) }}</time></small></span>
                </div>
                <div v-if="about.document" class="feed-body"><MessageBody :node="about.document" /></div>
            </aside>
        </div>
    </Dialog>
</template>

<style scoped>
.viewer {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    height: 100%;
    background: var(--side);
    color: var(--text);
}

/* The same light as behind the sheets of the app. */
.paper {
    background: radial-gradient(60rem 34rem at -6% -10%, var(--glow-1), transparent 70%), radial-gradient(56rem 38rem at 108% 112%, var(--glow-2), transparent 70%), var(--ground);
}

.viewer-main {
    display: grid;
    grid-template-rows: auto minmax(0, 1fr) auto;
    grid-template-columns: minmax(0, 1fr);
    min-width: 0;
    min-height: 0;
}

header {
    display: flex;
    align-items: center;
    gap: 4px;
    min-width: 0;
    min-height: calc(var(--bar-height) + env(safe-area-inset-top));
    padding: env(safe-area-inset-top) 12px 0 var(--edge);
}

.viewer-title {
    display: flex;
    flex: 1;
    align-items: baseline;
    gap: 12px;
    min-width: 0;
}

.viewer-title strong {
    overflow: hidden;
    color: var(--ink);
    font-size: var(--type-md);
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* Under each other beside the mark of a document. */
.paper .viewer-title {
    display: grid;
    gap: 0;
    padding-left: 8px;
}

.icon-btn:disabled { opacity: 0.4; cursor: default; }

.viewer-title small {
    flex: none;
    color: var(--muted);
}

.viewer-stage {
    position: relative;
    display: grid;
    grid-template-rows: minmax(0, 1fr);
    grid-template-columns: minmax(0, 1fr);
    place-items: center;
    min-height: 0;
    padding: 0 68px 16px;
}

/* What scrolls by itself reaches the edges. */
.viewer-stage.open { padding: 0; }

.viewer-tools {
    position: absolute;
    bottom: calc(20px + env(safe-area-inset-bottom));
    left: 50%;
    z-index: 2;
    transform: translateX(-50%);
}

footer .viewer-dots { min-height: 24px; }

.viewer-picture {
    display: block;
    width: auto;
    max-width: 100%;
    height: auto;
    max-height: 100%;
    border-radius: var(--radius-xs);
    animation: viewer-in var(--motion-base) var(--curve-out);
}

@keyframes viewer-in {
    from { opacity: 0; }
}

.viewer-sheet {
    width: min(100%, 1040px);
    min-width: 0;
    height: 100%;
    border-radius: var(--radius-lg);
    background: var(--surface);
    box-shadow: var(--float);
}

.words {
    overflow: auto;
    padding: 24px 28px;
    outline: none;
}

.words pre {
    margin: 0;
    font-family: var(--mono);
    line-height: 1.55;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.words p {
    margin-top: 14px;
    color: var(--muted);
}

.viewer-says {
    display: grid;
    justify-items: center;
    gap: 8px;
    padding: 24px;
    color: var(--muted);
    text-align: center;
}

.viewer-says > .pi { font-size: 20px; }

.card {
    width: min(100% - 32px, 380px);
    padding: 32px 28px 28px;
    border-radius: var(--radius-lg);
    background: var(--surface);
    box-shadow: var(--float);
}

.viewer-says p {
    color: var(--ink);
    font-weight: 600;
    overflow-wrap: anywhere;
}

.viewer-says .p-button { margin-top: 8px; }

.viewer-turn {
    position: absolute;
    top: 50%;
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    padding: 0;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface-3);
    color: var(--ink);
    cursor: pointer;
    transform: translateY(-50%);
    transition: background var(--motion-fast) ease;
}

.viewer-turn:hover { background: var(--surface-4); }
.viewer-turn.previous { left: 14px; }
.viewer-turn.next { right: 14px; }

footer {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    padding: 0 16px calc(16px + env(safe-area-inset-bottom));
}

.viewer-dots {
    display: flex;
    justify-content: center;
}

/* A dot is small to look at and has to be larger to press. */
.viewer-dots button {
    display: grid;
    place-items: center;
    width: 16px;
    height: 24px;
    padding: 0;
    border: 0;
    border-radius: var(--radius-xs);
    background: none;
    cursor: pointer;
}

.viewer-dots button::before {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--line-field);
    content: "";
}

.viewer-dots button:hover::before { background: var(--muted); }
.viewer-dots .on::before { background: var(--ink); }

/* Under the picture on a narrow screen, where the post has no column of its own. */
.viewer-caption {
    display: none;
    overflow: hidden;
    font-size: var(--type-md);
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 3;
    line-clamp: 3;
}

.viewer-caption strong { color: var(--ink); }
aside { display: none; }

@media (min-width: 1081px) {
    /* Beside the small pages, not on them. */
    .viewer-stage:has(.railed) .previous { left: 170px; }

    .with-post { grid-template-columns: minmax(0, 1fr) 348px; }

    aside {
        position: relative;
        display: block;
        min-height: 0;
        padding: 16px 20px 24px;
        overflow-y: auto;
        border-left: 1px solid var(--line);
        background: var(--surface);
    }

    aside .feed-body {
        margin-top: 14px;
        padding: 0;
        font-size: var(--type-md);
        line-height: 1.55;
        overflow-wrap: anywhere;
    }
}

@media (max-width: 1080px) {
    .viewer-caption { display: -webkit-box; }
    .viewer-stage:not(.open) { padding: 0 0 12px; }
    .viewer-picture { border-radius: 0; }
    .viewer-turn.previous { left: 8px; }
    .viewer-turn.next { right: 8px; }

    .viewer-sheet {
        width: calc(100% - 24px);
        border-radius: var(--radius-md);
    }

    /* Two rows of buttons would leave no room for the name. */
    .print { display: none; }
}
</style>
