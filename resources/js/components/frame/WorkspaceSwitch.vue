<script setup>
/** Which company is open. Pressing it opens the list of the person's workspaces, in Shell.vue. */
import { computed } from 'vue';
import { useOfficeStore } from '@/stores/office';

defineEmits(['open']);

const office = useOfficeStore();
const initial = computed(() => (office.workspace?.name || 'S').slice(0, 1).toUpperCase());
</script>

<template>
    <button type="button" class="ws" :aria-label="`${office.workspace.name}. Change workspace`" @click="$emit('open')">
        <img v-if="office.workspace.logo_url" :src="office.workspace.logo_url" alt="" class="ws-mark">
        <span v-else class="ws-mark" aria-hidden="true">{{ initial }}</span>
        <strong>{{ office.workspace.name }}</strong>
        <i class="pi pi-chevron-down" aria-hidden="true" />
    </button>
</template>

<style scoped>
.ws {
    display: flex;
    flex: none;
    align-items: center;
    gap: 9px;
    width: 100%;
    height: var(--bar-height);
    padding: 0 8px;
    border: 0;
    background: transparent;
    color: var(--ink);
    text-align: left;
    cursor: pointer;
}

.ws:focus-visible { outline-offset: -4px; }

.ws-mark {
    display: grid;
    flex: none;
    place-items: center;
    width: 24px;
    height: 24px;
    border-radius: var(--radius-sm);
    background: var(--primary);
    color: var(--on-primary);
    font-weight: 600;
    object-fit: cover;
}

img.ws-mark { background: transparent; }

strong {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pi {
    color: var(--muted);
    font-size: 14px;
}
</style>
