<script setup>
/**
 * A call: the card in the corner, its dark stage once there is a picture, folded and full screen, and
 * who is calling (CallRing.vue). Everything about the connection is in stores/calls.js.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { useToast } from '@/toast';
import CallAudio from '@/components/CallAudio.vue';
import CallRing from '@/components/CallRing.vue';
import CallVideo from '@/components/CallVideo.vue';
import { unlockAudio } from '@/lib/ringtone';
import { useAuthStore } from '@/stores/auth';
import { useCallStore } from '@/stores/calls';
import { useOfficeStore } from '@/stores/office';

const calls = useCallStore();
const office = useOfficeStore();
const route = useRoute();
const auth = useAuthStore();
const toast = useToast();

const dock = ref(null);
const expanded = ref(false);
// Folds the dock down to its title and buttons so the chat stays usable.
const minimized = ref(false);
const soundBlocked = ref(false);
const pinned = ref(null);
const manualPin = ref(false);
// Phones (and some desktop browsers) cannot share a screen at all.
const canShare = typeof navigator !== 'undefined' && Boolean(navigator.mediaDevices?.getDisplayMedia);
let dockObserver = null;
let baseTitle = '';
let titleTimer = null;
let titleFlip = false;
let lastTitle = '';
let notification = null;
let ringTag = '';

const timer = computed(() => {
    const total = calls.elapsed;
    const minutes = String(Math.floor(total / 60)).padStart(2, '0');
    const seconds = String(total % 60).padStart(2, '0');

    return `${minutes}:${seconds}`;
});

const activeCall = computed(() => calls.call || calls.incoming);
const isDm = computed(() => activeCall.value?.channel_type === 'dm');
const noun = computed(() => (isDm.value ? 'call' : 'huddle'));
const kindLabel = computed(() => (activeCall.value?.kind === 'video' ? 'video' : 'voice'));
const caller = computed(() => {
    const target = calls.incoming;

    if (!target) {
        return null;
    }

    return target.participants?.find((person) => person.user_id === target.started_by)
        || target.participants?.[0]
        || null;
});
const ringName = computed(() => caller.value?.name || calls.incoming?.channel_label || 'A teammate');
const ringIcon = computed(() => (kindLabel.value === 'video' ? 'pi pi-video' : 'pi pi-phone'));
// The same words the call push uses, so the screen and the notification match.
const ringLine = computed(() => (isDm.value
    ? `Incoming ${kindLabel.value} call`
    : `Huddle in #${calls.incoming?.channel_label || 'channel'}`));
const remoteList = computed(() => calls.others);
const waiting = computed(() => calls.outgoing && remoteList.value.length === 0);
const localVideo = computed(() => Boolean(calls.localStream?.getVideoTracks?.().length));
const hasVideo = computed(() => localVideo.value || remoteList.value.some((person) => remoteVideo(person.user_id)));
const waitingName = computed(() => {
    if (isDm.value) {
        return calls.call?.channel_label || remoteList.value[0]?.name || 'them';
    }

    return calls.call?.channel_label || 'the channel';
});
const outgoingLabel = computed(() => (isDm.value ? `Calling ${waitingName.value}…` : `Ringing ${waitingName.value}…`));
const status = computed(() => {
    if (calls.outgoing) {
        return { text: 'Ringing…', timer: false };
    }

    if (calls.connection === 'failed') {
        return { text: 'Reconnecting…', timer: false };
    }

    if (calls.connection === 'connecting') {
        return { text: 'Connecting…', timer: false };
    }

    return { text: timer.value, timer: true };
});

const tiles = computed(() => [
    {
        id: 'me',
        name: 'You',
        local: true,
        video: localVideo.value,
        share: calls.sharing,
        stream: calls.localStream,
        person: auth.user,
    },
    ...remoteList.value.map((person) => ({
        id: person.user_id,
        name: person.name,
        local: false,
        video: remoteVideo(person.user_id),
        share: Boolean(calls.remoteSharing?.[person.user_id]),
        stream: calls.remoteStreams[person.user_id],
        person: personFor(person.user_id),
    })),
]);
const sharer = computed(() => tiles.value.find((tile) => tile.share) || null);
const stageMode = computed(() => expanded.value || hasVideo.value || Boolean(sharer.value));
const focusTile = computed(() => {
    if (manualPin.value) {
        return tiles.value.find((tile) => tile.id === pinned.value) || null;
    }

    if (sharer.value) {
        return sharer.value;
    }

    if (!stageMode.value) {
        return null;
    }

    return tiles.value.find((tile) => !tile.local && tile.video)
        || tiles.value.find((tile) => tile.video)
        || null;
});
const orderedTiles = computed(() => {
    const focus = focusTile.value;

    if (!focus) {
        return tiles.value;
    }

    return [focus, ...tiles.value.filter((tile) => tile.id !== focus.id)];
});
// Two people: the other person fills the stage and you sit in a corner.
const duo = computed(() => Boolean(focusTile.value) && tiles.value.length === 2);
const showPins = computed(() => tiles.value.length > 2);

function togglePin(id) {
    if (manualPin.value && pinned.value === id) {
        manualPin.value = false;
        pinned.value = null;

        return;
    }

    pinned.value = id;
    manualPin.value = true;
}

/**
 * Tapping a small tile brings that person to the front. With two people it
 * swaps who is large.
 */
