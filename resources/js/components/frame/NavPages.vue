<script setup>
/** The pages above the conversations, or with `workplace` the ones under them (navPages.js says which is which). */
import NavLink from '@/components/frame/NavLink.vue';
import NavPart from '@/components/frame/NavPart.vue';
import { useNavPages } from '@/navPages';

defineProps({ workplace: { type: Boolean, default: false } });
defineEmits(['arrange']);
const { front, workplace: pages, isActive } = useNavPages();
</script>

<template>
    <NavPart v-if="workplace && pages.length" title="Workplace" part="workplace">
        <template #tools>
            <button type="button" class="icon-btn tiny" aria-label="Arrange menu" v-tooltip.top="'Arrange menu'" @click="$emit('arrange')"><i class="pi pi-sort-alt" aria-hidden="true" /></button>
        </template>
        <template #default="{ folded }">
            <nav aria-label="Workplace">
                <NavLink v-for="page in folded ? pages.filter((one) => one.count || isActive(one)) : pages" :key="page.key" :to="page.to" :label="page.label" :icon="page.icon" :active="isActive(page)" :count="page.count || 0" :count-label="page.countLabel" />
            </nav>
        </template>
    </NavPart>
    <nav v-else-if="!workplace" aria-label="Main">
        <NavLink v-for="page in front" :key="page.key" :to="page.to" :label="page.label" :icon="page.icon" :active="isActive(page)" :count="page.count || 0" :count-label="page.countLabel" />
    </nav>
</template>
