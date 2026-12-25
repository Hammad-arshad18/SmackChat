import { computed, reactive } from 'vue';
import api, { ensureCsrf } from '@/api';
import { deliverMessage } from '@/conversations';
import { revealMessage, sealDocument } from '@/e2e';
import { createOutbox } from '@/lib/outbox';
import { createPoll } from '@/lib/poll';

/**
 * What this person sent and the server does not have yet. Kept in this browser like a draft,
 * one list for each person, and sent by itself when the connection is back.
 */
const PREFIX = 'smack.outbox.';
const LOCK = 'smack-outbox';
/** A request the network swallowed must not hold up the rest. */
const GIVE_UP_AFTER = 30000;

let active = null;
const shown = reactive({ outbox: null });

function storageFor(userId) {
    const name = `${PREFIX}${userId}`;
    // Private mode, or full: the list then lasts as long as this tab.
    let broken = false;

    return {
        read(fallback = []) {
            if (broken) return fallback;
            try {
                return JSON.parse(localStorage.getItem(name) || '[]');
            } catch {
                return fallback;
            }
        },
        write(items) {
            try {
                if (items.length) localStorage.setItem(name, JSON.stringify(items));
                else localStorage.removeItem(name);
                broken = false;
            } catch {
                broken = true;
            }
        },
    };
}

/** `office` is the store, `onRefused(item)` tells the person. */
export function startOutbox(office, userId, onRefused) {
    stopOutbox();

    const outbox = createOutbox({
        storage: storageFor(userId),
        mine: (item) => item.slug === office.slug,
        alone: (work) => (navigator.locks ? navigator.locks.request(LOCK, work) : work()),
        async deliver(item) {
            const channel = office.channels.find((entry) => entry.id === item.channelId);
            if (!channel) throw Object.assign(new Error('You can no longer open this conversation.'), { refused: true });

            const sealed = await sealDocument(office, channel, item.document);
            try {
                const { data } = await api.post(`/workspaces/${item.slug}/channels/${channel.slug}/messages`, {
                    sealed,
                    client_id: item.id,
                    parent_id: item.parentId,
                    attachment_ids: item.attachments.map((file) => file.id),
                }, { timeout: GIVE_UP_AFTER });

                return data;
            } catch (error) {
                // The page was open so long that its session token ran out.
                if (error?.response?.status === 419) await ensureCsrf().catch(() => {});
                throw error;
            }
        },
        async delivered(item, answer) {
            const message = await revealMessage(office, answer.message);
            deliverMessage(office, userId, { ...answer, message }, { own: true });
            office.noteLatest(message);
        },
        refused: onRefused,
    });

    const poll = createPoll(outbox.flush, () => (outbox.state.items.some((item) => !item.error && item.slug === office.slug) ? 15000 : null));
    const kick = () => { outbox.flush().catch(() => {}).finally(() => poll.retime()); };
    const onLive = (event) => { if (event.detail?.live) kick(); };
    const onStorage = (event) => { if (event.key === `${PREFIX}${userId}`) outbox.reload(); };
    window.addEventListener('online', kick);
    window.addEventListener('smack-live', onLive);
    window.addEventListener('smack-keys', kick);
    window.addEventListener('storage', onStorage);
    poll.start();
    kick();

    active = {
        outbox,
        kick,
        stop() {
            poll.stop();
            window.removeEventListener('online', kick);
            window.removeEventListener('smack-live', onLive);
            window.removeEventListener('smack-keys', kick);
            window.removeEventListener('storage', onStorage);
        },
    };
    shown.outbox = outbox.state;
}

export function stopOutbox() {
    active?.stop();
    active = null;
    shown.outbox = null;
}

export function sendMessage({ slug, channelId, parentId = null, document, attachments = [] }) {
    active.outbox.add({ id: crypto.randomUUID(), slug, channelId, parentId, document, attachments, createdAt: new Date().toISOString() });
    active.kick();
}

export function retryMessage(id) {
    active.outbox.retry(id);
    active.kick();
}

/** Its files were never part of a message, so they go as well. */
export function discardMessage(item) {
    active.outbox.remove(item.id);
    item.attachments.forEach((file) => api.delete(`/attachments/${file.ref}`).catch(() => {}));
}

/** What is on its way in one conversation, or in one of its threads. */
export function usePending(channelId, parentId = () => null) {
    return computed(() => (shown.outbox?.items || [])
        .filter((item) => item.channelId === channelId() && item.parentId === parentId())
        .map((item) => ({ ...item, sending: shown.outbox.sending === item.id })));
}

export const unsentCount = () => active?.outbox.state.items.length || 0;

export function forgetOutbox(userId) {
    stopOutbox();
    storageFor(userId).write([]);
}