function focusOn(tile) {
    if (focusTile.value && focusTile.value.id !== tile.id) {
        togglePin(tile.id);
    }
}

watch(sharer, (tile) => {
    // Open up for someone else's screen, not for your own: a full-screen
    // call would cover the very thing you are sharing.
    if (tile && !tile.local) {
        expanded.value = true;
        minimized.value = false;
    }
});

function remoteVideo(userId) {
    // Camera off: show the avatar, not the frozen last frame.
    if (calls.remoteCamera?.[userId] === false && !calls.remoteSharing?.[userId]) {
        return false;
    }

    const tracks = calls.remoteStreams[userId]?.getVideoTracks?.() || [];

    return tracks.some((track) => track.readyState === 'live' && track.enabled && !track.muted);
}

function personFor(userId) {
    return calls.participants.find((person) => person.user_id === userId) || { user_id: userId, name: 'Teammate' };
}

async function pumpAudio() {
    const media = [...document.querySelectorAll('.call-dock audio')]
        .filter((node) => node.srcObject?.getAudioTracks?.().length);

    if (!media.length) {
        soundBlocked.value = false;

        return;
    }

    const results = await Promise.allSettled(media.map((node) => node.play()));
    soundBlocked.value = results.some((result) => result.status === 'rejected'
        && result.reason?.name !== 'AbortError');
}

watch(() => calls.remoteAudio, () => {
    nextTick(pumpAudio);
    setTimeout(pumpAudio, 900);
});

function onNotice(event) {
    toast.add({
        severity: 'secondary',
        summary: 'Calls',
        detail: event.detail?.message || '',
        life: 4000,
    });
}

/**
 * Ring through the system when nobody is looking at the app: a tab in the
 * background, or a window behind another one. It uses the same tag and data
 * as the call push, so the two never stack and a tap is handled the same way.
 */
async function notifyIncoming(payload) {
    await closeNotification();

    if (!payload || typeof Notification === 'undefined' || Notification.permission !== 'granted') {
        return;
    }

    if (document.visibilityState === 'visible' && document.hasFocus()) {
        return;
    }

    // The caller is the headline, as on a phone.
    const title = ringName.value;
    const body = ringLine.value;
    const tag = `smack-call-${payload.id}`;
    const data = {
        url: `/w/${office.slug}/c/${payload.channel_slug}?call=${payload.id}`,
        call_id: payload.id,
        workspace: office.slug,
        kind: 'call',
    };
    ringTag = tag;

    try {
        const registration = await navigator.serviceWorker?.getRegistration('/');

        if (registration?.showNotification) {
            const open = await registration.getNotifications({ tag });

            // The push got here first, or the ring was answered meanwhile.
            if (open.length || calls.incoming?.id !== payload.id) {
                return;
            }

            const icon = `${window.location.origin}/icons/smack-192.png`;

            await registration.showNotification(title, {
                body,
                tag,
                data,
                icon,
                badge: icon,
                requireInteraction: true,
                renotify: true,
                vibrate: [600, 300, 600, 300, 600],
                actions: [
                    { action: 'answer', title: 'Answer' },
                    { action: 'decline', title: 'Decline' },
                ],
            }).catch(() => registration.showNotification(title, { body, tag, data }));

            return;
        }
    } catch {
        /* fall through to the page notification */
    }

    try {
        notification = new Notification(title, { body, tag, requireInteraction: true });
        notification.onclick = () => {
            window.focus();
            notification?.close();
            notification = null;
        };
    } catch {
        /* notifications are a bonus, the in-app ring is the source of truth */
    }
}

