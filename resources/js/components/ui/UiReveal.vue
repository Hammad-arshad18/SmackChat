<script setup>
/**
 * Something that arrives on the screen once: a card when its page opens, a row when it is added.
 * How it moves is in lib/motion.js, so that every page moves alike. Use it for what is new on the
 * screen, not on every block of a page: one arrival is seen, ten are noise.
 */
import { Motion } from 'motion-v';
import { computed } from 'vue';
import { enter } from '@/lib/motion';

const props = defineProps({
    as: { type: String, default: 'div' },
    // below, above, left, right, or place (only fades, and shifts nothing beside it).
    from: { type: String, default: 'below' },
    distance: { type: Number, default: 12 },
    delay: { type: Number, default: 0 },
    duration: { type: Number, default: undefined },
    // Wait until it is scrolled to, for what is further down a page.
    seen: { type: Boolean, default: false },
});

const move = computed(() => enter({
    from: props.from,
    distance: props.distance,
    delay: props.delay,
    duration: props.duration,
}));
</script>

<template>
    <Motion
        :as="as"
        :initial="move.initial"
        :animate="seen ? undefined : move.animate"
        :while-in-view="seen ? move.animate : undefined"
        :in-view-options="{ once: true }"
        :transition="move.transition"
    >
        <slot />
    </Motion>
</template>
