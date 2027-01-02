<script setup>
/** What kind of file it is, as the letters of its name's ending on a quiet square. */
import { computed } from 'vue';

const props = defineProps({
    file: { type: Object, required: true },
});

const ending = computed(() => (props.file.extension || props.file.name?.split('.').at(-1) || '').toLowerCase());
const icon = computed(() => ({ image: 'pi pi-image', video: 'pi pi-video' })[props.file.kind] || (ending.value && ending.value.length < 5 ? '' : 'pi pi-file'));
</script>

<template>
    <span class="file-mark" :class="{ 'is-pdf': ending === 'pdf' }" aria-hidden="true">
        <i v-if="icon" :class="icon" />
        <template v-else>{{ ending.toUpperCase() }}</template>
    </span>
</template>

<style scoped>
.file-mark {
    display: grid;
    flex: none;
    place-items: center;
    width: 36px;
    height: 36px;
    border-radius: var(--radius-sm);
    background: var(--surface-3);
    color: var(--muted-strong);
    font-size: var(--type-xs);
    font-weight: 600;
}

.is-pdf {
    background: var(--danger-soft);
    color: var(--danger-ink);
}
</style>
