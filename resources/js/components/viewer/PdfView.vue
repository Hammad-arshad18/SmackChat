<script setup>
/** A PDF as sheets under each other, with its pages in small at the side where there is room. */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, useTemplateRef, watch } from 'vue';
import PdfPage from '@/components/viewer/PdfPage.vue';
import { closePdf, openPdf } from '@/lib/pdf';
import { pageAt, turned } from '@/lib/zoom';
import { useUiStore } from '@/stores/ui';

const props = defineProps({
    blob: { type: Blob, required: true },
    // Null fits the page to the window.
    zoom: { type: Number, default: null },
    rotation: { type: Number, default: 0 },
});
const emit = defineEmits(['failed']);
/** What the tools show: which page one reads, of how many, and at what size. */
const page = defineModel('page', { type: Number, default: 1 });
const pages = defineModel('pages', { type: Number, default: 0 });
const scale = defineModel('scale', { type: Number, default: 1 });

/** A PDF counts in points: 72 to an inch, where a screen has 96. */
const POINT = 96 / 72;
/** Wider than this a line of text is too long to read. */
const WIDEST = 920;
const THUMB = 104;

const ui = useUiStore();
const scroller = ref(null);
const rail = ref(null);
const sheets = useTemplateRef('sheets');
const pdf = shallowRef(null);
const size = ref([595, 842]);
const room = ref(0);
let observer;
let gone = false;

const real = computed(() => turned(...size.value, props.rotation)[0] * POINT);
const width = computed(() => Math.round(props.zoom ? real.value * props.zoom : Math.min(room.value, WIDEST)));
watch([width, real], () => { if (width.value) scale.value = width.value / real.value; });

const tops = () => (sheets.value || []).map((sheet) => sheet.$el.offsetTop);

// Another size or a turn keeps the page one reads, and the place on it.
watch([width, () => props.rotation], async () => {
    const element = scroller.value;
    const sheet = sheets.value?.[page.value - 1]?.$el;
    if (!element || !sheet) return;
    const share = (element.scrollTop - sheet.offsetTop) / sheet.offsetHeight;
    await nextTick();
    element.scrollTop = sheet.offsetTop + share * sheet.offsetHeight;
    element.scrollLeft = (element.scrollWidth - element.clientWidth) / 2;
}, { flush: 'pre' });

let looking = 0;
function look() {
    looking ||= requestAnimationFrame(() => {
        looking = 0;
        if (scroller.value) page.value = pageAt(tops(), scroller.value.scrollTop, scroller.value.clientHeight);
    });
}

watch(page, (number) => {
    const small = rail.value?.children[number - 1];
    if (!small) return;
    const { scrollTop, clientHeight } = rail.value;
    if (small.offsetTop < scrollTop || small.offsetTop + small.offsetHeight > scrollTop + clientHeight) rail.value.scrollTop = small.offsetTop - clientHeight / 3;
});

function go(number) {
    const sheet = sheets.value?.[Math.min(Math.max(number, 1), pages.value) - 1]?.$el;
    if (sheet) scroller.value.scrollTo({ top: sheet.offsetTop - 16, behavior: ui.still ? 'auto' : 'smooth' });
}
defineExpose({ go });

onMounted(async () => {
    observer = new ResizeObserver(([entry]) => { room.value = Math.floor(entry.contentRect.width); });
    observer.observe(scroller.value);

    try {
        const opened = await openPdf(props.blob);
        if (gone) return void closePdf(opened);
        const first = (await opened.getPage(1)).getViewport({ scale: 1 });
        if (gone) return void closePdf(opened);
        size.value = [first.width, first.height];
        pages.value = opened.numPages;
        pdf.value = opened;
        await nextTick();
        // The arrow keys and the space bar read on.
        scroller.value?.focus({ preventScroll: true });
    } catch {
        if (!gone) emit('failed');
    }
});
onBeforeUnmount(() => {
    gone = true;
    observer?.disconnect();
    cancelAnimationFrame(looking);
    if (pdf.value) closePdf(pdf.value);
});
</script>

<template>
    <div class="pdf" :class="{ railed: pages > 1, fitted: !zoom }">
        <nav v-if="pdf && pages > 1" ref="rail" class="rail" data-pages aria-label="Pages">
            <button v-for="number in pages" :key="number" type="button" :class="{ on: number === page }" :aria-label="`Page ${number}`" :aria-current="number === page ? 'page' : undefined" @click="go(number)">
                <span class="small"><PdfPage :pdf="pdf" :number="number" :width="THUMB" :rotation="rotation" :size="size" /></span>
                <small>{{ number }}</small>
            </button>
        </nav>
        <div ref="scroller" class="sheets" data-pages tabindex="0" role="document" aria-label="Document" @scroll.passive="look">
            <p v-if="!pdf" class="wait" role="status"><i class="pi pi-spin pi-spinner" aria-hidden="true" />Opening file…</p>
            <template v-else-if="width">
                <PdfPage v-for="number in pages" :key="number" ref="sheets" class="sheet" words :pdf="pdf" :number="number" :width="width" :rotation="rotation" :size="size" />
            </template>
        </div>
    </div>
</template>

<style scoped>
.pdf {
    display: grid;
    grid-template-rows: minmax(0, 1fr);
    grid-template-columns: minmax(0, 1fr);
    width: 100%;
    height: 100%;
    min-height: 0;
}

/* `safe center`, or what is wider than the window could not be scrolled to on the left. */
.sheets {
    position: relative;
    display: flex;
    flex-direction: column;
    align-items: safe center;
    gap: 20px;
    min-width: 0;
    padding: 8px 24px 96px;
    overflow: auto;
    outline: none;
    overscroll-behavior: contain;
}

.sheet {
    border-radius: var(--radius-xs);
    box-shadow: var(--float);
}

.wait {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: auto;
    color: var(--muted);
}

.rail { display: none; }

@media (min-width: 1081px) {
    .railed { grid-template-columns: 156px minmax(0, 1fr); }

    .rail {
        position: relative;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 6px;
        min-height: 0;
        padding: 4px 0 24px;
        overflow-y: auto;
        scrollbar-width: thin;
    }

    .rail button {
        display: grid;
        flex: none;
        justify-items: center;
        gap: 5px;
        padding: 8px 8px 5px;
        border: 0;
        border-radius: var(--radius-sm);
        background: none;
        color: var(--muted);
        font-variant-numeric: tabular-nums;
        cursor: pointer;
        transition: background var(--motion-fast) ease;
    }

    .rail button:hover { background: var(--hover-strong); }

    .rail .on {
        background: var(--selected);
        color: var(--ink);
        font-weight: 600;
    }

    .small {
        overflow: clip;
        border-radius: 4px;
        box-shadow: var(--lift);
    }

    /* As much on the right as the pages take on the left, so that the sheet stands in the middle. */
    .railed.fitted .sheets { padding-right: 180px; }
}

@media (max-width: 1080px) {
    .sheets { gap: 12px; padding: 4px 12px 96px; }
}
</style>
