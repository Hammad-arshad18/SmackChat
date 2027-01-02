<script setup>
/** The files of a message: pictures and videos as they are, everything else as a card with its name. */
import { onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import FileMark from '@/components/chat/FileMark.vue';
import { sizeLabel } from '@/lib/files';
import { useToast } from '@/toast';
import { useUiStore } from '@/stores/ui';
import {
    attachmentFrameStyle,
    attachmentIdFromUrl,
    attachmentRefFromUrl,
    cachedAttachmentUrl,
    fetchAttachmentBlobUrl,
    releaseAttachment,
    retainAttachment,
} from '@/lib/attachments';

const props = defineProps({
    items: { type: Array, default: () => [] },
});

const ui = useUiStore();
const toast = useToast();
const sources = reactive({});
const loaded = reactive({});
const failed = reactive({});
const retained = ref(new Set());

function idFor(item) {
    return item?.id || attachmentIdFromUrl(item?.url) || attachmentRefFromUrl(item?.url);
}

function refFor(item) {
    return item?.ref || attachmentRefFromUrl(item?.url) || null;
}

function srcFor(item) {
    const id = idFor(item);

    return (id && sources[id]) || cachedAttachmentUrl(id) || '';
}

function isReady(item) {
    const id = idFor(item);

    return Boolean(id && loaded[id] && srcFor(item));
}

function markLoaded(item) {
    const id = idFor(item);
    if (id) {
        loaded[id] = true;
    }
}

function markFailed(item) {
    const id = idFor(item);
    if (id) {
        failed[id] = true;
    }
}

async function markImageReady(id, url) {
    if (!id || !url || loaded[id]) {
        return;
    }

    try {
        const probe = new Image();
        probe.src = url;
        await probe.decode();
        loaded[id] = true;
    } catch {
        /* @load / @error handlers finish this */
    }
}

async function hydrate(item) {
    const id = idFor(item);
    if (!id) {
        return;
    }

    if (!retained.value.has(id)) {
        retainAttachment(id);
        retained.value.add(id);
    }

    if (!sources[id]) {
        const warm = cachedAttachmentUrl(id);
        if (warm) {
            sources[id] = warm;
        }
    }

    if (!sources[id]) {
        const url = await fetchAttachmentBlobUrl(id, refFor(item), item.direct || item.sealed);
        if (!url) {
            failed[id] = true;
            return;
        }
        sources[id] = url;
    }

    if (item.kind === 'image') {
        await markImageReady(id, sources[id]);
    }
}

/** Always inside the app. A window opened from an installed app lands in the browser, where nobody may be signed in. */
function openPreview(item) {
    ui.openMediaPreview({ items: props.items, index: props.items.indexOf(item) });
}

/** Without opening it. */
async function download(item) {
    const url = await fetchAttachmentBlobUrl(idFor(item), refFor(item), item.direct || item.sealed);
    if (!url) {
        toast.add({ severity: 'error', summary: 'The file did not download', detail: 'Check your connection, then try again.', life: 3500 });
        return;
    }

    const link = document.createElement('a');
    link.href = url;
    link.download = item.name || 'attachment';
    link.click();
}

// A picture loads shortly before it is scrolled to. A video or a document only when someone opens it.
const root = ref(null);
const near = ref(false);
const watcher = new IntersectionObserver((entries) => {
    if (!entries.some((entry) => entry.isIntersecting)) return;
    near.value = true;
    watcher.disconnect();
}, { rootMargin: '800px 0px' });

onMounted(() => { if (root.value) watcher.observe(root.value); });

watch([near, () => props.items], () => {
    if (!near.value) return;
    (props.items || []).filter((item) => item.kind === 'image' || cachedAttachmentUrl(idFor(item))).forEach(hydrate);
});

onBeforeUnmount(() => {
    watcher.disconnect();
    retained.value.forEach((id) => releaseAttachment(id));
    retained.value = new Set();
});
</script>

<template>
    <div v-if="items?.length" ref="root" class="msg-attachments">
        <template v-for="(item, index) in items" :key="item.id || `${item.url}-${index}`">
            <button
                v-if="item.kind === 'image'"
                type="button"
                class="picture"
                :class="{ ready: isReady(item) }"
                :style="attachmentFrameStyle(item)"
                :aria-label="`Preview ${item.name}`"
                :disabled="!srcFor(item) && !failed[idFor(item)]"
                @click="openPreview(item)"
            >
                <img
                    v-if="srcFor(item)"
                    :src="srcFor(item)"
                    :alt="item.name"
                    loading="lazy"
                    decoding="async"
                    @load="markLoaded(item)"
                    @error="markFailed(item)"
                />
                <span v-if="!isReady(item) && failed[idFor(item)]" class="did-not">This picture did not load</span>
            </button>
            <button
                v-else-if="item.kind === 'video'"
                type="button"
                class="picture video"
                :class="{ ready: isReady(item) }"
                :style="attachmentFrameStyle(item)"
                :aria-label="`Play ${item.name}, ${sizeLabel(item.size)}`"
                @click="openPreview(item)"
            >
                <video
                    v-if="srcFor(item)"
                    :src="srcFor(item)"
                    muted
                    preload="metadata"
                    playsinline
                    @loadedmetadata="markLoaded(item)"
                    @loadeddata="markLoaded(item)"
                    @error="markFailed(item)"
                />
                <span class="play"><i class="pi pi-play" aria-hidden="true" /></span>
                <small v-if="!isReady(item)">{{ item.name }}, {{ sizeLabel(item.size) }}</small>
            </button>
            <div v-else class="file">
                <button type="button" class="file-open" :aria-label="`Open ${item.name}, ${sizeLabel(item.size)}`" @click="openPreview(item)">
                    <FileMark :file="item" />
                    <span class="two-lines"><strong>{{ item.name }}</strong><small>{{ sizeLabel(item.size) }}</small></span>
                </button>
                <button type="button" class="icon-btn" :aria-label="`Download ${item.name}`" v-tooltip.top="'Download'" @click="download(item)"><i class="pi pi-download" aria-hidden="true" /></button>
            </div>
        </template>
    </div>
</template>

<style scoped>
.msg-attachments {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    justify-items: start;
    gap: 8px;
    margin-top: 8px;
    overflow-anchor: none;
}

.file {
    display: flex;
    align-items: center;
    gap: 4px;
    width: min(100%, 426px);
    padding: 0 12px 0 0;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
}

.file:hover { border-color: var(--line-strong); }

.file-open {
    display: flex;
    flex: 1;
    align-items: center;
    gap: 12px;
    min-width: 0;
    padding: 10px 0 10px 12px;
    border: 0;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--text);
    font-size: var(--type-base);
    text-align: left;
    cursor: pointer;
}

.picture {
    position: relative;
    display: grid;
    place-items: center;
    max-width: min(100%, 420px);
    padding: 0;
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface-3);
    color: var(--muted);
    cursor: zoom-in;
    contain: layout paint;
}

.picture.video {
    align-content: center;
    gap: 8px;
    cursor: pointer;
}

.picture :is(img, video) {
    position: absolute;
    inset: 0;
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    opacity: 0;
    pointer-events: none;
    transition: opacity var(--motion-base) ease;
}

.picture.ready :is(img, video) { opacity: 1; }

.did-not,
.picture small {
    max-width: 90%;
    overflow: hidden;
    font-size: var(--type-sm);
    text-overflow: ellipsis;
    white-space: nowrap;
}

.play {
    position: relative;
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    border: 1px solid var(--line-strong);
    border-radius: 50%;
    background: var(--surface);
    color: var(--ink);
}
</style>
