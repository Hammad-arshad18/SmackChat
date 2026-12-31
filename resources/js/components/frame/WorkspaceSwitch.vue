<script setup>
/** Which company is open. Pressing it opens the list of the person's workspaces, in Shell.vue. */
import { computed } from 'vue';
import { useOfficeStore } from '@/stores/office';

defineEmits(['open']);

const office = useOfficeStore();
const initial = computed(() => (office.workspace?.name || 'S').slice(0, 1).toUpperCase());
const role = computed(() => (office.workspace?.role || 'member').replace(/^\w/, (letter) => letter.toUpperCase()));
</script>

<template>
    <button type="button" class="ws-switcher" @click="$emit('open')">
        <Avatar
            :image="office.workspace.logo_url || undefined"
            :label="!office.workspace.logo_url ? initial : undefined"
            shape="circle"
            class="ws-avatar"
        />
        <span class="ws-copy">
            <strong>{{ office.workspace.name }}</strong>
            <small>{{ role }} · {{ office.members.length }} people</small>
        </span>
        <i class="pi pi-chevron-down ws-chevron" aria-hidden="true" />
    </button>
</template>

<style scoped>
.ws-switcher {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    border: 1px solid transparent;
    background: rgba(255, 255, 255, 0.055);
    border-radius: 15px;
    padding: 9px 10px;
    color: inherit;
    text-align: left;
    cursor: pointer;
    transition: background 0.18s ease, border-color 0.18s ease;
}

.ws-switcher:hover {
    background: rgba(255, 255, 255, 0.09);
    border-color: rgba(255, 255, 255, 0.09);
}

.ws-avatar {
    background: var(--primary) !important;
    color: #fff !important;
    font-weight: 700;
}

.ws-avatar.p-avatar-image {
    background: transparent !important;
}

.ws-avatar :deep(img) {
    width: 100%;
    height: 100%;
    object-fit: cover;
    border-radius: 50%;
}

.ws-copy {
    display: grid;
    gap: 1px;
    min-width: 0;
    flex: 1;
}

.ws-copy strong {
    font-size: 0.9rem;
    font-weight: 650;
    color: var(--sidebar-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.ws-copy small {
    color: var(--sidebar-muted);
    font-size: 0.71rem;
}

.ws-chevron {
    font-size: 0.7rem;
    color: var(--sidebar-muted);
}
</style>
