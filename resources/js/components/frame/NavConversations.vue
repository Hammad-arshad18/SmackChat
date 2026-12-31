<script setup>
/**
 * The conversations of the sidebar: channels, Timesheets and direct messages, with a filter over
 * all of them. What is typed into the filter stays here: it only hides rows on this screen.
 */
import { computed, nextTick, ref } from 'vue';
import { useRoute } from 'vue-router';
import { errorText } from '@/api';
import NavLink from '@/components/frame/NavLink.vue';
import NavPart from '@/components/frame/NavPart.vue';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const emit = defineEmits(['channel', 'dm']);
const office = useOfficeStore();
const route = useRoute();
const toast = useToast();
const query = ref('');
const filtering = ref(false);
const field = ref(null);

function matches(channel) {
    const needle = query.value.trim().toLowerCase();
    if (!needle) return true;

    return `${channel.label} ${channel.excerpt || ''} ${channel.topic || ''}`.toLowerCase().includes(needle);
}

const isActive = (channel) => route.params.channel === channel.slug;
const shown = (list, folded) => list.filter((channel) => matches(channel) && (!folded || query.value || channel.unread || isActive(channel)));
const rooms = computed(() => (office.timesheet ? [...office.rooms, office.timesheet] : office.rooms));
const ICONS = { attendance: 'pi pi-clipboard', private: 'pi pi-lock' };

function online(channel) {
    const id = channel.people?.[0]?.id;

    return office.members.some((person) => person.id === id && person.online);
}

async function toggleFilter() {
    filtering.value = !filtering.value;
    query.value = '';
    await nextTick();
    field.value?.$el?.focus();
}

async function markAllRead() {
    try {
        await office.markAllRead();
        toast.add({ severity: 'success', summary: 'Every conversation is marked as read', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Read state', detail: errorText(error), life: 3000 });
    }
}
</script>

<template>
    <NavPart title="Channels" part="channels">
        <template #tools>
            <button v-if="office.totalUnread" v-tooltip.top="'Mark all read'" type="button" class="icon-btn tiny" aria-label="Mark all conversations read" @click="markAllRead"><i class="pi pi-check" aria-hidden="true" /></button>
            <button v-tooltip.top="'Filter conversations'" type="button" class="icon-btn tiny" aria-label="Filter conversations" :aria-pressed="filtering" @click="toggleFilter"><i class="pi pi-filter" aria-hidden="true" /></button>
            <button v-tooltip.top="'New channel'" type="button" class="icon-btn tiny" aria-label="New channel" @click="emit('channel')"><i class="pi pi-plus" aria-hidden="true" /></button>
        </template>
        <template #default="{ folded }">
            <InputText v-if="filtering" ref="field" v-model="query" type="search" class="nav-filter" placeholder="Filter conversations" aria-label="Filter conversations" @keydown.esc.stop="toggleFilter" />
            <NavLink v-for="channel in shown(rooms, folded)" :key="channel.id" :to="`/w/${office.slug}/c/${channel.slug}`" :label="channel.label" :icon="ICONS[channel.type] || 'pi pi-hashtag'" :active="isActive(channel)" :count="channel.unread || 0" />
            <p v-if="query && !shown(rooms, folded).length && !shown(office.directs, false).length" class="nav-empty">Nothing matches.</p>
        </template>
    </NavPart>

    <NavPart title="Direct messages" part="directs">
        <template #tools>
            <button v-tooltip.top="'New direct message'" type="button" class="icon-btn tiny" aria-label="New direct message" @click="emit('dm')"><i class="pi pi-plus" aria-hidden="true" /></button>
        </template>
        <template #default="{ folded }">
            <p v-if="!office.directs.length" class="nav-empty">No conversations yet.</p>
            <NavLink v-for="channel in shown(office.directs, folded)" :key="channel.id" :to="`/w/${office.slug}/c/${channel.slug}`" :label="channel.label" :active="isActive(channel)" :count="channel.unread || 0">
                <span class="presence-avatar" :class="{ online: online(channel) }"><PersonAvatar :person="channel.people?.[0]" :name="channel.people?.[0]?.name || channel.label" /></span>
            </NavLink>
        </template>
    </NavPart>
</template>

<style scoped>
.presence-avatar { --under: var(--side); }

.presence-avatar :deep(.p-avatar) {
    width: 20px;
    height: 20px;
    font-size: 9px;
}

.presence-avatar.online::after {
    right: -2px;
    bottom: -2px;
    width: 7px;
    height: 7px;
}

.nav-filter.p-inputtext.p-component {
    width: 100%;
    min-height: 28px;
    margin-bottom: 4px;
    padding: 3px 8px;
}

.nav-empty {
    padding: 4px 8px;
    color: var(--muted);
}
</style>
