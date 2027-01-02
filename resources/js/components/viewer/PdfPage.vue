<script setup>
/**
 * One page of a PDF. It is drawn when it comes near the window and let go of when it is far away, so a long
 * document does not fill the memory. Until it is drawn again at another size, the picture there is stretched.
 */
import { onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue';
import { drawn, layWords } from '@/lib/pdf';
import { turned } from '@/lib/zoom';

const props = defineProps({
    pdf: { type: Object, required: true },
    number: { type: Number, required: true },
    width: { type: Number, required: true },
    rotation: { type: Number, default: 0 },
    // Width and height of the first page: what this one most likely has, until it says so itself.
    size: { type: Array, required: true },
    // Its words can be selected. Not in the small pages at the side.
    words: { type: Boolean, default: false },
});

/** An iPhone draws nothing on a canvas with more points than this. */
const MOST_POINTS = 16000000;

const root = ref(null);
const sheet = ref(null);
const layer = ref(null);
const own = shallowRef(null);
const near = ref(false);
const failed = ref(false);
let observer;
let task;
let stopWords = () => {};
let run = 0;

const ratio = () => {
    const [width, height] = turned(...(own.value || props.size), props.rotation);

    return `${width} / ${height}`;
};

function stop() {
    run += 1;
    task?.cancel();
    task = null;
    stopWords();
    stopWords = () => {};
}

async function draw() {
    stop();
    const mine = run;
    if (!near.value || !props.width) return;

    try {
        const page = await props.pdf.getPage(props.number);
        if (mine !== run) return;
        const plain = page.getViewport({ scale: 1 });
        own.value = [plain.width, plain.height];
        const rotation = (page.rotate + props.rotation) % 360;
        const scale = props.width / page.getViewport({ scale: 1, rotation }).width;
        const viewport = page.getViewport({ scale, rotation });
        const sharp = Math.min(window.devicePixelRatio || 1, 2.5, Math.sqrt(MOST_POINTS / (viewport.width * viewport.height)));
        const canvas = drawn(viewport.width * sharp, viewport.height * sharp, () => {});
        task = page.render({ canvas, viewport: page.getViewport({ scale: scale * sharp, rotation }) });
        await task.promise;
        if (mine !== run) return;
        sheet.value.replaceChildren(canvas);
        failed.value = false;

        if (props.words) {
            layer.value.replaceChildren();
            layer.value.style.setProperty('--total-scale-factor', scale);
            const end = await layWords(page, viewport, layer.value);
            if (mine === run) stopWords = end;
            else end();
        }
    } catch (error) {
        if (mine === run && error?.name !== 'RenderingCancelledException') failed.value = true;
    }
}

watch(() => [props.width, props.rotation], draw);
watch(near, (is) => {
    if (is) {
        draw();

        return;
    }
    stop();
    sheet.value?.replaceChildren();
    layer.value?.replaceChildren();
});

onMounted(() => {
    observer = new IntersectionObserver(([entry]) => { near.value = entry.isIntersecting; }, { root: root.value.closest('[data-pages]'), rootMargin: '100% 0px' });
    observer.observe(root.value);
});
onBeforeUnmount(() => {
    observer?.disconnect();
    stop();
});
</script>

<template>
    <div ref="root" class="pdf-page" :style="{ width: `${width}px`, aspectRatio: ratio() }">
        <div ref="sheet" class="pdf-picture" />
        <div v-if="words" ref="layer" class="pdf-words" />
        <p v-if="failed" role="alert">Page {{ number }} could not be shown.</p>
    </div>
</template>
