<script setup>
/** A photo of a document: whole at first, and as large as one needs it to read a number on it. */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { turned } from '@/lib/zoom';

const props = defineProps({
    src: { type: String, required: true },
    name: { type: String, default: '' },
    // Null fits it to the window.
    zoom: { type: Number, default: null },
    rotation: { type: Number, default: 0 },
});
defineEmits(['failed']);
const scale = defineModel('scale', { type: Number, default: 1 });

const scroller = ref(null);
const size = ref(null);
const room = ref([0, 0]);
let observer;

const sides = computed(() => (size.value ? turned(...size.value, props.rotation) : [0, 0]));
/** A small one is not blown up. */
const fitted = computed(() => Math.min(1, room.value[0] / sides.value[0], room.value[1] / sides.value[1]));
const shown = computed(() => (size.value && room.value[0] ? props.zoom ?? fitted.value : 0));
watch(shown, async (value) => {
    if (!value) return;
    scale.value = value;
    await nextTick();
    const element = scroller.value;
    element?.scrollTo((element.scrollWidth - element.clientWidth) / 2, (element.scrollHeight - element.clientHeight) / 2);
});
const frame = computed(() => ({ width: `${sides.value[0] * shown.value}px`, height: `${sides.value[1] * shown.value}px` }));
const picture = computed(() => (size.value ? {
    width: `${size.value[0] * shown.value}px`,
    height: `${size.value[1] * shown.value}px`,
    transform: `translate(-50%, -50%) rotate(${props.rotation}deg)`,
} : {}));

onMounted(() => {
    observer = new ResizeObserver(([entry]) => { room.value = [entry.contentRect.width, entry.contentRect.height]; });
    observer.observe(scroller.value);
});
onBeforeUnmount(() => observer?.disconnect());
</script>

<template>
    <div ref="scroller" class="photo" tabindex="0">
        <div class="frame" :style="frame">
            <img :src="src" :alt="name" :style="picture" draggable="false" @load="size = [$event.target.naturalWidth, $event.target.naturalHeight]" @error="$emit('failed')">
        </div>
    </div>
</template>

<style scoped>
.photo {
    position: relative;
    display: grid;
    place-content: safe center;
    width: 100%;
    height: 100%;
    min-height: 0;
    padding: 8px 68px 80px;
    overflow: auto;
    outline: none;
}

.frame {
    position: relative;
    overflow: clip;
    border-radius: var(--radius-sm);
    box-shadow: var(--float);
}

img {
    position: absolute;
    top: 50%;
    left: 50%;
    max-width: none;
}

@media (max-width: 1080px) {
    .photo { padding: 4px 12px 88px; }
}
</style>
