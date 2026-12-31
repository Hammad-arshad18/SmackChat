<script setup>
/**
 * The bar above every page of a workspace: where you are, search, the clock, the bell, the theme
 * and what can be made from anywhere. The dialogs it opens belong to Shell.vue, which hears
 * `channel` and `dm`.
 */
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { errorText } from '@/api';
import BellPanel from '@/components/BellPanel.vue';
import { ASSISTANT } from '@/lib/assistant';
import { pageName } from '@/lib/frame';
import { ensurePush, pushActive } from '@/push';
import { useNoticeStore } from '@/stores/notices';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

const emit = defineEmits(['menu', 'channel', 'dm']);
const route = useRoute();
const router = useRouter();
const toast = useToast();
const office = useOfficeStore();
const notices = useNoticeStore();
const ui = useUiStore();
const bell = ref(null);
const createMenu = ref(null);

const SHIFT = {
    idle: 'Not checked in',
    open: 'On the clock',
    on_break: 'On a break',
    completed: 'Day complete',
};

const page = computed(() => pageName(route, {
    channel: office.channels.find((item) => item.slug === route.params.channel),
    assistant: ASSISTANT,
}));
const shiftState = computed(() => office.today?.status || 'idle');
const bellCount = computed(() => office.totalUnread + notices.unread);
const createItems = computed(() => [
    { label: 'New channel', icon: 'pi pi-hashtag', command: () => emit('channel') },
    { label: 'New direct message', icon: 'pi pi-send', command: () => emit('dm') },
    { label: 'Invite someone', icon: 'pi pi-user-plus', command: () => router.push(`/w/${office.slug}/members`) },
    { separator: true },
    { label: 'Workspace settings', icon: 'pi pi-cog', command: () => router.push(`/w/${office.slug}/settings`) },
]);

watch(() => route.fullPath, () => bell.value?.hide?.());

function openBell(event) {
    bell.value.toggle(event);
    if (!pushActive.value) {
        ensurePush({ prompt: true }).then((ok) => {
            if (ok) ui.setPreference('desktopNotifications', true);
        });
    }
}

