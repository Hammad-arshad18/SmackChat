<script setup>
/** Who may do what in one part, in words. The owner gives permissions on the Access page and nowhere else. */
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { useOfficeStore } from '@/stores/office';

defineProps({ title: { type: String, default: 'Who may do what' } });
const office = useOfficeStore();
</script>

<template>
    <SettingsSection :title="title">
        <template v-if="office.isOwner" #end><Button label="Open Access" size="small" severity="secondary" @click="$router.push(`/w/${office.slug}/members/access`)" /></template>
        <div class="note"><slot /></div>
    </SettingsSection>
</template>

<style scoped>
.note {
    display: grid;
    gap: 10px;
    padding-top: 12px;
    color: var(--muted);
    line-height: 1.55;
}

.note > :deep(p) { max-width: 72ch; }
.note > :deep(.facts dd) { color: var(--text); }
</style>
