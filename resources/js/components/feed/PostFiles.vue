<script setup>
import { computed } from 'vue';
import FeedPicture from '@/components/feed/FeedPicture.vue';
import { openFiles } from '@/feedFiles';
import { documentKind, frameRatio, gridLayout } from '@/lib/feed';
import { sizeLabel } from '@/lib/files';

/** What a post shows: its pictures together, and its documents under them. Everything opens inside the app. */
const props = defineProps({
    files: { type: Array, required: true },
    slug: { type: String, required: true },
    /** The post they are of, for the viewer to show beside them. */
    post: { type: Object, default: null },
});

const pictures = computed(() => props.files.filter((file) => file.kind === 'image'));
const documents = computed(() => props.files.filter((file) => file.kind !== 'image'));
const layout = computed(() => gridLayout(pictures.value.length));
const shown = computed(() => pictures.value.slice(0, layout.value.shown));
/** A picture that stands alone keeps its own shape; several share a frame. */
const shape = computed(() => (layout.value.kind === 'one' ? { aspectRatio: String(frameRatio(shown.value[0].width, shown.value[0].height)) } : undefined));

/** A picture that is taller or wider than its frame may be is shown whole in it. Cut to fit, a poster would lose its words. */
const whole = computed(() => {
    const [picture] = shown.value;
    if (layout.value.kind !== 'one' || !picture.width || !picture.height) return false;

    return Math.abs(picture.width / picture.height - frameRatio(picture.width, picture.height)) > 0.01;
});
const open = (file) => openFiles(props.slug, props.files, props.files.indexOf(file), props.post);
</script>

<template>
    <div class="feed-files">
        <div v-if="shown.length" class="feed-grid" :class="[layout.kind, { whole }]" :style="shape">
            <button
                v-for="(file, index) in shown"
                :key="file.ref"
                type="button"
                class="feed-grid-item"
                :aria-label="layout.more && index === shown.length - 1 ? `Open ${file.name} and ${layout.more} more pictures` : `Open ${file.name}`"
                @click="open(file)"
            >
                <FeedPicture :file="file" :slug="slug" />
                <span v-if="layout.more && index === shown.length - 1" class="feed-grid-more" aria-hidden="true">+{{ layout.more }}</span>
            </button>
        </div>
        <ul v-if="documents.length" class="feed-documents">
            <li v-for="file in documents" :key="file.ref">
                <button type="button" class="feed-document" :class="documentKind(file.extension).tone" :aria-label="`Open ${file.name}, ${documentKind(file.extension).label}, ${sizeLabel(file.size)}`" @click="open(file)">
                    <span class="feed-document-badge" aria-hidden="true"><i :class="documentKind(file.extension).icon" /></span>
                    <span class="feed-document-name"><strong>{{ file.name }}</strong><small>{{ documentKind(file.extension).label }}, {{ sizeLabel(file.size) }}</small></span>
                    <i class="pi pi-arrow-up-right feed-document-open" aria-hidden="true" />
                </button>
            </li>
        </ul>
    </div>
</template>
