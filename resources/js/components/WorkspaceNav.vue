<script setup>
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import { errorText } from '@/api';
import BrandMark from '@/components/BrandMark.vue';
import MenuOrder from '@/components/MenuOrder.vue';
import ShiftWidget from '@/components/ShiftWidget.vue';
import UnsentMessages from '@/components/UnsentMessages.vue';
import { ASSISTANT } from '@/lib/assistant';
import { parts } from '@/lib/menu';
import { unsentCount } from '@/outbox';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { formatClock, formatDay, sameDay } from '@/time';

const emit = defineEmits(['channel', 'dm', 'workspaces', 'command']);
const auth = useAuthStore();
const office = useOfficeStore();
const ui = useUiStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();
const query = ref('');
const userMenu = ref(null);

const initials = computed(() => (office.workspace?.name || 'S').slice(0, 1).toUpperCase());
const roleLabel = computed(() => (office.workspace?.role || 'member').replace(/^\w/, (letter) => letter.toUpperCase()));

/** `front` is always in the menu unless the person arranged it themself. The rest is folded, or a company that uses everything has no room left for its conversations. */
const links = computed(() => [
    { front: true, key: 'today', label: 'Today', icon: 'pi pi-home', to: `/w/${office.slug}`, exact: true },
    ...(office.workspace.feed?.enabled ? [{ front: true, key: 'feed', label: 'Feed', icon: 'pi pi-images', to: `/w/${office.slug}/feed`, count: office.workspace.feed.unseen, countLabel: 'new posts' }] : []),
    { front: true, key: 'attendance', label: 'Attendance', icon: 'pi pi-stopwatch', to: `/w/${office.slug}/attendance`, badge: office.today?.status === 'open' ? 'Live' : null },
    // All decisions are there, so the pages that requests come from have no count for them.
    ...(office.approvals.shown ? [{ front: true, key: 'approvals', label: 'Approvals', icon: 'pi pi-verified', to: `/w/${office.slug}/approvals`, count: office.approvals.waiting }] : []),
    { front: true, key: 'leave', label: 'Leave', icon: 'pi pi-calendar-minus', to: `/w/${office.slug}/leave` },
    ...(office.hrTabs.length ? [{ key: 'hr', label: 'HR', icon: 'pi pi-briefcase', to: `/w/${office.slug}/hr` }] : []),
    ...(office.workspace.payroll?.enabled ? [{ key: 'payroll', label: 'Payroll', icon: 'pi pi-wallet', to: `/w/${office.slug}/payroll` }] : []),
    // Someone who has nothing of the company's and does not manage it has nothing to see there.
    ...(office.workspace.assets?.enabled && (office.can('assets.view') || office.workspace.assets.mine) ? [{ key: 'assets', label: 'Assets', icon: 'pi pi-box', to: `/w/${office.slug}/assets`, count: office.workspace.assets.waiting, countLabel: 'to look at' }] : []),
    ...(office.workspace.supplies?.enabled ? [{ key: 'supplies', label: 'Supplies', icon: 'pi pi-shopping-bag', to: `/w/${office.slug}/supplies`, count: office.workspace.supplies.waiting, countLabel: 'to confirm as received' }] : []),
    // For recruiters, and for a colleague while they have someone to interview.
    ...(office.workspace.recruitment?.enabled && (office.workspace.recruitment.sees || office.workspace.recruitment.mine) ? [{ key: 'recruitment', label: 'Recruitment', icon: 'pi pi-user-plus', to: `/w/${office.slug}/recruitment`, count: office.workspace.recruitment.waiting, countLabel: 'interviews waiting for your feedback' }] : []),
    { key: 'schedule', label: 'Schedule', icon: 'pi pi-calendar', to: `/w/${office.slug}/hours` },
    { key: 'people', label: 'People', icon: 'pi pi-users', to: `/w/${office.slug}/members` },
    ...(office.workspace.assistant?.enabled ? [{ key: 'assistant', label: ASSISTANT, icon: 'tock-icon', to: `/w/${office.slug}/assistant` }] : []),
    ...(office.manages ? [{ key: 'plans', label: 'Plans', icon: 'pi pi-sparkles', to: `/w/${office.slug}/billing` }] : []),
    { key: 'settings', label: 'Settings', icon: 'pi pi-sliders-h', to: `/w/${office.slug}/settings` },
]);

