<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import BrandMark from '@/components/BrandMark.vue';
import CommandPalette from '@/components/CommandPalette.vue';
import AgentAsk from '@/components/AgentAsk.vue';
import AssistantFloat from '@/components/AssistantFloat.vue';
import WorkspaceNav from '@/components/WorkspaceNav.vue';
import AccessDialog from '@/components/frame/AccessDialog.vue';
import NewChannelDialog from '@/components/frame/NewChannelDialog.vue';
import NewMessageDialog from '@/components/frame/NewMessageDialog.vue';
import ShortcutsDialog from '@/components/frame/ShortcutsDialog.vue';
import ThemeDialog from '@/components/frame/ThemeDialog.vue';
import TopBar from '@/components/frame/TopBar.vue';
import WelcomeDialog from '@/components/frame/WelcomeDialog.vue';
import WorkspacesDialog from '@/components/frame/WorkspacesDialog.vue';
import { isAnotherPage } from '@/lib/frame';
import { TIME } from '@/lib/motion';
import { noticeKind } from '@/lib/notices';
import { placeNeeds } from '@/lib/place';
import { createPoll, retryWait, spread } from '@/lib/poll';
import { welcomeDue } from '@/lib/welcome';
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
// Which of the dialogs of the frame is open: channel, dm, workspaces, shortcuts.
const dialog = ref('');
const permissionsOpen = ref(false);
const welcomeOpen = ref(false);
const agentOpen = ref(false);
const permissionsBusy = ref(false);
const stage = ref(null);
// Any request keeps someone shown as online, so this is for a tab that is not asking for anything.
const heartbeat = createPoll(() => api.post('/heartbeat'), () => 120000);
let permissionsAsked = false;

// A new view for every conversation. One that is reused shows the last chat under the next one's name.
const conversation = computed(() => {
    if (route.params.channel) return `${route.params.slug}/${route.params.channel}`;
    // The assistant's own conversations share one view: an answer arrives while its address changes.
    return route.meta.assistant ? `${route.params.slug}/assistant` : undefined;
});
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
    // One thing at a time: what the device has to allow is asked once the welcome is closed.
    if (welcomeDue(auth.user, route.query)) welcomeOpen.value = true;
    else await maybeAskPermissions();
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

/** However it is closed, it was seen. `then` is where someone goes from it. */
function closeWelcome(then = maybeAskPermissions) {
    if (!welcomeOpen.value) return;
    welcomeOpen.value = false;
    auth.sawWelcome();
    then();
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

watch(offLimits, (blocked) => {
    if (blocked) router.replace(`/w/${office.slug}`);
}, { immediate: true });

watch(() => route.fullPath, () => {
    navOpen.value = false;
});

/**
 * How a page arrives: it fades in, shortly. Only its opacity changes: anything that moved the stage
 * would move the thread too, which covers the screen on a phone from inside it.
 */
watch(() => route.path, (path, before) => {
    if (ui.still || !isAnotherPage({ path }, { path: before })) return;
    stage.value?.animate?.([{ opacity: 0 }, { opacity: 1 }], { duration: TIME.base * 1000, easing: 'cubic-bezier(0.2, 0.8, 0.2, 1)' });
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
        dialog.value = 'shortcuts';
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
</script>

<template>
    <div v-if="ready" class="app-shell">
        <aside class="app-sidebar">
            <WorkspaceNav @channel="dialog = 'channel'" @dm="dialog = 'dm'" @workspaces="dialog = 'workspaces'" @shortcuts="dialog = 'shortcuts'" @command="ui.openCommand()" />
        </aside>

        <div class="app-main">
            <TopBar @menu="navOpen = true" />
            <button v-if="showAlertBanner" type="button" class="alert-banner" @click="permissionsOpen = true">
                <i :class="locationMissing && !alertsMissing ? 'pi pi-map-marker' : 'pi pi-bell'" aria-hidden="true" />
                <span>{{ alertBannerText }}</span>
                <span class="alert-do">Turn on</span>
            </button>

            <main ref="stage" class="app-stage">
                <RouterView v-if="!offLimits" v-slot="{ Component }">
                    <component :is="Component" :key="conversation" />
                </RouterView>
            </main>
        </div>

        <Drawer v-model:visible="navOpen" position="left" class="nav-drawer">
            <template #container>
                <WorkspaceNav
                    @channel="dialog = 'channel'; navOpen = false"
                    @dm="dialog = 'dm'; navOpen = false"
                    @workspaces="dialog = 'workspaces'; navOpen = false"
                    @shortcuts="dialog = 'shortcuts'; navOpen = false"
                    @command="ui.openCommand(); navOpen = false"
                />
            </template>
        </Drawer>

        <NewChannelDialog :visible="dialog === 'channel'" @update:visible="dialog = ''" />
        <NewMessageDialog :visible="dialog === 'dm'" @update:visible="dialog = ''" />
        <WorkspacesDialog :visible="dialog === 'workspaces'" @update:visible="dialog = ''" />
        <ShortcutsDialog :visible="dialog === 'shortcuts'" @update:visible="dialog = ''" />
        <ThemeDialog v-model:visible="ui.themeOpen" />
        <AccessDialog v-model:visible="permissionsOpen" :items="permissionItems" :location="office.needsLocation" :busy="permissionsBusy" @allow="allowPermissions" />

        <WelcomeDialog :visible="welcomeOpen" :name="auth.user?.name.split(' ')[0]" @update:visible="closeWelcome()" @guide="closeWelcome(() => router.push(`/w/${office.slug}/guide`))" @theme="closeWelcome(() => { ui.themeOpen = true; })" />

        <CommandPalette @channel="dialog = 'channel'" @dm="dialog = 'dm'" @workspaces="dialog = 'workspaces'" @ask="agentOpen = true" />

        <AssistantFloat v-if="ui.preferences.assistantButton && office.workspace.assistant?.enabled && !route.meta.assistant" :key="office.slug" />

        <Dialog v-model:visible="agentOpen" modal :style="{ width: '28rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title"><div><strong>Ask on-device AI</strong><small>It sends messages and changes your shift without asking again.</small></div></div>
            </template>
            <AgentAsk :heading="false" @close="agentOpen = false" />
        </Dialog>
    </div>

    <div v-else-if="unreachable" class="boot-screen" role="status">
        <BrandMark size="lg" />
        <strong>SmackChat is not answering</strong>
        <span>You are still signed in. It tries again by itself, a little later each time.</span>
        <Button label="Try now" icon="pi pi-refresh" severity="secondary" :loading="retrying" @click="load(route.params.slug)" />
    </div>

    <div v-else class="boot-screen" role="status">
        <BrandMark size="boot" />
        <strong>Opening {{ route.params.slug || 'your workspace' }}</strong>
    </div>
</template>

<style scoped>
.alert-banner {
    display: flex;
    flex: none;
    align-items: center;
    gap: 10px;
    margin: 0 12px 10px 1px;
    min-height: 40px;
    padding: 6px 18px;
    border: 0;
    border-radius: 14px;
    background: var(--glass);
    box-shadow: var(--sheet);
    color: var(--text);
    text-align: left;
    cursor: pointer;
}

.alert-banner:hover { background: var(--tile); }
@media (max-width: 1080px) { .alert-banner { margin-inline: 12px; } }
.alert-banner:focus-visible { outline-offset: -2px; }
.alert-banner .pi { color: var(--muted); }

.alert-do {
    margin-left: auto;
    color: var(--primary);
    font-weight: 500;
    white-space: nowrap;
}
</style>
