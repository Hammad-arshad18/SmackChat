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
    width: 30px;
    height: 30px;
    border-radius: 10px;
    background: linear-gradient(150deg, var(--bar), var(--pine-2));
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, 0.25), 0 4px 10px -4px rgba(4, 60, 43, 0.6);
    color: #ffffff;
    font-weight: 600;
    object-fit: cover;
}

img.ws-mark { background: transparent; box-shadow: none; }

strong {
    flex: 1;
    font-size: 15px;
    letter-spacing: -0.02em;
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
