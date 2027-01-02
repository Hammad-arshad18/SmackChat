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
    if (sheet) scroller.value.scrollTo({ top: sheet.offsetTop - 16, behavior: ui.reduceMotion || window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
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
    <div class="pdf-view" :class="{ railed: pages > 1, fitted: !zoom }">
        <nav v-if="pdf && pages > 1" ref="rail" class="pdf-rail" data-pages aria-label="Pages">
            <button v-for="number in pages" :key="number" type="button" :class="{ on: number === page }" :aria-label="`Page ${number}`" :aria-current="number === page ? 'page' : undefined" @click="go(number)">
                <span class="pdf-small"><PdfPage :pdf="pdf" :number="number" :width="THUMB" :rotation="rotation" :size="size" /></span>
                <small>{{ number }}</small>
            </button>
        </nav>
        <div ref="scroller" class="pdf-sheets" data-pages tabindex="0" role="document" aria-label="Document" @scroll.passive="look">
            <p v-if="!pdf" class="pdf-wait" role="status"><i class="pi pi-spin pi-spinner" aria-hidden="true" />Opening file…</p>
            <template v-else-if="width">
                <PdfPage v-for="number in pages" :key="number" ref="sheets" class="pdf-sheet" words :pdf="pdf" :number="number" :width="width" :rotation="rotation" :size="size" />
            </template>
        </div>
    </div>
</template>
