<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import BellPanel from '@/components/BellPanel.vue';
import BrandMark from '@/components/BrandMark.vue';
import ChannelPosting from '@/components/ChannelPosting.vue';
import CommandPalette from '@/components/CommandPalette.vue';
import AgentAsk from '@/components/AgentAsk.vue';
import AssistantFloat from '@/components/AssistantFloat.vue';
import WorkspaceNav from '@/components/WorkspaceNav.vue';
import { ASSISTANT } from '@/lib/assistant';
import { noticeKind } from '@/lib/notices';
import { placeNeeds } from '@/lib/place';
import { createPoll, retryWait, spread } from '@/lib/poll';
import { startOutbox } from '@/outbox';
import { useAuthStore } from '@/stores/auth';
import { useNoticeStore } from '@/stores/notices';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import {
    locationState,
    needsPermissionPrompt,
    notificationState,
    refreshPermissionState,
    requestAppPermissions,
} from '@/permissions';
import { ensurePush, isViewingMessage, pushActive, pushError, showAlert } from '@/push';

const route = useRoute();
const router = useRouter();
const toast = useToast();
const auth = useAuthStore();
const office = useOfficeStore();
const notices = useNoticeStore();
const ui = useUiStore();
const ready = ref(false);
const navOpen = ref(false);
const channelOpen = ref(false);
const dmOpen = ref(false);
const workspaceOpen = ref(false);
const shortcutsOpen = ref(false);
const permissionsOpen = ref(false);
const agentOpen = ref(false);
const permissionsBusy = ref(false);
const busy = ref(false);
const notifications = ref(null);
const quickMenu = ref(null);
const blankChannel = () => ({ name: '', description: '', private: false, member_ids: [], posting: 'everyone', poster_ids: [] });
const channelForm = ref(blankChannel());
const dmUser = ref(null);
const workspaceForm = ref({ name: '', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC' });
// Any request keeps someone shown as online, so this is for a tab that is not asking for anything.
const heartbeat = createPoll(() => api.post('/heartbeat'), () => 120000);
let permissionsAsked = false;

const initials = computed(() => (office.workspace?.name || 'S').slice(0, 1).toUpperCase());
const zones = Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : ['UTC', 'Asia/Dubai', 'Europe/London', 'America/New_York'];
// A new view for every conversation. One that is reused shows the last chat under the next one's name.
const conversation = computed(() => {
    if (route.params.channel) return `${route.params.slug}/${route.params.channel}`;
    // The assistant's own conversations share one view: an answer arrives while its address changes.
    return route.meta.assistant ? `${route.params.slug}/assistant` : undefined;
});
const currentChannel = computed(() => office.channels.find((item) => item.slug === route.params.channel));
const pageTitle = computed(() => {
    if (route.params.channel) {
        return currentChannel.value?.label || 'Conversation';
    }

    if (route.path.endsWith('/attendance')) return 'Attendance';
    if (route.path.endsWith('/leave')) return 'Leave';
    if (route.path.endsWith('/approvals')) return 'Approvals';
    if (route.meta.payroll) return 'Payroll';
    if (route.params.pass) return 'Gate pass';
    if (route.params.asset) return 'Asset';
    if (route.path.endsWith('/assets')) return 'Assets';
    if (route.meta.supplies) return 'Supplies';
    if (route.meta.feed) return 'Feed';
    if (route.meta.hr) return 'HR';
    if (route.meta.recruitment) return 'Recruitment';
    if (route.path.endsWith('/hours')) return 'Schedule';
    if (route.path.endsWith('/members')) return 'People';
    if (route.path.endsWith('/members/access')) return 'Access';
    if (route.params.person) return 'Employee';
    if (route.meta.assistant) return ASSISTANT;
    if (route.path.endsWith('/billing')) return 'Plans';
    if (route.path.endsWith('/settings')) return 'Settings';

    return 'Today';
});
const pageKicker = computed(() => (route.params.channel ? (currentChannel.value?.type === 'dm' ? 'Direct message' : 'Channel') : 'Workspace'));
const shiftLabel = computed(() => ({
    idle: 'Not checked in',
    open: 'On the clock',
    on_break: 'On a break',
    completed: 'Day complete',
}[office.today?.status || 'idle']));
const shiftState = computed(() => office.today?.status || 'idle');
const quickItems = computed(() => [
    { label: 'New channel', icon: 'pi pi-hashtag', command: () => { channelOpen.value = true; } },
    { label: 'New direct message', icon: 'pi pi-send', command: () => { dmOpen.value = true; } },
    { label: 'Invite someone', icon: 'pi pi-user-plus', command: () => router.push(`/w/${office.slug}/members`) },
    { separator: true },
    { label: 'Workspace settings', icon: 'pi pi-cog', command: () => router.push(`/w/${office.slug}/settings`) },
]);

const unreachable = ref(false);
const retrying = ref(false);
let retryTimer = null;
let loadFailures = 0;
let left = false;

/** SmackChat answers in JSON. A host's block or error page does not, and says nothing about this person. */
const answeredBySmackChat = (error) => typeof error?.response?.data?.message === 'string';

async function load(slug) {
    clearTimeout(retryTimer);
    ready.value = false;
    retrying.value = true;
    try {
        await office.load(slug);
    } catch (error) {
        if (left || slug !== route.params.slug) return;
        const status = answeredBySmackChat(error) ? error.response.status : 0;

        if (status === 403 && await leaveFor(slug)) {
            toast.add({ severity: 'warn', summary: 'Workspace', detail: errorText(error), life: 6000 });

            return;
        }

        if ([401, 403, 404].includes(status)) {
            if (status !== 404) auth.user = null;
            toast.add({ severity: 'error', summary: 'Workspace', detail: errorText(error), life: 4000 });
            router.push('/login');

            return;
        }

        // The server is in trouble, not the person. Sending them to sign in brought
        // them straight back here, again and again, as fast as it could refuse.
        loadFailures += 1;
        unreachable.value = true;
        retryTimer = setTimeout(() => load(slug), spread(retryWait(loadFailures, error)));

        return;
    } finally {
        retrying.value = false;
    }

    if (left) {
        // The page was closed while this loaded.
        office.reset();

        return;
    }

    loadFailures = 0;
    unreachable.value = false;
    await refreshPermissionState();
    ready.value = true;
    startOutbox(office, auth.user.id, tellNotSent);
    await maybeAskPermissions();
}

/** Goes to a workspace that still opens for them, or to the page that says there is none. False when this one is still in their list. */
async function leaveFor(slug) {
    await auth.fetchMe();
    if (left || !auth.user || auth.user.workspaces.some((item) => item.slug === slug)) return false;
    await router.replace('/app');

    return true;
}

/** Their access ended while this page was open. */
async function onShutOut(event) {
    if (await leaveFor(route.params.slug)) {
        toast.add({ severity: 'warn', summary: 'Workspace', detail: event.detail, life: 6000 });
    }
}

/** The person may be in another conversation by now. */
function tellNotSent(item) {
    const channel = office.channels.find((entry) => entry.id === item.channelId);
    toast.add({ severity: 'error', summary: `Message to ${channel?.label || 'a conversation'} was not sent`, detail: item.error, life: 5000 });
}

async function maybeAskPermissions() {
    if (permissionsAsked) {
        return;
    }

    permissionsAsked = true;
    if (needsPermissionPrompt({ location: office.needsLocation })) {
        permissionsOpen.value = true;
    }
}

onMounted(() => {
    load(route.params.slug);
    window.addEventListener('keydown', onGlobalKey);
    window.addEventListener('smack-message', onOfficeMessage);
    window.addEventListener('smack-notice', onNotice);
    window.addEventListener('smack-shut-out', onShutOut);
    window.addEventListener('focus', readOpenPage);
    heartbeat.start();
    ensurePush().then((ok) => {
        if (ok) {
            ui.setPreference('desktopNotifications', true);
        }
    });
    refreshPermissionState();
});

watch(() => route.params.slug, (slug, previous) => {
    if (slug && slug !== previous) {
        loadFailures = 0;
        unreachable.value = false;
        load(slug);
    }
});

/**
 * A page marked `managersOnly` in the router: owners and admins, also when a role changes while it is open. `ownerOnly`: the owner.
 * The assistant's page is there while an owner or admin has it turned on, and payroll, assets, supplies, HR, recruitment and the feed while the company uses them.
 */
const offLimits = computed(() => Boolean(ready.value && office.workspace && office.slug === route.params.slug
    && ((route.meta.managersOnly && !office.manages) || (route.meta.ownerOnly && !office.isOwner) || (route.meta.assets && !office.workspace.assets?.enabled) || (route.meta.supplies && !office.workspace.supplies?.enabled) || (route.meta.feed && !office.workspace.feed?.enabled) || (route.meta.hr && !office.hrTabs.length) || (route.meta.recruitment && !(office.workspace.recruitment?.enabled && (office.workspace.recruitment.sees || office.workspace.recruitment.mine))) || (route.meta.assistant && !office.workspace.assistant?.enabled)
        || (route.meta.payroll && !office.workspace.payroll?.enabled) || (route.meta.needs && !office.can(route.meta.needs)))));

/* An owner may have added this person to a workspace since the page loaded. */
watch(workspaceOpen, (open) => {
    if (open) auth.refreshWorkspaces();
});

watch(offLimits, (blocked) => {
    if (blocked) router.replace(`/w/${office.slug}`);
}, { immediate: true });

watch(() => route.fullPath, () => {
    navOpen.value = false;
    notifications.value?.hide?.();
});

watch(() => office.totalUnread, (total) => {
    document.title = total ? `(${total}) SmackChat` : 'SmackChat — your team\'s day, in one place';
});

onBeforeUnmount(() => {
    left = true;
    clearTimeout(retryTimer);
    heartbeat.stop();
    window.removeEventListener('keydown', onGlobalKey);
    window.removeEventListener('smack-message', onOfficeMessage);
    window.removeEventListener('smack-notice', onNotice);
    window.removeEventListener('smack-shut-out', onShutOut);
    window.removeEventListener('focus', readOpenPage);
    document.title = 'SmackChat — your team\'s day, in one place';
    office.reset();
});

const bellCount = computed(() => office.totalUnread + notices.unread);
// Its page is open, so it is read. Also for one that came while the page was open.
function readOpenPage() {
    if (notices.unread && document.hasFocus()) notices.opened(route.path);
}
watch([() => route.path, () => notices.unread], readOpenPage);

/** Something was asked of this person or answered, just now or while the line was away. */
function onNotice(event) {
    const fresh = event.detail.notices;
    if (ui.preferences.messageSounds) chime();

    if (document.visibilityState === 'visible' && document.hasFocus()) {
        const said = fresh.length > 3 ? [{ id: 'many', type: '', body: `${fresh.length} new notifications`, url: null }] : fresh;
        said.forEach((notice) => {
            const id = `notice-${notice.id}`;
            toast.add({
                id,
                severity: 'info',
                summary: noticeKind(notice.type).label,
                detail: notice.body,
                life: 6000,
                onClick: () => {
                    toast.dismiss(id);
                    if (!notice.url) return;
                    notices.read([notice.id]).catch(() => {});
                    router.push(notice.url);
                },
            });
        });

        return;
    }

    // The tag is that of the push, so a device that gets both shows one.
    fresh.slice(0, 3).forEach((notice) => showAlert(office.workspace?.name || 'SmackChat', { body: notice.body, tag: notice.tag, data: { url: notice.url } }));
}

const alerted = new Set();

function onOfficeMessage(event) {
    const payload = event.detail;
    const message = payload?.message;
    if (!message || payload?.event !== 'message.created' || message.user?.id === auth.user?.id) {
        return;
    }

    if (alerted.has(message.id)) {
        return;
    }

    alerted.add(message.id);
    if (alerted.size > 200) {
        alerted.delete(alerted.values().next().value);
    }

    const viewing = isViewingMessage(message.channel_id, message.parent_id);
    const focused = document.visibilityState === 'visible' && document.hasFocus();

    if (ui.preferences.messageSounds && !viewing) {
        chime();
    }

    if (focused) {
        if (viewing) {
            return;
        }

        const channel = office.channels.find((item) => item.id === message.channel_id);
        const label = channel?.label || office.workspace?.name || 'SmackChat';
        const thread = message.parent_ref
            ? `?m=${encodeURIComponent(message.parent_ref)}&reply=${encodeURIComponent(message.ref)}`
            : (message.ref ? `?m=${encodeURIComponent(message.ref)}` : '');
        const url = channel ? `/w/${office.slug}/c/${channel.slug}${thread}` : '/app';
        const raw = (typeof message.excerpt === 'string' ? message.excerpt : '')
            || (typeof message.text === 'string' ? message.text : '');
        const line = raw.replace(/\s+/g, ' ').trim();
        const preview = line.length > 160 ? `${line.slice(0, 157)}…` : line;
        const id = `ch-${message.channel_id}`;

        toast.person({
            id,
            person: message.user,
            title: message.user?.name || 'New message',
            description: message.parent_id
                ? `Thread in ${label} · ${preview || 'New message'}`
                : (preview || `New message in ${label}`),
            onClick: () => {
                router.push(url);
                toast.dismiss(id);
            },
        });

        return;
    }

    if (typeof Notification === 'undefined' || Notification.permission !== 'granted') {
        return;
    }

    const channel = office.channels.find((item) => item.id === message.channel_id);
    const label = channel?.label || office.workspace?.name || 'SmackChat';
    const title = message.parent_id ? `Thread in ${label}` : label;
    const thread = message.parent_ref
        ? `?m=${encodeURIComponent(message.parent_ref)}&reply=${encodeURIComponent(message.ref)}`
        : (message.ref ? `?m=${encodeURIComponent(message.ref)}` : '');

    showAlert(title, {
        body: `${message.user?.name || 'Someone'}: ${message.excerpt || 'New message'}`,
        tag: `smack-m-${message.id}`,
        data: { url: channel ? `/w/${office.slug}/c/${channel.slug}${thread}` : '/app' },
    });
}

function chime() {
    try {
        const Audio = window.AudioContext || window.webkitAudioContext;
        if (!Audio) return;
        const context = new Audio();
        const oscillator = context.createOscillator();
        const gain = context.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(740, context.currentTime);
        oscillator.frequency.exponentialRampToValueAtTime(980, context.currentTime + 0.12);
        gain.gain.setValueAtTime(0.0001, context.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.05, context.currentTime + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, context.currentTime + 0.22);
        oscillator.connect(gain);
        gain.connect(context.destination);
        oscillator.start();
        oscillator.stop(context.currentTime + 0.24);
        setTimeout(() => context.close(), 400);
    } catch {
        /* audio is a nice-to-have */
    }
}

function onGlobalKey(event) {
    const typing = ['INPUT', 'TEXTAREA'].includes(document.activeElement?.tagName) || document.activeElement?.isContentEditable;

    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        ui.openCommand();
        return;
    }

    if (event.key === '?' && !typing) {
        event.preventDefault();
        shortcutsOpen.value = true;
    }
}

async function createChannel() {
    busy.value = true;
    try {
        const name = channelForm.value.name.trim();
        const { data } = await api.post(`/workspaces/${office.slug}/channels`, channelForm.value);
        channelOpen.value = false;
        channelForm.value = blankChannel();
        await office.refreshChannels();
        router.push(`/w/${office.slug}/c/${data.slug}`);
        toast.add({
            severity: 'success',
            summary: name ? `#${name}` : 'Channel ready',
            detail: 'The channel is open.',
            life: 2200,
        });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Channel', detail: errorText(error), life: 3500 });
    } finally {
        busy.value = false;
    }
}

async function startDm() {
    if (!dmUser.value) {
        return;
    }

    try {
        const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: dmUser.value });
        dmOpen.value = false;
        dmUser.value = null;
        await office.refreshChannels();
        router.push(`/w/${office.slug}/c/${data.slug}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Direct message', detail: errorText(error), life: 3500 });
    }
}

async function createWorkspace() {
    busy.value = true;
    try {
        const { data } = await api.post('/workspaces', workspaceForm.value);
        await auth.fetchMe();
        workspaceOpen.value = false;
        workspaceForm.value = { name: '', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC' };
        router.push(`/w/${data.slug}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Workspace', detail: errorText(error), life: 3500 });
    } finally {
        busy.value = false;
    }
}