async function closeNotification() {
    try {
        notification?.close();
    } catch {
        /* already gone */
    }

    notification = null;

    const tag = ringTag;
    ringTag = '';

    if (!tag) {
        return;
    }

    try {
        const registration = await navigator.serviceWorker?.getRegistration('/');
        const open = await registration?.getNotifications({ tag }) || [];

        // Leave a "Missed call" that replaced the ring where it is.
        open.filter((item) => item.data?.kind === 'call').forEach((item) => item.close());
    } catch {
        /* nothing to close */
    }
}

function restoreTitle() {
    clearInterval(titleTimer);
    titleTimer = null;

    // Only undo a title we wrote, never a title the router set meanwhile.
    if (lastTitle && document.title === lastTitle) {
        document.title = baseTitle || 'SmackChat';
    }

    lastTitle = '';
}

function ringTitle(payload) {
    if (!payload) {
        restoreTitle();

        return;
    }

    baseTitle = document.title;
    titleFlip = false;
    clearInterval(titleTimer);
    lastTitle = `📞 Incoming ${kindLabel.value} ${noun.value}`;
    document.title = lastTitle;
    titleTimer = setInterval(() => {
        titleFlip = !titleFlip;
        lastTitle = titleFlip ? `📞 ${caller.value?.name || 'Incoming call'}` : `Incoming ${noun.value} · SmackChat`;
        document.title = lastTitle;
    }, 1600);
}

/**
 * Publish the dock's height so the chat can keep its composer above a docked
 * call on a phone instead of hiding Send under it.
 */
function trackDockHeight(node) {
    dockObserver?.disconnect();
    dockObserver = null;
    const root = document.documentElement;

    if (!node || typeof ResizeObserver === 'undefined') {
        root.style.removeProperty('--call-dock-h');

        return;
    }

    dockObserver = new ResizeObserver(() => {
        root.style.setProperty('--call-dock-h', `${Math.ceil(node.getBoundingClientRect().height)}px`);
    });
    dockObserver.observe(node);
}

watch(dock, trackDockHeight);

watch(() => calls.incoming, (payload) => {
    ringTitle(payload);
    notifyIncoming(payload);
});

watch(() => calls.inCall, (active) => {
    minimized.value = false;
    soundBlocked.value = false;

    if (!active) {
        pinned.value = null;
        manualPin.value = false;
        collapse();
    }
});

function onFullscreenChange() {
    if (!document.fullscreenElement && expanded.value) {
        expanded.value = false;
    }
}

async function toggleExpanded() {
    if (expanded.value) {
        collapse();

        return;
    }

    expanded.value = true;
    minimized.value = false;

    try {
        if (document.fullscreenEnabled && dock.value && !document.fullscreenElement) {
            await dock.value.requestFullscreen({ navigationUI: 'hide' });
        }
    } catch {
        /* the in-app full screen still works */
    }
}

async function collapse() {
    expanded.value = false;

    if (document.fullscreenElement) {
        try {
            await document.exitFullscreen();
        } catch {
            /* already out */
        }
    }
}

onMounted(() => {
    window.addEventListener('smack-call-notice', onNotice);
    window.addEventListener('pointerdown', unlockAudio, { once: true });
    document.addEventListener('fullscreenchange', onFullscreenChange);
    calls.attach();
});

onBeforeUnmount(() => {
    window.removeEventListener('smack-call-notice', onNotice);
    window.removeEventListener('pointerdown', unlockAudio);
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    restoreTitle();
    closeNotification();
    trackDockHeight(null);
    calls.detach();
});

watch(() => route.query.call, (id) => {
    if (id) {
        calls.joinFromLink();
    }
});

watch(() => office.slug, async (slug) => {
    calls.detach();
    collapse();

    if (slug) {
        await nextTick();
        calls.attach();
    }
});
</script>

