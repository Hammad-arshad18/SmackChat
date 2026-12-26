<script setup>
/**
 * Tock: the bubble of our logo turned around, because it is the one who answers. Its eyes are the marks
 * of the clock. While it is thinking they give way to the hands. In one colour it is the `tock-icon` class.
 */
defineProps({
    size: { type: [Number, String], default: 40 },
    thinking: { type: Boolean, default: false },
});
</script>

<template>
    <svg class="tock-mark" :class="{ thinking }" :width="size" :height="size" viewBox="0 0 48 48" aria-hidden="true" focusable="false">
        <path class="tock-bubble" d="M30.5 40.35A19 19 0 1 1 40.78 31.42L43 44.5Z" />
        <path class="tock-slice" d="M24 3.5A19 19 0 0 1 40.78 31.42L24 22.5Z" />
        <g class="tock-face">
            <path class="tock-eyes" d="M17.5 17v6M30.5 17v6" stroke-width="4" />
            <path d="M17.8 29.6c3.4 3.2 9 3.2 12.4 0" stroke-width="3" />
        </g>
        <g class="tock-hands">
            <path class="tock-minutes" d="M24 22.5V11" stroke-width="3.4" />
            <path class="tock-hours" d="M24 22.5h8" stroke-width="4" />
            <circle cx="24" cy="22.5" r="3.2" />
        </g>
    </svg>
</template>
