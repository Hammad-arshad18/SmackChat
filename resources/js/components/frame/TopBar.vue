<script setup>
/**
 * The bar above every page: what is open, and at the right the person's own shift with its buttons
 * and the bell. A page that knows more than its route does says so with usePageName (page.js).
 */
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { errorText } from '@/api';
import BellPanel from '@/components/BellPanel.vue';
import ShiftIsland from '@/components/frame/ShiftIsland.vue';
import { ASSISTANT } from '@/lib/assistant';
import { pageName } from '@/lib/frame';
import { ensurePush, pushActive } from '@/push';
import { useNoticeStore } from '@/stores/notices';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

defineEmits(['menu']);
const route = useRoute();
const toast = useToast();
const office = useOfficeStore();
const notices = useNoticeStore();
const ui = useUiStore();
const bell = ref(null);

const ICONS = { public: 'pi pi-hashtag', private: 'pi pi-lock', attendance: 'pi pi-clipboard' };
const channel = computed(() => office.channels.find((item) => item.slug === route.params.channel));
const page = computed(() => {
    const named = pageName(route, { channel: channel.value, assistant: ASSISTANT });

    return {
        title: named.title,
        icon: route.params.channel ? ICONS[channel.value?.type] : '',
        note: channel.value?.topic || '',
        ...(ui.page || {}),
    };
});
const bellCount = computed(() => office.totalUnread + notices.unread);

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
        toast.add({ severity: 'success', summary: 'Everything is marked as read', life: 2000 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Notifications', detail: errorText(error), life: 3000 });
    }
}
</script>

<template>
    <header class="topbar">
        <button type="button" class="icon-btn menu-btn" aria-label="Open navigation" @click="$emit('menu')"><i class="pi pi-bars" aria-hidden="true" /></button>
        <div class="where">
            <h1>
                <template v-if="page.parent"><RouterLink :to="page.to">{{ page.parent }}</RouterLink><span class="slash" aria-hidden="true">/</span></template>
                <i v-if="page.icon" :class="page.icon" aria-hidden="true" />
                <span class="name">{{ page.title }}</span>
            </h1>
            <span v-if="page.note" class="note">{{ page.note }}</span>
        </div>

        <ShiftIsland v-if="route.name !== 'lounge'" />
        <button type="button" class="icon-btn bell" :aria-label="bellCount ? `Notifications, ${bellCount} new` : 'Notifications'" @click="openBell">
            <i class="pi pi-bell" aria-hidden="true" /><span v-if="bellCount" class="bell-dot" aria-hidden="true" />
        </button>

        <Popover ref="bell" class="bell-popover"><BellPanel @close="bell?.hide?.()" @read="markAllRead" /></Popover>
    </header>
</template>

<style scoped>
.topbar {
    z-index: 3;
    display: flex;
    flex: none;
    align-items: center;
    gap: 8px;
    min-width: 0;
    min-height: var(--bar-height);
    padding: 0 14px 0 14px;
}

.menu-btn { display: none; }

.where {
    display: flex;
    flex: 1;
    align-items: baseline;
    gap: 12px;
    min-width: 0;
}

h1 {
    display: flex;
    flex: 0 1 auto;
    align-items: center;
    gap: 6px;
    min-width: 0;
    font-size: 21px;
    letter-spacing: -0.032em;
    white-space: nowrap;
}

h1 .pi { color: var(--primary); }

.name,
.note {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

h1 a {
    color: var(--muted);
    font-weight: 500;
    text-decoration: none;
}

h1 a:hover { color: var(--ink); }

.slash {
    color: var(--faint);
    font-weight: 400;
}

.note {
    flex: 0 10 auto;
    min-width: 0;
    color: var(--muted);
}

button.bell {
    position: relative;
    width: 40px;
    height: 40px;
    border-radius: 50%;
    background: var(--glass);
    box-shadow: var(--sheet);
    color: var(--text);
}

.bell-dot {
    position: absolute;
    top: 9px;
    right: 10px;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--danger);
    box-shadow: 0 0 0 2px var(--ground);
}

@media (max-width: 1080px) {
    .topbar {
        min-height: calc(var(--bar-height) + env(safe-area-inset-top));
        padding: env(safe-area-inset-top) calc(10px + env(safe-area-inset-right)) 0 calc(10px + env(safe-area-inset-left));
    }

    .menu-btn { display: grid; }
}

@media (max-width: 860px) {
    .note { display: none; }
}

@media (pointer: coarse) {
    .bell-dot { top: 10px; right: 11px; }
}
</style>