<template>
    <!-- A stage is dark in both themes, so it takes the dark values of every colour with it. -->
    <div
        v-if="calls.inCall"
        ref="dock"
        class="call-dock floats"
        :class="{ expanded, stage: stageMode, minimized: minimized && !expanded, duo, 'app-dark': stageMode }"
        role="dialog"
        :aria-label="`${kindLabel} ${noun}`"
    >
        <header>
            <div class="call-name">
                <strong>{{ calls.call.channel_label || 'Call' }}</strong>
                <small>{{ kindLabel }} {{ noun }}</small>
            </div>
            <span class="call-status" :class="{ waits: !status.timer }" aria-live="polite">{{ status.text }}</span>
            <Button
                v-if="!expanded"
                :icon="minimized ? 'pi pi-chevron-up' : 'pi pi-chevron-down'"
                text
                size="small"
                :aria-label="minimized ? `Show the ${noun}` : `Minimize the ${noun}`"
                v-tooltip.bottom="minimized ? 'Show' : 'Minimize'"
                @click="minimized = !minimized"
            />
            <Button
                :icon="expanded ? 'pi pi-window-minimize' : 'pi pi-expand'"
                text
                size="small"
                :aria-label="expanded ? 'Exit full screen' : 'Full screen'"
                v-tooltip.bottom="expanded ? 'Exit full screen' : 'Full screen'"
                @click="toggleExpanded"
            />
        </header>

        <div class="call-stage" :class="{ outgoing: waiting, 'has-pin': Boolean(focusTile) && !waiting }" @pointerdown="pumpAudio">
            <div v-if="waiting" class="call-outgoing">
                <span class="call-outgoing-mark"><i class="pi pi-phone" aria-hidden="true" /></span>
                <strong>{{ outgoingLabel }}</strong>
                <small>Waiting for an answer</small>
            </div>

            <template v-else>
                <div
                    v-for="tile in orderedTiles"
                    :key="tile.id"
                    class="call-tile"
                    :class="{ pinned: focusTile?.id === tile.id, film: focusTile && focusTile.id !== tile.id }"
                    @click="focusOn(tile)"
                >
                    <!-- Picture only. Voices play from the sinks below. -->
                    <CallVideo
                        v-if="tile.stream && tile.video"
                        :stream="tile.stream"
                        muted
                        :mirror="tile.local && calls.cameraOn && !calls.sharing"
                        :fit="tile.share ? 'contain' : 'cover'"
                    />
                    <PersonAvatar v-else :person="tile.person" :name="tile.name" size="xlarge" />
                    <button
                        v-if="showPins"
                        type="button"
                        class="call-pin"
                        :class="{ active: manualPin && pinned === tile.id }"
                        :aria-label="manualPin && pinned === tile.id ? `Unpin ${tile.name}` : `Pin ${tile.name}`"
                        @click.stop="togglePin(tile.id)"
                    >
                        <i class="pi pi-thumbtack" />
                    </button>
                    <span class="call-tile-name">
                        <span>{{ tile.name }}</span>
                        <i v-if="tile.local && !calls.micOn" class="pi pi-microphone-slash" />
                        <em v-if="tile.share">Screen</em>
                    </span>
                </div>
            </template>

            <p v-if="calls.connection === 'failed' && !waiting" class="call-stage-note">Can't reach them yet. Still trying…</p>
        </div>

        <div class="call-sinks" aria-hidden="true">
            <CallAudio
                v-for="person in remoteList"
                :key="person.user_id"
                :stream="calls.remoteAudio[person.user_id] || null"
                @blocked="soundBlocked = true"
                @playing="pumpAudio"
            />
        </div>

        <button v-if="soundBlocked" type="button" class="call-sound" @click.stop="pumpAudio">
            <i class="pi pi-volume-up" /> Tap to hear the {{ noun }}
        </button>

        <footer>
            <Button
                :icon="calls.micOn ? 'pi pi-microphone' : 'pi pi-microphone-slash'"
                :severity="calls.micOn ? 'secondary' : 'danger'"
                :aria-label="calls.micOn ? 'Mute' : 'Unmute'"
                v-tooltip.top="calls.micOn ? 'Mute' : 'Unmute'"
                @click="calls.toggleMic()"
            />
            <Button
                :icon="calls.cameraOn ? 'pi pi-video' : 'pi pi-video-slash'"
                severity="secondary"
                :aria-label="calls.cameraOn ? 'Turn camera off' : 'Turn camera on'"
                v-tooltip.top="calls.cameraOn ? 'Camera off' : 'Camera on'"
                @click="calls.toggleCamera()"
            />
            <Button
                v-if="canShare"
                icon="pi pi-desktop"
                :severity="calls.sharing ? 'success' : 'secondary'"
                :aria-label="calls.sharing ? 'Stop sharing' : 'Share screen'"
                v-tooltip.top="calls.sharing ? 'Stop sharing' : 'Share screen'"
                @click="calls.toggleShare()"
            />
            <Button :label="calls.outgoing ? 'Cancel' : (isDm ? 'End' : 'Leave')" icon="pi pi-phone" severity="danger" class="call-leave" @click="calls.leave()" />
        </footer>
        <small class="call-plan">
            {{ calls.outgoing ? 'Free peer-to-peer ' + noun : (office.workspace?.calls?.group_enabled ? 'Group ' + noun : 'One-to-one free ' + noun) }}
        </small>
    </div>

    <CallRing
        v-if="calls.incoming && !calls.inCall"
        :person="caller"
        :name="ringName"
        :line="ringLine"
        :icon="ringIcon"
        :label="`Incoming ${kindLabel} ${noun} from ${ringName}`"
        :busy="calls.busy"
        @accept="calls.acceptIncoming()"
        @decline="calls.declineIncoming()"
    />
