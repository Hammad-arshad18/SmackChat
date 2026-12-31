<script setup>
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { pictureUrl, streamUrl } from '@/feedFiles';

/** One picture of a post. It is loaded when it comes near the screen, and its frame has its shape before that. */
const props = defineProps({
    file: { type: Object, required: true },
    slug: { type: String, required: true },
});

const frame = ref(null);
const src = ref('');
const failed = ref(false);
let watcher = null;
let asked = 0;

async function load() {
    const mine = ++asked;
    failed.value = false;
    retried = false;
    const url = await pictureUrl(props.slug, props.file);
    if (mine === asked) src.value = url || streamUrl(props.slug, props.file, true);
}
/**
 * The bucket's copy did not show: this server's does. A page of pictures asks for many at once, and
 * one of them can be turned away for a moment, so this server is asked a second time before giving up.
 */
let retried = false;
let again = null;
function broken() {
    const own = streamUrl(props.slug, props.file, true);
    if (!src.value.startsWith(own)) {
        src.value = own;
    } else if (!retried) {
        retried = true;
        const mine = asked;
        // Each picture after a wait of its own, so that a page of them does not ask again at the same moment.
        again = setTimeout(() => { if (mine === asked) src.value = `${own}&again=1`; }, 1500 + Math.random() * 3500);
    } else {
        failed.value = true;
    }
}

onMounted(() => {
    // The page scrolls, not the window, so "near the screen" is measured against the page.
    watcher = new IntersectionObserver((entries) => {
        if (entries.some((entry) => entry.isIntersecting)) {
            watcher.disconnect();
            load();
        }
    }, { root: frame.value.closest('.page'), rootMargin: '800px 0px' });
    watcher.observe(frame.value);
});
onBeforeUnmount(() => {
    watcher?.disconnect();
    clearTimeout(again);
});
// The same card can get another post's picture when the list changes.
watch(() => props.file.ref, () => { if (src.value) load(); });
</script>

<template>
    <span ref="frame" class="feed-picture">
        <img v-if="src && !failed" :src="src" :alt="file.name" decoding="async" @error="broken">
        <i v-else-if="failed" class="pi pi-image" aria-hidden="true" />
    </span>
</template>

<style scoped>
.feed-picture {
    display: grid;
    /* The frame is the size, not the picture: a tall one would push its row out of it and be cut at the foot. */
    grid-template: minmax(0, 1fr) / minmax(0, 1fr);
    place-items: center;
    width: 100%;
    height: 100%;
    overflow: hidden;
    background: var(--surface-3);
    color: var(--faint);
}

img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
}
</style>
