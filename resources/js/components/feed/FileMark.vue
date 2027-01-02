<script setup>
/** What kind of document it is: the letters of its type on the colour people know it by. */
import { computed } from 'vue';
import { documentKind } from '@/lib/feed';

const props = defineProps({
    extension: { type: String, default: '' },
});
const tone = computed(() => documentKind(props.extension).tone);
</script>

<template>
    <span class="file-mark" :class="tone" aria-hidden="true">{{ (extension || 'file').toUpperCase() }}</span>
</template>

<style scoped>
.file-mark {
    display: grid;
    flex: none;
    place-items: center;
    width: 36px;
    height: 36px;
    overflow: hidden;
    border-radius: var(--radius-sm);
    background: var(--surface-3);
    color: var(--muted-strong);
    font-size: var(--type-xs);
    font-weight: 600;
}

.pdf { background: var(--danger-soft); color: var(--danger-ink); }
.word { background: var(--face-3); color: var(--face-3-ink); }
.sheet { background: var(--face-2); color: var(--face-2-ink); }
.slides { background: var(--face-4); color: var(--face-4-ink); }
</style>