const menu = computed(() => parts(links.value, auth.user?.menu));
const front = computed(() => menu.value.front);
const folded = computed(() => menu.value.folded);
const arranging = ref(false);
const open = computed(() => ui.preferences.menuOpen);
/** Where the person is, and what waits for them, is never hidden. */
const shown = computed(() => (open.value ? folded.value : folded.value.filter((link) => isActive(link) || link.count)));

const userItems = computed(() => [
    { label: 'Profile & settings', icon: 'pi pi-user', command: () => router.push(`/w/${office.slug}/settings`) },
    { label: 'Arrange menu', icon: 'pi pi-sort-alt', command: () => { arranging.value = true; } },
    { label: 'Open command palette', icon: 'pi pi-search', command: () => emit('command') },
    { separator: true },
    { label: 'Log out', icon: 'pi pi-sign-out', command: logout },
]);

function isActive(link) {
    if (link.exact) {
        return route.path === link.to;
    }

    return route.path.startsWith(link.to);
}

function matches(channel) {
    const needle = query.value.trim().toLowerCase();
    if (!needle) {
        return true;
    }

    return `${channel.label} ${channel.excerpt || ''} ${channel.topic || ''}`.toLowerCase().includes(needle);
}

const rooms = computed(() => office.rooms.filter(matches));
const directs = computed(() => office.directs.filter(matches));
const showTimesheet = computed(() => office.timesheet && matches(office.timesheet));
const totalUnread = computed(() => office.totalUnread);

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