</template>

<style scoped>
.call-dock {
    /* The card, what the people are on, and each of them. On a stage these are the dark values. */
    --call-ground: var(--surface);
    --call-stage: var(--surface-2);
    --call-tile: var(--surface-3);
    /* Behind a name on a picture, which can have any colour. */
    --call-veil: color-mix(in srgb, var(--canvas) 72%, transparent);
    position: fixed;
    right: 20px;
    bottom: 20px;
    z-index: 70;
    display: flex;
    flex-direction: column;
    width: min(340px, calc(100vw - 24px));
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--call-ground);
    box-shadow: var(--float-high);
    color: var(--text);
}

.call-dock.stage { --call-stage: var(--side); }

.call-dock.stage:not(.expanded, .minimized) {
    width: min(560px, calc(100vw - 28px));
    height: min(64vh, 520px);
}

header {
    display: flex;
    flex: none;
    align-items: center;
    gap: 4px;
    padding: 8px 8px 8px 16px;
    border-bottom: 1px solid var(--line);
}

.minimized header { border-bottom: 0; }

.call-name {
    display: grid;
    flex: 1;
    min-width: 0;
}

.call-name strong {
    overflow: hidden;
    color: var(--ink);
    font-size: var(--type-md);
    text-overflow: ellipsis;
    white-space: nowrap;
}

small { color: var(--muted); }
.call-name small::first-letter { text-transform: uppercase; }

.call-status {
    padding: 0 6px;
    color: var(--ink);
    font-weight: 500;
    white-space: nowrap;
}

.call-status.waits {
    color: var(--muted);
    animation: call-pulse 2s ease-in-out infinite;
}

.call-stage {
    position: relative;
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(132px, 1fr));
    gap: 8px;
    max-height: 46vh;
    padding: 8px;
    overflow: auto;
    background: var(--call-stage);
}

.stage .call-stage {
    flex: 1;
    min-height: 0;
    max-height: none;
}

.minimized :is(.call-stage, .call-plan) { display: none; }

.call-tile {
    position: relative;
    display: grid;
    place-items: center;
    min-height: 132px;
    overflow: hidden;
    border-radius: var(--radius-sm);
    background: var(--call-tile);
}

/* Voices play from here; nothing to see. */
.call-sinks { display: none; }

/* One person in focus, everyone else in a strip under them. */
.call-stage.has-pin {
    grid-template-columns: repeat(auto-fill, minmax(120px, 1fr));
    grid-template-rows: minmax(0, 1fr);
    grid-auto-rows: 92px;
    align-content: stretch;
}

.has-pin .call-tile.pinned {
    grid-row: 1;
    grid-column: 1 / -1;
    min-height: 0;
}

.call-dock:not(.stage) .has-pin .call-tile.pinned { min-height: 180px; }

.has-pin .call-tile.film {
    height: 92px;
    min-height: 0;
    cursor: pointer;
}

/* Two people: the other person fills the stage and you sit in the corner. */
.duo .has-pin .call-tile.film {
    position: absolute;
    right: 16px;
    bottom: 16px;
    z-index: 3;
    width: clamp(96px, 26%, 200px);
    height: auto;
    aspect-ratio: 4 / 3;
    border: 1px solid var(--line-strong);
    box-shadow: var(--float);
}

.expanded .call-stage { padding: 16px; }

.expanded .call-stage:not(.has-pin, .outgoing) {
    grid-template-columns: repeat(auto-fit, minmax(200px, 320px));
    /* Or the rows shrink to what fits, and the tiles lie over each other. */
    grid-auto-rows: max-content;
    align-content: center;
    justify-content: center;
}

.expanded .call-stage:not(.has-pin) .call-tile { aspect-ratio: 4 / 3; }

