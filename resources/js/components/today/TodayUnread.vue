<script setup>
/** The conversations with something new. */
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import { useOfficeStore } from '@/stores/office';

defineEmits(['read']);
const office = useOfficeStore();
</script>

<template>
    <UiPanel flush title="Unread">
        <template v-if="office.totalUnread" #actions><Button label="Mark all read" link @click="$emit('read')" /></template>
        <UiEmpty v-if="!office.catchUp.length" icon="pi pi-check">You have read everything.</UiEmpty>
        <div v-else class="rows">
            <RouterLink v-for="channel in office.catchUp.slice(0, 6)" :key="channel.id" :to="`/w/${office.slug}/c/${channel.slug}`" class="row-link">
                <PersonAvatar v-if="channel.type === 'dm'" :person="channel.people?.[0]" :name="channel.label" />
                <span v-else class="mark"><i :class="channel.type === 'private' ? 'pi pi-lock' : channel.type === 'attendance' ? 'pi pi-clipboard' : 'pi pi-hashtag'" aria-hidden="true" /></span>
                <span class="two-lines"><strong>{{ channel.label }}</strong><small>{{ channel.excerpt || 'New messages' }}</small></span>
                <span class="unread-count">{{ channel.unread }}</span>
            </RouterLink>
        </div>
    </UiPanel>
</template>

<style scoped>
.two-lines strong { font-weight: 600; }
.two-lines small { font-size: var(--type-base); }
</style>