function openChannel(slug) {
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

function logout() {
    const waiting = unsentCount();
    if (!waiting) {
        signOut();
        return;
    }

    confirm.require({
        message: `${waiting === 1 ? 'A message has' : `${waiting} messages have`} not been sent yet. Logging out deletes ${waiting === 1 ? 'it' : 'them'} from this device.`,
        header: 'Log out',
        icon: 'pi pi-sign-out',
        rejectProps: { label: 'Stay', severity: 'secondary', text: true },
        acceptProps: { label: 'Log out', severity: 'danger' },
        accept: signOut,
    });
}

async function signOut() {
    await auth.logout().catch(() => {});
    office.reset();
    router.push('/login');
}

function toggleUserMenu(event) {
    userMenu.value.toggle(event);
}
</script>

<template>
    <div class="nav-panel">
        <div class="brand-row">
            <RouterLink :to="`/w/${office.slug}`" class="brand">
                <BrandMark />
                <span class="brand-word">smack<span class="brand-dot">.</span></span>
            </RouterLink>
            <button type="button" class="icon-btn ghost" aria-label="Search" @click="emit('command')">
                <i class="pi pi-search" />
            </button>
        </div>

        <button type="button" class="ws-switcher" @click="emit('workspaces')">
            <Avatar
                :image="office.workspace.logo_url || undefined"
                :label="!office.workspace.logo_url ? initials : undefined"
                shape="circle"
                class="ws-avatar"
            />
            <span class="ws-copy">
                <strong>{{ office.workspace.name }}</strong>
                <small>{{ roleLabel }} · {{ office.members.length }} people</small>
            </span>
            <i class="pi pi-chevron-down ws-chevron" />
        </button>

        <button type="button" class="cmd-trigger" @click="emit('command')">
            <i class="pi pi-search" />
            <span>Search or jump to…</span>
            <kbd>⌘K</kbd>
        </button>

        <!-- The menu scrolls with the conversations. Fixed above them, it left them no room on a low screen. -->
        <div class="nav-scroll">
            <nav class="side-nav" aria-label="Workspace">
                <template v-for="(group, index) in [front, shown]" :key="index">
                    <RouterLink
                        v-for="link in group"
                        :key="link.to"
                        :to="link.to"
                        class="side-link"
                        :class="{ 'is-active': isActive(link) }"
                    >
                        <i :class="link.icon" />
                        <span>{{ link.label }}</span>
                        <span v-if="link.badge" class="live-pill">{{ link.badge }}</span>
                        <span v-if="link.count" class="unread-count side-count" :aria-label="`${link.count} ${link.countLabel || 'waiting for your answer'}`">{{ link.count }}</span>
                    </RouterLink>
                </template>
                <button v-if="open || !folded.length" type="button" class="side-link side-more" @click="arranging = true">
                    <i class="pi pi-sort-alt" aria-hidden="true" />
                    <span>Arrange menu</span>
                </button>
                <button v-if="folded.length" type="button" class="side-link side-more" :aria-expanded="open" @click="ui.setPreference('menuOpen', !open)">
                    <i :class="open ? 'pi pi-chevron-up' : 'pi pi-ellipsis-h'" aria-hidden="true" />
                    <span>{{ open ? 'Show less' : 'More' }}</span>
                </button>
            </nav>

            <div class="nav-section">
                <div class="nav-section-head">
                    <span>Channels</span>
                    <div class="nav-section-tools">
                        <button
                            v-if="totalUnread"
                            type="button"
                            class="icon-btn ghost tiny"
                            aria-label="Mark all conversations read"
                            v-tooltip.top="'Mark all read'"
                            @click="markAllRead"
                        >
                            <i class="pi pi-check-square" />
                        </button>
                        <button type="button" class="icon-btn ghost tiny" aria-label="New channel" @click="emit('channel')">
                            <i class="pi pi-plus" />
                        </button>
                    </div>
                </div>

                <div class="nav-filter">
                    <i class="pi pi-search" />
                    <InputText v-model="query" type="search" placeholder="Filter conversations" aria-label="Filter conversations" />
                    <button v-if="query" type="button" class="clear-filter" aria-label="Clear filter" @click="query = ''">
                        <i class="pi pi-times" />
                    </button>
                </div>

                <button
                    v-for="channel in rooms"
                    :key="channel.id"
                    type="button"
                    class="conv-link"
                    :class="{ 'is-active': route.params.channel === channel.slug }"
                    @click="openChannel(channel.slug)"
                >
                    <span class="conv-icon" :class="`type-${channel.type}`"><i :class="icon(channel)" /></span>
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
                    @click="openChannel(office.timesheet.slug)"
                >
                    <span class="conv-icon type-attendance"><i class="pi pi-clipboard" /></span>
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
                        <i class="pi pi-plus" />
                    </button>
                </div>

                <p v-if="!directs.length" class="nav-empty">No conversations yet.</p>
                <button
                    v-for="channel in directs"
                    :key="channel.id"
                    type="button"
                    class="conv-link dm"
                    :class="{ 'is-active': route.params.channel === channel.slug }"
                    @click="openChannel(channel.slug)"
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
        </div>

        <UnsentMessages />
        <ShiftWidget class="nav-shift" />

        <div class="user-chip">
            <span class="presence-avatar online">
                <PersonAvatar :person="auth.user" />
            </span>
            <span class="user-copy">
                <strong>{{ auth.user.name }}</strong>
                <small>{{ auth.user.status_text || auth.user.title || 'Available' }}</small>
            </span>
            <button type="button" class="icon-btn ghost" aria-label="Your account" @click="toggleUserMenu">
                <i class="pi pi-ellipsis-h" />
            </button>
            <Menu ref="userMenu" :model="userItems" popup />
        </div>
        <MenuOrder v-model:visible="arranging" :links="links" />
    </div>
</template>
