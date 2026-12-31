<script setup>
import { computed } from 'vue';
import { encode } from 'uqr';

/* Made in the browser: an invite link is not shown to an outside service. */
const props = defineProps({
    value: { type: String, required: true },
    label: { type: String, required: true },
});

const code = computed(() => encode(props.value, { ecc: 'M', border: 4 }));
const path = computed(() => code.value.data
    .flatMap((row, y) => row.map((dark, x) => (dark ? `M${x} ${y}h1v1h-1z` : '')))
    .join(''));
</script>

<template>
    <!-- Always dark on white: many cameras do not read a code in dark colours. -->
    <svg class="qr-code app-light" :viewBox="`0 0 ${code.size} ${code.size}`" shape-rendering="crispEdges" role="img" :aria-label="label">
        <rect width="100%" height="100%" />
        <path :d="path" />
    </svg>
</template>

<style scoped>
.qr-code {
    display: block;
    width: 100%;
    max-width: 260px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

rect { fill: var(--canvas); }
path { fill: var(--ink); }
</style>
