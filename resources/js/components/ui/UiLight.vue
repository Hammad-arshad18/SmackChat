<script setup>
/**
 * The light that moves over pine (Silk of Vue Bits). It goes on for a while after it appears and
 * whenever the pointer comes to it, then it rests as it is: this app is open all day, and a canvas that
 * never stops empties a battery. It is only decoration, and lies under whatever it is put in.
 */
import { defineAsyncComponent, onBeforeUnmount, onMounted, ref } from 'vue';
import { useTokens } from '@/colorTheme';
import { useUiStore } from '@/stores/ui';

const props = defineProps({
    // Seconds until it rests. 0 for a page that is only looked at for a moment, where it goes on.
    rest: { type: Number, default: 14 },
    // How large its folds are.
    scale: { type: Number, default: 0.8 },
});
const Silk = defineAsyncComponent(() => import('@/components/bits/Silk/Silk.vue'));
const ui = useUiStore();
const tint = useTokens('--silk', '--silk-sheen');
const root = ref(null);
const moving = ref(true);
let timer;
let host;

function wake() {
    moving.value = true;
    clearTimeout(timer);
    if (props.rest) timer = setTimeout(() => { moving.value = false; }, props.rest * 1000);
}
const sleep = () => {
    clearTimeout(timer);
    moving.value = false;
};

onMounted(() => {
    host = root.value.parentElement;
    host.addEventListener('pointerenter', wake);
    window.addEventListener('blur', sleep);
    window.addEventListener('focus', wake);
    wake();
});
onBeforeUnmount(() => {
    clearTimeout(timer);
    host?.removeEventListener('pointerenter', wake);
    window.removeEventListener('blur', sleep);
    window.removeEventListener('focus', wake);
});
</script>

<template>
    <div ref="root" class="light" aria-hidden="true">
        <Silk v-if="!ui.still" :paused="!moving" :color="tint['--silk']" :sheen-color="tint['--silk-sheen']" :speed="2.6" :scale="scale" :noise-intensity="0.7" :rotation="0.5" :sheen="0.34" :depth="0.85" :glow="0.12" :click-ripple="false" :interaction-strength="0.6" />
        <span class="shade" />
    </div>
</template>

<style scoped>
.light {
    position: absolute;
    inset: 0;
    z-index: 0;
    overflow: hidden;
    border-radius: inherit;
    /* What is there without a canvas, and under it. */
    background: radial-gradient(60% 120% at 82% -10%, var(--flare), transparent 70%), radial-gradient(50% 100% at 8% 120%, var(--flare-2), transparent 70%), linear-gradient(160deg, var(--pine-2), var(--pine) 62%);
    pointer-events: none;
}

/* Lighten: its folds are black in the deep, and there the pine shows. */
.light :deep(.silk-container) { position: absolute; inset: 0; mix-blend-mode: lighten; }

/* Words stand on the dark side of it. */
.shade {
    position: absolute;
    inset: 0;
    background: var(--shade, linear-gradient(100deg, var(--pine) 8%, color-mix(in srgb, var(--pine) 60%, transparent) 46%, transparent));
}
</style>