async function markAllRead() {
    try {
        await Promise.all([office.totalUnread ? office.markAllRead() : null, notices.read()]);
        notifications.value?.hide?.();
        toast.add({ severity: 'success', summary: 'All caught up', life: 2000 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Read state', detail: errorText(error), life: 3000 });
    }
}

const locationMissing = computed(() => office.needsLocation && ['prompt', 'denied'].includes(locationState.value));
const alertsMissing = computed(() => !pushActive.value);
const showAlertBanner = computed(() => ready.value && (alertsMissing.value || locationMissing.value));
const alertBannerText = computed(() => {
    if (alertsMissing.value && locationMissing.value) {
        return 'Turn on location and alerts so check-in and messages work on this device.';
    }
    if (locationMissing.value) {
        return locationState.value === 'denied'
            ? 'Location is blocked. Allow it in browser settings for attendance check-in.'
            : 'Allow location so attendance can confirm you are at the office.';
    }

    return pushError.value || 'Turn on alerts so messages reach this phone.';
});
const permissionItems = computed(() => [
    ...(office.needsLocation ? [{
        key: 'location',
        icon: 'pi pi-map-marker',
        title: 'Location',
        detail: `Check-in, breaks, and checkout need ${placeNeeds(office.workspace.location_mode)}.`,
        state: locationState.value,
    }] : []),
    {
        key: 'notifications',
        icon: 'pi pi-bell',
        title: 'Notifications',
        detail: notificationState.value === 'homescreen'
            ? 'Open SmackChat from the Home Screen icon, then allow alerts there.'
            : 'Needed so new messages can reach this phone when you are away.',
        state: notificationState.value === 'granted' || pushActive.value ? 'granted' : notificationState.value,
    },
]);

function permissionLabel(state) {
    if (state === 'granted') return 'On';
    if (state === 'denied') return 'Blocked';
    if (state === 'homescreen') return 'Install first';
    if (state === 'unsupported') return 'Unavailable';
    return 'Off';
}

function permissionSeverity(state) {
    if (state === 'granted') return 'success';
    if (state === 'denied' || state === 'homescreen') return 'warn';
    return 'secondary';
}

async function enableAlerts() {
    permissionsOpen.value = true;
}

async function allowPermissions() {
    permissionsBusy.value = true;
    try {
        const result = await requestAppPermissions({ location: office.needsLocation });
        await refreshPermissionState();

        if (result.notification.ok) {
            ui.setPreference('desktopNotifications', true);
            api.post('/push/test').catch(() => {});
        }

        const locationNote = !result.location.ok && result.location.message ? result.location.message : '';

        if (result.location.ok && result.notification.ok) {
            permissionsOpen.value = false;
            toast.add({ severity: 'success', summary: 'Access ready', detail: office.needsLocation ? 'Location and alerts are enabled.' : 'Alerts are enabled.', life: 2800 });
        } else if (result.notification.ok) {
            permissionsOpen.value = needsPermissionPrompt({ location: office.needsLocation });
            toast.add({
                severity: locationNote ? 'warn' : 'success',
                summary: 'Alerts are on',
                detail: locationNote || 'You should see “Alerts are on for this phone.”',
                life: 4000,
            });
        } else if (result.location.ok) {
            permissionsOpen.value = needsPermissionPrompt({ location: office.needsLocation });
            if (result.notification.message) {
                toast.add({
                    severity: 'warn',
                    summary: 'Alerts',
                    detail: result.notification.message,
                    life: 5000,
                });
            }
        } else if (result.notification.message || locationNote) {
            toast.add({
                severity: 'warn',
                summary: result.notification.message ? 'Alerts' : 'Location',
                detail: result.notification.message || locationNote,
                life: 5000,
            });
        }
    } finally {
        permissionsBusy.value = false;
    }
}

function skipPermissions() {
    permissionsOpen.value = false;
}

function openNotifications(event) {
    notifications.value.toggle(event);
    if (!pushActive.value) {
        ensurePush({ prompt: true }).then((ok) => {
            if (ok) {
                ui.setPreference('desktopNotifications', true);
            }
        });
    }
}
</script>

<template>
    <div v-if="ready" class="app-shell">
        <aside class="app-sidebar">
            <WorkspaceNav
                @channel="channelOpen = true"
                @dm="dmOpen = true"
                @workspaces="workspaceOpen = true"
                @command="ui.openCommand()"
            />
        </aside>

        <div class="app-main">
            <button v-if="showAlertBanner" type="button" class="alert-banner" @click="enableAlerts">
                <i :class="locationMissing && !alertsMissing ? 'pi pi-map-marker' : 'pi pi-bell'" />
                <span>{{ alertBannerText }}</span>
            </button>
            <header class="topbar">
                <div class="topbar-left">
                    <Button icon="pi pi-bars" text rounded class="mobile-menu" aria-label="Open navigation" @click="navOpen = true" />
                    <div class="crumbs">
                        <span>{{ office.workspace.name }}</span>
                        <i class="pi pi-angle-right" />
                        <strong>{{ pageTitle }}</strong>
                        <span class="crumb-type">{{ pageKicker }}</span>
                    </div>
                </div>

                <button type="button" class="top-search" @click="ui.openCommand()">
                    <i class="pi pi-search" />
                    <span>Search messages, people, actions…</span>
                    <kbd>⌘K</kbd>
                </button>

                <div class="top-actions">
                    <RouterLink :to="`/w/${office.slug}/attendance`" class="shift-pill" :class="`state-${shiftState}`">
                        <span class="live-dot" :class="{ pulsing: shiftState === 'open' || shiftState === 'on_break' }" />
                        <span>{{ shiftLabel }}</span>
                        <em v-if="office.today?.work_label && shiftState === 'completed'">{{ office.today.work_label }}</em>
                    </RouterLink>

                    <OverlayBadge v-if="bellCount" :value="bellCount" severity="danger" class="notify-badge">
                        <Button icon="pi pi-bell" text rounded class="notify-btn" aria-label="Notifications" @click="openNotifications" />
                    </OverlayBadge>
                    <Button v-else icon="pi pi-bell" text rounded class="notify-btn" aria-label="Notifications" @click="openNotifications" />

                    <Button
                        :icon="ui.isDark ? 'pi pi-sun' : 'pi pi-moon'"
                        text
                        rounded
                        class="theme-toggle"
                        aria-label="Toggle theme"
                        @click="ui.toggleTheme()"
                    />

                    <Button icon="pi pi-plus" rounded aria-label="Create" @click="quickMenu.toggle($event)" />
                    <Menu ref="quickMenu" :model="quickItems" popup />
                </div>
            </header>

            <main class="app-stage">
                <RouterView v-if="!offLimits" v-slot="{ Component }">
                    <component :is="Component" :key="conversation" />
                </RouterView>
            </main>
        </div>

        <Drawer v-model:visible="navOpen" position="left" class="nav-drawer">
            <template #container>
                <WorkspaceNav
                    @channel="channelOpen = true; navOpen = false"
                    @dm="dmOpen = true; navOpen = false"
                    @workspaces="workspaceOpen = true; navOpen = false"
                    @command="ui.openCommand(); navOpen = false"
                />
            </template>
        </Drawer>

        <Popover ref="notifications">
            <BellPanel @close="notifications?.hide?.()" @read="markAllRead" />
        </Popover>

        <Dialog v-model:visible="channelOpen" modal :style="{ width: '30rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-hashtag" /></span>
                    <div><strong>Create a channel</strong><small>A shared room for work that needs an audience.</small></div>
                </div>
            </template>
            <form class="form-stack" @submit.prevent="createChannel">
                <FloatLabel variant="on">
                    <InputText id="channel-name" v-model="channelForm.name" fluid />
                    <label for="channel-name">Channel name</label>
                </FloatLabel>
                <FloatLabel variant="on">
                    <Textarea id="channel-about" v-model="channelForm.description" rows="3" auto-resize fluid />
                    <label for="channel-about">What is it for?</label>
                </FloatLabel>
                <div class="switch-row">
                    <div>
                        <strong>Private channel</strong>
                        <small>Only invited people can find and open it.</small>
                    </div>
                    <ToggleSwitch v-model="channelForm.private" />
                </div>
                <MultiSelect
                    v-if="channelForm.private"
                    v-model="channelForm.member_ids"
                    :options="office.members.filter((person) => person.id !== auth.user.id)"
                    option-label="name"
                    option-value="id"
                    placeholder="Add people"
                    display="chip"
                    filter
                    fluid
                >
                    <template #option="slotProps">
                        <div class="select-person">
                            <PersonAvatar :person="slotProps.option" />
                            <span>{{ slotProps.option.name }}</span>
                        </div>
                    </template>
                </MultiSelect>
                <ChannelPosting
                    v-if="channelForm.private && office.can('chat.moderate')"
                    v-model:posting="channelForm.posting"
                    v-model:poster-ids="channelForm.poster_ids"
                    :people="office.members.filter((person) => channelForm.member_ids.includes(person.id))"
                />
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="channelOpen = false" />
                    <Button type="submit" label="Create channel" icon="pi pi-arrow-right" :loading="busy" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="dmOpen" modal :style="{ width: '26rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-send" /></span>
                    <div><strong>Start a direct message</strong><small>Only the two of you can read it.</small></div>
                </div>
            </template>
            <form class="form-stack" @submit.prevent="startDm">
                <Select
                    v-model="dmUser"
                    :options="office.members.filter((person) => person.id !== auth.user.id)"
                    option-label="name"
                    option-value="id"
                    placeholder="Choose a teammate"
                    filter
                    fluid
                >
                    <template #option="slotProps">
                        <div class="select-person">
                            <span class="presence-avatar" :class="{ online: slotProps.option.online }">
                                <PersonAvatar :person="slotProps.option" />
                            </span>
                            <span>
                                <strong>{{ slotProps.option.name }}</strong>
                                <small>{{ slotProps.option.title || slotProps.option.email }}</small>
                            </span>
                        </div>
                    </template>
                </Select>
                <div class="dialog-actions">
                    <Button label="Cancel" text severity="secondary" type="button" @click="dmOpen = false" />
                    <Button type="submit" label="Open conversation" icon="pi pi-arrow-right" :disabled="!dmUser" />
                </div>
            </form>
        </Dialog>

        <Dialog v-model:visible="workspaceOpen" modal :style="{ width: '32rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-box" /></span>
                    <div><strong>Your workspaces</strong><small>Jump into another company or open a new one.</small></div>
                </div>
            </template>
            <div class="workspace-list">
                <button
                    v-for="item in auth.user.workspaces"
                    :key="item.slug"
                    type="button"
                    class="workspace-option"
                    :class="{ current: item.slug === office.slug }"
                    @click="workspaceOpen = false; router.push(`/w/${item.slug}`)"
                >
                    <Avatar
                        :image="item.logo_url || undefined"
                        :label="!item.logo_url ? item.name.slice(0, 1) : undefined"
                        shape="circle"
                        :style="{ background: item.slug === office.slug ? '#0e7c66' : '#e4dfd2', color: item.slug === office.slug ? '#fff' : '#25231f' }"
                    />
                    <span>
                        <strong>{{ item.name }}</strong>
                        <small>{{ item.role }}</small>
                    </span>
                    <i v-if="item.slug === office.slug" class="pi pi-check" />
                    <i v-else class="pi pi-arrow-right" />
                </button>
            </div>
            <Divider />
            <form class="form-stack" @submit.prevent="createWorkspace">
                <p class="form-label">Open a new workspace</p>
                <FloatLabel variant="on">
                    <InputText id="workspace-name" v-model="workspaceForm.name" maxlength="80" fluid />
                    <label for="workspace-name">Company or team name</label>
                </FloatLabel>
                <Select v-model="workspaceForm.timezone" :options="zones" filter fluid />
                <Button type="submit" label="Create workspace" icon="pi pi-plus" :loading="busy" :disabled="!workspaceForm.name.trim() || busy" />
            </form>
        </Dialog>

        <Dialog v-model:visible="shortcutsOpen" modal :style="{ width: '34rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-key" /></span>
                    <div><strong>Keyboard shortcuts</strong><small>Move around without reaching for the mouse.</small></div>
                </div>
            </template>
            <div class="shortcut-grid">
                <div><span>Command palette</span><kbd>⌘</kbd><kbd>K</kbd></div>
                <div><span>Shortcuts</span><kbd>?</kbd></div>
                <div><span>Send message</span><kbd>↵</kbd></div>
                <div><span>New line</span><kbd>⇧</kbd><kbd>↵</kbd></div>
                <div><span>Bold</span><kbd>⌘</kbd><kbd>B</kbd></div>
                <div><span>Italic</span><kbd>⌘</kbd><kbd>I</kbd></div>
                <div><span>Open channel</span><kbd>⌘</kbd><kbd>K</kbd><kbd>↵</kbd></div>
                <div><span>Attendance</span><kbd>⌘</kbd><kbd>K</kbd><kbd>⇧</kbd><kbd>A</kbd></div>
            </div>
        </Dialog>

        <Dialog v-model:visible="permissionsOpen" modal :style="{ width: '28rem' }" class="smack-dialog" :closable="true">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-shield" /></span>
                    <div>
                        <strong>Allow SmackChat access</strong>
                        <small>{{ office.needsLocation ? 'Location for attendance and alerts for new messages.' : 'Alerts for new messages.' }}</small>
                    </div>
                </div>
            </template>
            <div class="permission-list">
                <div v-for="item in permissionItems" :key="item.key" class="permission-row">
                    <span class="permission-icon"><i :class="item.icon" /></span>
                    <span>
                        <strong>{{ item.title }}</strong>
                        <small>{{ item.detail }}</small>
                    </span>
                    <Tag :value="permissionLabel(item.state)" :severity="permissionSeverity(item.state)" />
                </div>
            </div>
            <div class="dialog-actions">
                <Button label="Not now" text severity="secondary" type="button" :disabled="permissionsBusy" @click="skipPermissions" />
                <Button
                    label="Allow access"
                    icon="pi pi-check"
                    type="button"
                    :loading="permissionsBusy"
                    @click="allowPermissions"
                />
            </div>
        </Dialog>

        <CommandPalette @channel="channelOpen = true" @dm="dmOpen = true" @workspaces="workspaceOpen = true" @ask="agentOpen = true" />

        <AssistantFloat v-if="ui.preferences.assistantButton && office.workspace.assistant?.enabled && !route.meta.assistant" :key="office.slug" />

        <Dialog v-model:visible="agentOpen" modal :style="{ width: '28rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-sparkles" /></span>
                    <div>
                        <strong>Ask on-device AI</strong>
                        <small>It sends messages and updates your clock. No extra confirm.</small>
                    </div>
                </div>
            </template>
            <AgentAsk :heading="false" @close="agentOpen = false" />
        </Dialog>
    </div>

    <div v-else-if="unreachable" class="boot-screen" role="status">
        <BrandMark size="lg" />
        <strong>SmackChat is not answering</strong>
        <span>You are still signed in. It tries again by itself, a little later each time.</span>
        <Button label="Try now" icon="pi pi-refresh" size="small" severity="secondary" :loading="retrying" @click="load(route.params.slug)" />
    </div>

    <div v-else class="boot-screen">
        <BrandMark size="boot" />
        <strong>Opening {{ route.params.slug || 'your workspace' }}</strong>
        <span>Warming up the floor clock…</span>
    </div>
</template>
