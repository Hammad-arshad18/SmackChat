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
        <div ref="sheet" class="picture" />
        <div v-if="words" ref="layer" class="pdf-words" />
        <p v-if="failed" role="alert">Page {{ number }} could not be shown.</p>
    </div>
</template>

<style scoped>
.pdf-page {
    position: relative;
    flex: none;
    overflow: clip;
    background: var(--surface);
}

.picture { position: absolute; inset: 0; }

.picture :deep(canvas) {
    display: block;
    width: 100%;
    height: 100%;
}

p {
    position: absolute;
    inset: 40% 0 auto;
    color: var(--muted);
    text-align: center;
}

/* Where PDF.js puts each word, as its own style sheet has it. They are not seen: the picture shows them. */
.pdf-words {
    --min-font-size: 1;
    --text-scale-factor: calc(var(--total-scale-factor) * var(--min-font-size));
    --min-font-size-inv: calc(1 / var(--min-font-size));
    --scale-round-x: 1px;
    --scale-round-y: 1px;

    position: absolute;
    inset: 0 auto auto 0;
    overflow: clip;
    line-height: 1;
    letter-spacing: normal;
    text-align: initial;
    text-size-adjust: none;
    transform-origin: 0 0;
}

.pdf-words :deep(:is(span, br)) {
    position: absolute;
    color: transparent;
    white-space: pre;
    cursor: text;
    transform-origin: 0% 0%;
    user-select: text;
}

.pdf-words :deep(> :not(.markedContent)),
.pdf-words :deep(.markedContent span:not(.markedContent)) {
    --font-height: 0;
    --scale-x: 1;
    --rotate: 0deg;

    font-size: calc(var(--text-scale-factor) * var(--font-height));
    transform: rotate(var(--rotate)) scaleX(var(--scale-x)) scale(var(--min-font-size-inv));
}

.pdf-words :deep(.markedContent) { display: contents; }
.pdf-words[data-main-rotation="90"] { transform: rotate(90deg) translateY(-100%); }
.pdf-words[data-main-rotation="180"] { transform: rotate(180deg) translate(-100%, -100%); }
.pdf-words[data-main-rotation="270"] { transform: rotate(270deg) translateX(-100%); }
</style>