.call-pin {
    position: absolute;
    top: 6px;
    right: 6px;
    z-index: 2;
    display: grid;
    place-items: center;
    width: 28px;
    height: 28px;
    border: 0;
    border-radius: var(--radius-sm);
    background: var(--call-veil);
    color: var(--ink);
    cursor: pointer;
}

.call-pin.active {
    background: var(--primary);
    color: var(--on-primary);
}

.call-tile-name,
.call-stage-note {
    position: absolute;
    z-index: 2;
    max-width: calc(100% - 12px);
    border-radius: var(--radius-xs);
    background: var(--call-veil);
    color: var(--ink);
    font-size: var(--type-sm);
    white-space: nowrap;
}

.call-tile-name {
    bottom: 6px;
    left: 6px;
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 2px 7px;
}

.call-tile-name > span {
    overflow: hidden;
    text-overflow: ellipsis;
}

.call-tile-name .pi {
    color: var(--danger);
    font-size: 13px;
}

.call-tile-name em {
    color: var(--muted);
    font-style: normal;
}

.call-stage-note {
    top: 12px;
    left: 50%;
    z-index: 4;
    padding: 5px 12px;
    overflow: hidden;
    text-overflow: ellipsis;
    transform: translateX(-50%);
}

.call-stage.outgoing {
    grid-template-columns: minmax(0, 1fr);
    place-items: center;
    min-height: 180px;
}

.call-outgoing {
    display: grid;
    justify-items: center;
    gap: 2px;
    padding: 20px 12px;
    text-align: center;
}

.call-outgoing strong {
    color: var(--ink);
    font-size: var(--type-md);
}

.call-outgoing-mark {
    position: relative;
    display: grid;
    place-items: center;
    width: 52px;
    height: 52px;
    margin-bottom: 12px;
    border-radius: 50%;
    background: var(--primary-soft);
    color: var(--primary);
    font-size: 20px;
}

.call-outgoing-mark::after {
    position: absolute;
    inset: -4px;
    border: 2px solid var(--bar);
    border-radius: 50%;
    animation: call-pulse 2s ease-in-out infinite;
    content: "";
}

.call-sound {
    display: flex;
    flex: none;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 10px 14px;
    border: 0;
    background: var(--primary);
    color: var(--on-primary);
    font-weight: 500;
    cursor: pointer;
}

.call-sound:hover { background: var(--primary-strong); }

footer {
    display: flex;
    flex: none;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 12px;
    border-top: 1px solid var(--line);
}

footer .p-button.p-component { height: 36px; }
footer .p-button.p-button-icon-only.p-component { width: 40px; }
.call-leave :deep(.pi-phone) { transform: rotate(135deg); }

.call-plan {
    flex: none;
    margin-top: -4px;
    padding: 0 12px 10px;
    text-align: center;
}

.call-dock.expanded {
    inset: 0;
    z-index: 120;
    width: auto;
    height: auto;
    border: 0;
    border-radius: 0;
}

.call-dock:fullscreen {
    inset: auto;
    width: 100%;
    height: 100%;
    border: 0;
    border-radius: 0;
}

@keyframes call-pulse {
    50% { opacity: 0.35; }
}

@media (max-width: 640px) {
    .call-dock,
    .call-dock.stage:not(.expanded, .minimized) {
        right: calc(8px + env(safe-area-inset-right));
        bottom: calc(8px + env(safe-area-inset-bottom));
        left: calc(8px + env(safe-area-inset-left));
        width: auto;
    }

    .call-dock.stage:not(.expanded, .minimized) { height: min(62dvh, 520px); }

    .call-dock.expanded {
        inset: 0;
        padding: env(safe-area-inset-top) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left);
    }

    .call-dock:not(.stage) .call-stage { max-height: 40vh; }
    .expanded .call-stage { padding: 8px; }
    .expanded .call-stage:not(.has-pin, .outgoing) { grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); }

    .call-stage.has-pin {
        grid-template-columns: repeat(auto-fill, minmax(96px, 1fr));
        grid-auto-rows: 76px;
    }

    .has-pin .call-tile.film { height: 76px; }

    .duo .has-pin .call-tile.film {
        right: 14px;
        bottom: 14px;
        height: auto;
    }

    footer .p-button.p-component,
    footer .p-button.p-button-icon-only.p-component {
        min-width: 48px;
        height: 48px;
    }

    .call-sound { padding: 14px; }
}

@media (pointer: coarse) {
    .call-pin {
        width: 40px;
        height: 40px;
    }
}
</style>
