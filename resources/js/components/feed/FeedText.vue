<script setup>
import { computed } from 'vue';
import { textParts } from '@/lib/feed';

/** A caption or a comment. Its words are text and nothing else: what someone typed is never read as HTML. */
const props = defineProps({
    text: { type: String, default: '' },
    mentions: { type: Array, default: () => [] },
});
const parts = computed(() => textParts(props.text, props.mentions));
</script>

<template>
    <p class="feed-text"><template v-for="(part, index) in parts" :key="index"><span v-if="part.mention" class="feed-mention">{{ part.text }}</span><template v-else>{{ part.text }}</template></template></p>
</template>

<style scoped>
.feed-text {
    line-height: 1.5;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.feed-mention {
    color: var(--primary);
    font-weight: 500;
}
</style>
