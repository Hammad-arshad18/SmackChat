<script setup>
/**
 * The conversations of the sidebar: channels, Timesheets and direct messages, with a filter over
 * all of them. What is typed into the filter stays here: it only hides rows on this screen.
 */
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { errorText } from '@/api';
import { useOfficeStore } from '@/stores/office';
import { formatClock, formatDay, sameDay } from '@/time';
import { useToast } from '@/toast';

const emit = defineEmits(['channel', 'dm']);
const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const query = ref('');

function matches(channel) {
    const needle = query.value.trim().toLowerCase();
    if (!needle) return true;

    return `${channel.label} ${channel.excerpt || ''} ${channel.topic || ''}`.toLowerCase().includes(needle);
}

const rooms = computed(() => office.rooms.filter(matches));
const directs = computed(() => office.directs.filter(matches));
const showTimesheet = computed(() => office.timesheet && matches(office.timesheet));

function icon(channel) {
    if (channel.type === 'attendance') return 'pi pi-clipboard';
    if (channel.type === 'private') return 'pi pi-lock';
    return 'pi pi-hashtag';
}

function when(iso) {
    if (!iso) return '';
    return sameDay(iso, new Date().toISOString()) ? formatClock(iso) : formatDay(iso);
}

function online(channel) {
    const id = channel.people?.[0]?.id;
    return office.members.some((person) => person.id === id && person.online);
}

function open(slug) {
    router.push(`/w/${office.slug}/c/${slug}`);
}

async function markAllRead() {
    try {
        await office.markAllRead();
        toast.add({ severity: 'success', summary: 'Inbox zero', detail: 'Every conversation is marked as read.', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Read state', detail: errorText(error), life: 3000 });
    }
}
</script>

<template>
    <div class="nav-section">
        <div class="nav-section-head">
            <span>Channels</span>
            <div class="nav-section-tools">
                <button
                    v-if="office.totalUnread"
                    v-tooltip.top="'Mark all read'"
                    type="button"
                    class="icon-btn ghost tiny"
                    aria-label="Mark all conversations read"
                    @click="markAllRead"
                >
                    <i class="pi pi-check-square" aria-hidden="true" />
                </button>
                <button type="button" class="icon-btn ghost tiny" aria-label="New channel" @click="emit('channel')">
                    <i class="pi pi-plus" aria-hidden="true" />
                </button>
            </div>
        </div>

        <div class="nav-filter">
            <i class="pi pi-search" aria-hidden="true" />
            <InputText v-model="query" type="search" placeholder="Filter conversations" aria-label="Filter conversations" />
            <button v-if="query" type="button" class="clear-filter" aria-label="Clear filter" @click="query = ''">
                <i class="pi pi-times" aria-hidden="true" />
            </button>
        </div>

        <button
            v-for="channel in rooms"
            :key="channel.id"
            type="button"
            class="conv-link"
            :class="{ 'is-active': route.params.channel === channel.slug }"
            @click="open(channel.slug)"
        >
            <span class="conv-icon" :class="`type-${channel.type}`"><i :class="icon(channel)" aria-hidden="true" /></span>
            <span class="conv-copy">
                <span class="conv-top">
                    <strong>{{ channel.label }}</strong>
                    <time>{{ when(channel.last_at) }}</time>
                </span>
                <span class="conv-bottom">
                    <span>{{ channel.excerpt || channel.topic || 'No messages yet' }}</span>
                    <span v-if="channel.unread" class="unread-count">{{ channel.unread > 99 ? '99+' : channel.unread }}</span>
                </span>
            </span>
        </button>

        <button
            v-if="showTimesheet"
            type="button"
            class="conv-link"
            :class="{ 'is-active': route.params.channel === office.timesheet.slug }"
            @click="open(office.timesheet.slug)"
        >
            <span class="conv-icon type-attendance"><i class="pi pi-clipboard" aria-hidden="true" /></span>
            <span class="conv-copy">
                <span class="conv-top">
                    <strong>Timesheets</strong>
                    <time>{{ when(office.timesheet.last_at) }}</time>
                </span>
                <span class="conv-bottom">
                    <span>{{ office.timesheet.excerpt || 'Daily hours land here' }}</span>
                    <span v-if="office.timesheet.unread" class="unread-count">{{ office.timesheet.unread }}</span>
                </span>
            </span>
        </button>
    </div>

    <div class="nav-section">
        <div class="nav-section-head">
            <span>Direct messages</span>
            <button type="button" class="icon-btn ghost tiny" aria-label="New direct message" @click="emit('dm')">
                <i class="pi pi-plus" aria-hidden="true" />
            </button>
        </div>

        <p v-if="!directs.length" class="nav-empty">No conversations yet.</p>
        <button
            v-for="channel in directs"
            :key="channel.id"
            type="button"
            class="conv-link dm"
            :class="{ 'is-active': route.params.channel === channel.slug }"
            @click="open(channel.slug)"
        >
            <span class="presence-avatar" :class="{ online: online(channel) }">
                <PersonAvatar
                    :person="channel.people[0]"
                    :name="channel.people[0]?.name || channel.label"
                    color="#0e7c66"
                />
            </span>
            <span class="conv-copy">
                <span class="conv-top">
                    <strong>{{ channel.label }}</strong>
                    <time>{{ when(channel.last_at) }}</time>
                </span>
                <span class="conv-bottom">
                    <span>{{ channel.excerpt || 'Start the conversation' }}</span>
                    <span v-if="channel.unread" class="unread-count">{{ channel.unread }}</span>
                </span>
            </span>
        </button>
    </div>
</template>

<style scoped>
.nav-section {
    margin-top: 10px;
}

.nav-section-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 9px 5px;
    color: var(--sidebar-muted);
    font-size: 0.64rem;
    font-weight: 800;
    letter-spacing: 0.1em;
    text-transform: uppercase;
}

.nav-section-tools {
    display: flex;
    align-items: center;
    gap: 1px;
}

.nav-filter {
    position: relative;
    display: flex;
    align-items: center;
    gap: 7px;
    margin: 0 4px 6px;
    padding: 6px 9px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.05);
    border: 1px solid transparent;
    color: var(--sidebar-muted);
}

