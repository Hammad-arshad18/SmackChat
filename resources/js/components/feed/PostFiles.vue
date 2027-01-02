<script setup>
import { computed } from 'vue';
import FeedPicture from '@/components/feed/FeedPicture.vue';
import FileMark from '@/components/feed/FileMark.vue';
import { openFiles } from '@/feedFiles';
import { documentKind, frameRatio, gridLayout } from '@/lib/feed';
import { sizeLabel } from '@/lib/files';

/** What a post shows: its pictures together, and its documents under them. Everything opens inside the app. */
const props = defineProps({
    files: { type: Array, required: true },
    slug: { type: String, required: true },
    /** The post they are of, for the viewer to show beside them. */
    post: { type: Object, default: null },
    /** On a card of the feed the pictures reach its edges. The card says how far that is with `--pad`. */
    wide: { type: Boolean, default: false },
});

const pictures = computed(() => props.files.filter((file) => file.kind === 'image'));
const documents = computed(() => props.files.filter((file) => file.kind !== 'image'));
const layout = computed(() => gridLayout(pictures.value.length));
const shown = computed(() => pictures.value.slice(0, layout.value.shown));
/** A picture that stands alone keeps its own shape and is never higher than this; several share a frame. */
const HIGHEST = 440;
/** From edge to edge a portrait would fill the screen: its frame is wider, and it stands whole in it. */
const WIDEST_PORTRAIT = 1.3;
const frame = computed(() => Math.max(props.wide ? WIDEST_PORTRAIT : 0, frameRatio(shown.value[0]?.width, shown.value[0]?.height)));
const shape = computed(() => {
    if (layout.value.kind !== 'one') return undefined;
    const ratio = frame.value;
    if (props.wide) return { aspectRatio: String(ratio) };

    return { aspectRatio: String(ratio), maxWidth: `${Math.round(ratio * HIGHEST)}px` };
});

/** A picture that is taller or wider than its frame may be is shown whole in it. Cut to fit, a poster would lose its words. */
const whole = computed(() => {
    const [picture] = shown.value;
    if (layout.value.kind !== 'one' || !picture.width || !picture.height) return false;

    return Math.abs(picture.width / picture.height - frame.value) > 0.01;
});
const open = (file) => openFiles(props.slug, props.files, props.files.indexOf(file), props.post);
</script>

<template>
    <div class="files" :class="{ wide }">
        <div v-if="shown.length" class="grid" :class="[layout.kind, { whole }]" :style="shape">
            <button
                v-for="(file, index) in shown"
                :key="file.ref"
                type="button"
                class="picture"
                :aria-label="layout.more && index === shown.length - 1 ? `Open ${file.name} and ${layout.more} more pictures` : `Open ${file.name}`"
                @click="open(file)"
            >
                <FeedPicture :file="file" :slug="slug" />
                <span v-if="layout.more && index === shown.length - 1" class="more" aria-hidden="true">{{ layout.more }} more</span>
            </button>
        </div>
        <ul v-if="documents.length">
            <li v-for="file in documents" :key="file.ref">
                <button type="button" class="paper" :aria-label="`Open ${file.name}, ${documentKind(file.extension).label}, ${sizeLabel(file.size)}`" @click="open(file)">
                    <FileMark :extension="file.extension" />
                    <span class="two-lines"><strong>{{ file.name }}</strong><small>{{ documentKind(file.extension).label }}, {{ sizeLabel(file.size) }}</small></span>
                    <i class="pi pi-eye" aria-hidden="true" />
                </button>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.files {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
}

.grid {
    display: grid;
    gap: 4px;
    width: 100%;
    aspect-ratio: 16 / 9;
}

.grid.two {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    aspect-ratio: 2;
}

.grid.three {
    grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
    grid-template-rows: repeat(2, minmax(0, 1fr));
}

.grid.three > :first-child { grid-row: span 2; }

.grid.four {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    grid-template-rows: repeat(2, minmax(0, 1fr));
}

.picture {
    position: relative;
    min-width: 0;
    min-height: 0;
    overflow: hidden;
    padding: 0;
    border: 0;
    border-radius: var(--radius-sm);
    background: var(--surface-3);
    cursor: zoom-in;
}

.picture :deep(.feed-picture) {
    position: absolute;
    inset: 0;
}

.whole :deep(img) { object-fit: contain; }

.wide { gap: 12px; }
.wide > .grid { width: auto; margin-inline: calc(var(--pad) * -1); gap: 3px; }
.wide .picture { border-radius: 0; }
.picture :deep(img) { transition: scale var(--motion-slow) var(--curve-out); }
.picture:not(.whole *):hover :deep(img) { scale: 1.02; }
.picture:focus-visible { outline-offset: -3px; z-index: 1; }
.wide > ul { grid-template-columns: repeat(auto-fill, minmax(min(100%, 250px), 1fr)); gap: 8px; }

.more {
    position: absolute;
    right: 8px;
    bottom: 8px;
    padding: 2px 8px;
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--ink);
    font-weight: 600;
}

ul {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.paper {
    display: flex;
    align-items: center;
    gap: 12px;
    width: 100%;
    max-width: 440px;
    min-width: 0;
    padding: 10px 14px 10px 10px;
    border: 0;
    border-radius: var(--radius-md);
    background: var(--surface-2);
    color: var(--text);
    text-align: left;
    cursor: pointer;
    transition: background var(--motion-fast) ease;
}

.paper:hover { background: var(--hover-strong); }
.paper > .pi { color: var(--muted); }
</style>
