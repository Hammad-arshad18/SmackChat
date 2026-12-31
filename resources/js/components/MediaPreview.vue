<script setup>
/**
 * Every file opens here, over the whole window and dark in both themes: a picture or a video from edge to
 * edge, a document on a sheet. A picture of the feed has its post beside it, or under it on a narrow screen.
 */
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
        class="viewer-dialog"
        :aria-label="current?.name || 'Attachment'"
    >
        <!-- Dark in both themes, so it takes the dark values of every colour with it. -->
        <div v-if="current" class="viewer app-dark" :class="{ 'with-post': about }">
            <div class="viewer-main">
                <header>
                    <div class="viewer-title">
                        <strong>{{ current.name || 'Attachment' }}</strong>
                        <small v-if="items.length > 1">{{ index + 1 }} of {{ items.length }}</small>
                    </div>
                    <Button icon="pi pi-download" text severity="secondary" aria-label="Download" :disabled="!src" @click="download" />
                    <Button icon="pi pi-times" text severity="secondary" aria-label="Close" @click="close" />
                </header>

                <div class="viewer-stage" @click="stageClick" @touchstart.passive="touchStart" @touchend.passive="touchEnd">
                    <div v-if="loading" class="viewer-says">
                        <i class="pi pi-spin pi-spinner" />
                        <span>Opening file…</span>
                    </div>

                    <div v-else-if="failed" class="viewer-says" role="alert">
                        <i class="pi pi-exclamation-circle" />
                        <p>Could not open {{ current.name }}</p>
                        <Button label="Try again" severity="secondary" @click="loadCurrent" />
                    </div>

                    <template v-else>
                        <img v-if="preview === 'image'" :key="src" :src="src" :alt="current.name" class="viewer-picture">
                        <video v-else-if="preview === 'video'" :src="src" class="viewer-picture" controls autoplay />
                        <iframe v-else-if="preview === 'pdf'" :src="src" class="viewer-sheet" title="PDF preview" />
                        <div v-else-if="preview === 'text'" class="viewer-sheet words" tabindex="0" role="document" :aria-label="current.name">
                            <pre>{{ text }}</pre>
                            <p v-if="cut">This is the beginning of the file. Download it to read the rest.</p>
                        </div>
                        <div v-else class="viewer-says">
                            <i class="pi pi-file" />
                            <p>{{ current.name }}</p>
                            <small>This type of file opens in its own program.</small>
                            <Button label="Download file" icon="pi pi-download" @click="download" />
                        </div>
                    </template>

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
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface);
}

.words {
    overflow: auto;
    padding: 16px 20px;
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

.viewer-says .pi { font-size: 20px; }

.viewer-says p {
    color: var(--ink);
    font-weight: 600;
    overflow-wrap: anywhere;
}

.viewer-says .p-button { margin-top: 8px; }
.viewer-says .p-button :deep(.pi) { font-size: 15px; }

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
    .viewer-stage { padding: 0 0 12px; }
    .viewer-picture { border-radius: 0; }
    .viewer-turn.previous { left: 8px; }
    .viewer-turn.next { right: 8px; }

    .viewer-sheet {
        border-width: 1px 0;
        border-radius: 0;
    }
}
</style>