async function markAllRead() {
    try {
        await Promise.all([office.totalUnread ? office.markAllRead() : null, notices.read()]);
        bell.value?.hide?.();
        toast.add({ severity: 'success', summary: 'All caught up', life: 2000 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Read state', detail: errorText(error), life: 3000 });
    }
}
</script>

<template>
    <header class="topbar">
        <div class="topbar-left">
            <Button icon="pi pi-bars" text rounded class="mobile-menu" aria-label="Open navigation" @click="emit('menu')" />
            <div class="crumbs">
                <span>{{ office.workspace.name }}</span>
                <i class="pi pi-angle-right" aria-hidden="true" />
                <strong>{{ page.title }}</strong>
                <span class="crumb-type">{{ page.kind || 'Workspace' }}</span>
            </div>
        </div>

        <button type="button" class="top-search" @click="ui.openCommand()">
            <i class="pi pi-search" aria-hidden="true" />
            <span>Search messages, people, actions…</span>
            <kbd>⌘K</kbd>
        </button>

        <div class="top-actions">
            <RouterLink :to="`/w/${office.slug}/attendance`" class="shift-pill" :class="`state-${shiftState}`">
                <span class="live-dot" :class="{ pulsing: shiftState === 'open' || shiftState === 'on_break' }" />
                <span>{{ SHIFT[shiftState] }}</span>
                <em v-if="office.today?.work_label && shiftState === 'completed'">{{ office.today.work_label }}</em>
            </RouterLink>

            <OverlayBadge v-if="bellCount" :value="bellCount" severity="danger" class="notify-badge">
                <Button icon="pi pi-bell" text rounded class="notify-btn" aria-label="Notifications" @click="openBell" />
            </OverlayBadge>
            <Button v-else icon="pi pi-bell" text rounded class="notify-btn" aria-label="Notifications" @click="openBell" />

            <Button
                :icon="ui.isDark ? 'pi pi-sun' : 'pi pi-moon'"
                text
                rounded
                class="theme-toggle"
                aria-label="Toggle theme"
                @click="ui.toggleTheme()"
            />

            <Button icon="pi pi-plus" rounded aria-label="Create" @click="createMenu.toggle($event)" />
            <Menu ref="createMenu" :model="createItems" popup />
        </div>

        <Popover ref="bell">
            <BellPanel @close="bell?.hide?.()" @read="markAllRead" />
        </Popover>
    </header>
</template>

<style scoped>
/* As it was in app.css, where these rules came from. */
.topbar {
    min-height: 66px;
    display: flex;
    align-items: center;
    gap: 16px;
    padding: 10px 20px;
    background: color-mix(in srgb, var(--canvas) 86%, transparent);
    border-bottom: 1px solid var(--line);
    backdrop-filter: blur(18px);
    z-index: 3;
}

.topbar-left {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}

.crumbs {
    display: flex;
    align-items: center;
    gap: 7px;
    min-width: 0;
    font-size: 0.78rem;
    color: var(--muted);
}

.crumbs > span:first-child {
    max-width: 150px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.crumbs strong {
    color: var(--text);
    font-weight: 650;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.crumbs i {
    font-size: 0.62rem;
    color: var(--line-strong);
}

.crumb-type {
    font-size: 0.6rem;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    font-weight: 800;
    color: var(--muted);
    border: 1px solid var(--line);
    padding: 2px 6px;
    border-radius: 999px;
}

.top-search {
    flex: 1;
    max-width: 420px;
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 9px 12px;
    border: 1px solid var(--line);
    border-radius: 12px;
    background: var(--surface);
    color: var(--muted);
    cursor: pointer;
    font-size: 0.78rem;
    transition: border-color 0.18s ease, box-shadow 0.18s ease;
}

.top-search:hover {
    border-color: var(--line-strong);
    box-shadow: var(--shadow-sm);
}

.top-search span {
    flex: 1;
    text-align: left;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.top-search kbd {
    color: var(--muted);
    background: var(--surface-3);
    border-color: var(--line);
}

.top-actions {
    display: flex;
    align-items: center;
    gap: 3px;
    margin-left: auto;
}

.top-actions .notify-badge,
.top-actions .notify-btn {
    display: inline-flex;
    flex: none;
}

.top-actions .notify-btn {
    color: var(--ink);
}

.shift-pill {
    display: flex;
    align-items: center;
    gap: 7px;
    padding: 6px 10px;
    border-radius: 999px;
    border: 1px solid var(--line);
    background: var(--surface);
    text-decoration: none;
    font-size: 0.7rem;
    font-weight: 650;
    color: var(--muted);
    white-space: nowrap;
    margin-right: 6px;
}

.shift-pill.state-open,
.shift-pill.state-on_break {
    border-color: color-mix(in srgb, var(--success) 35%, var(--line));
    color: var(--primary);
    background: color-mix(in srgb, var(--primary) 8%, var(--surface));
}

.shift-pill.state-completed {
    border-color: color-mix(in srgb, var(--primary) 30%, var(--line));
    color: var(--primary);
}

.shift-pill em {
    font-style: normal;
    color: var(--muted);
    font-weight: 500;
}

html:not(.app-dark) .top-search span {
    color: var(--muted-strong);
}

html:not(.app-dark) .crumbs,
html:not(.app-dark) .crumb-type {
    color: var(--muted-strong);
}

html:not(.app-dark) .crumbs strong {
    color: var(--ink);
}

@media (max-width: 860px) {
    .top-search { display: none; }
    .topbar { padding: 9px 14px; gap: 10px; }
    .crumbs > span:first-child { display: none; }
}

@media (max-width: 700px) {
    .top-actions .shift-pill { display: none; }
    .crumb-type { display: none; }
}

@media (max-width: 480px) {
    .top-actions .theme-toggle { display: none; }
}

@media (max-width: 1080px) {
    .topbar {
        min-width: 0;
        padding-top: calc(9px + env(safe-area-inset-top));
        padding-left: calc(14px + env(safe-area-inset-left));
        padding-right: calc(14px + env(safe-area-inset-right));
    }
}
</style>
