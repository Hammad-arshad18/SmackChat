<script setup>
/**
 * How far something is, as a ring that closes into a tick: an upload, a message on its way, the
 * tasks before someone leaves. Without a value it turns, because nobody knows how long it takes.
 * After StatusMark of Vue Bits.
 */
import { computed } from 'vue';

const props = defineProps({
    // 0 to 1, or null while it is only known that it goes on.
    value: { type: Number, default: null },
    state: { type: String, default: 'busy', validator: (value) => ['idle', 'busy', 'done', 'failed'].includes(value) },
    size: { type: Number, default: 16 },
});

const state = computed(() => (props.state === 'busy' && props.value >= 1 ? 'done' : props.state));
const shown = computed(() => (state.value === 'done' ? 1 : props.value ?? 0.28));
</script>

<template>
    <svg class="ring" :class="[state, { turning: state === 'busy' && value === null }]" viewBox="0 0 24 24" :width="size" :height="size" aria-hidden="true">
        <circle class="ring-track" cx="12" cy="12" r="9.5" />
        <circle class="ring-line" cx="12" cy="12" r="9.5" pathLength="1" :stroke-dasharray="`${shown} 1`" />
        <path class="ring-tick" d="M7.6 12.4l3 3 5.8-6.4" pathLength="1" />
        <path class="ring-stop" d="M12 7.4v5.4M12 16.3v.2" />
    </svg>
</template>

<style scoped>
.ring {
    flex: none;
    overflow: visible;
    fill: none;
    stroke-width: 2.4;
    stroke-linecap: round;
    stroke-linejoin: round;
}

.ring-track { stroke: color-mix(in srgb, currentColor 22%, transparent); }

.ring-line {
    stroke: var(--primary);
    transform: rotate(-90deg);
    transform-origin: center;
    transition: stroke-dasharray 0.6s var(--curve-out), stroke var(--motion-base) ease;
}

.ring.idle .ring-line { opacity: 0; }
.ring.idle .ring-track { stroke-dasharray: 3.4 3.4; }
.ring.turning .ring-line { animation: turn 0.9s linear infinite; }

.ring-tick,
.ring-stop {
    opacity: 0;
}

.ring-tick {
    stroke: var(--primary);
    stroke-dasharray: 1;
    stroke-dashoffset: 1;
    transition: stroke-dashoffset 0.3s var(--curve-out) 0.15s, opacity 0.05s linear 0.15s;
}

.ring.done .ring-tick { stroke-dashoffset: 0; opacity: 1; }
.ring.failed .ring-line { stroke: var(--danger); stroke-dasharray: 1 1; }
.ring.failed .ring-stop { stroke: var(--danger); opacity: 1; }

@keyframes turn {
    from { transform: rotate(-90deg); }
    to { transform: rotate(270deg); }
}

.reduce-motion .ring.turning .ring-line { animation-duration: 3s; }
</style>