.nav-filter:focus-within {
    border-color: rgba(215, 241, 113, 0.35);
    background: rgba(255, 255, 255, 0.07);
}

.nav-filter i {
    font-size: 0.72rem;
}

.nav-filter :deep(.p-inputtext) {
    flex: 1;
    min-width: 0;
    padding: 0;
    border: 0;
    border-radius: 0;
    outline: 0;
    background: transparent !important;
    box-shadow: none;
    color: var(--sidebar-text) !important;
    font-size: 0.77rem;
}

.nav-filter :deep(.p-inputtext::placeholder) {
    color: var(--sidebar-muted) !important;
}

.nav-filter :deep(input::-webkit-search-cancel-button) {
    display: none;
}

.clear-filter {
    border: 0;
    background: transparent;
    color: var(--sidebar-muted);
    cursor: pointer;
    display: grid;
    place-items: center;
    width: 18px;
    height: 18px;
    border-radius: 4px;
    font-size: 0.65rem;
}

.clear-filter:hover {
    background: rgba(255, 255, 255, 0.1);
    color: #fff;
}

.conv-link {
    display: flex;
    align-items: center;
    gap: 9px;
    width: 100%;
    padding: 7px 8px;
    border: 0;
    border-radius: 11px;
    background: transparent;
    color: var(--sidebar-muted);
    text-align: left;
    cursor: pointer;
    transition: background 0.16s ease, color 0.16s ease;
}

:root[data-density="compact"] .conv-link {
    padding: 5px 8px;
}

.conv-link:hover {
    background: rgba(255, 255, 255, 0.055);
    color: var(--sidebar-text);
}

.conv-link.is-active {
    background: rgba(255, 255, 255, 0.09);
    color: var(--sidebar-text);
}

.conv-link.is-active .conv-icon {
    background: rgba(215, 241, 113, 0.14);
    color: var(--lime);
}

.conv-link .presence-avatar.online::after {
    box-shadow: 0 0 0 2px var(--sidebar);
}

.conv-copy {
    flex: 1;
    min-width: 0;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 2px;
}

.conv-top,
.conv-bottom {
    display: flex;
    align-items: center;
    gap: 7px;
    justify-content: space-between;
}

.conv-top strong {
    font-size: 0.8rem;
    font-weight: 650;
    color: var(--sidebar-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.conv-top time {
    font-size: 0.62rem;
    color: var(--sidebar-muted);
    flex: none;
}

.conv-bottom > span:first-child {
    font-size: 0.71rem;
    color: var(--sidebar-muted);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.nav-empty {
    padding: 5px 10px 8px;
    color: var(--sidebar-muted);
    font-size: 0.76rem;
}

/* A phone zooms into a field whose text is smaller than this. */
@media (max-width: 700px) {
    .nav-filter :deep(.p-inputtext) {
        font-size: 16px;
    }
}

@media (pointer: coarse) {
    .clear-filter {
        width: 32px;
        height: 32px;
    }
}
</style>
