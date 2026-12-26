import api from '@/api';
import { revealMessage } from '@/e2e';
import { createConversation } from '@/lib/conversation';

/**
 * The conversations opened lately, so that going back to one shows it at once. Only in memory:
 * opened messages are not written to the disk. Each still catches up with the server when it is opened.
 */
const KEPT = 12;
const KEPT_MESSAGES = 80;
const opened = new Map();

const key = (userId, slug, channelSlug) => `${userId}/${slug}/${channelSlug}`;

export function openConversation(office, channelSlug, userId) {
    const slug = office.slug;
    const name = key(userId, slug, channelSlug);
    const conversation = opened.get(name) || createConversation({
        fetch: async (params) => (await api.get(`/workspaces/${slug}/channels/${channelSlug}/messages`, { params })).data,
        reveal: (message) => revealMessage(office, message),
        viewerId: () => userId,
    });

    // The one used longest ago is first in line to go.
    opened.delete(name);
    opened.set(name, conversation);
    if (opened.size > KEPT) opened.delete(opened.keys().next().value);

    return conversation;
}

/** The person left it. The newest part is enough to show it again. */
export function leaveConversation(conversation) {
    conversation.closeThread();
    conversation.roots.trim(KEPT_MESSAGES);
}

/** What came live goes to every conversation that is kept, not only to the one on the screen. */
export function deliverMessage(office, userId, payload, options) {
    const channel = office.channels.find((item) => item.id === payload?.message?.channel_id);
    if (channel) opened.get(key(userId, office.slug, channel.slug))?.receive(payload, options);
}

/** Someone read further in a direct message. */
export function deliverRead(office, userId, channelId, place) {
    const channel = office.channels.find((item) => item.id === channelId);
    if (channel) opened.get(key(userId, office.slug, channel.slug))?.receiveRead(place);
}

/** Lets go of the conversations of this workspace the person can no longer open. */
export function keepConversations(office, userId) {
    const allowed = new Set(office.channels.map((channel) => key(userId, office.slug, channel.slug)));
    [...opened.keys()]
        .filter((name) => name.startsWith(key(userId, office.slug, '')) && !allowed.has(name))
        .forEach((name) => opened.delete(name));
}

export function forgetConversations() {
    opened.clear();
}
