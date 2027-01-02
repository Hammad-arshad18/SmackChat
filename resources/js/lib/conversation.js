import { shallowReactive } from 'vue';
import { keepMine } from './ballot.js';
import { mergeReceipts, moveReceipt } from './receipts.js';
import { createTimeline, merge } from './timeline.js';

/**
 * One conversation as this browser knows it: its messages, the open thread, and
 * how to catch up. It knows nothing about the page that draws it.
 *
 * `fetch(params)` asks the messages endpoint, `reveal(message)` opens a sealed
 * message, `viewerId()` is the person looking.
 */
export function createConversation({ fetch, reveal, viewerId }) {
    const state = shallowReactive({ thread: null, firstUnreadId: null, receipts: null });
    const listeners = new Set();
    /** The server's clock at the last answer that covered everything. */
    let synced = null;
    let syncing = null;
    /** The newest message this person has had on the screen. */
    let readTo = 0;

    async function read(params) {
        const data = await fetch(params);

        return { ...data, messages: await Promise.all((data.messages || []).map(reveal)) };
    }

    // `peek`: the page says itself what was read.
    const roots = createTimeline((params) => read({ ...params, peek: 1 }));

    async function show(params = {}) {
        const first = !roots.state.ready;
        const data = await roots.show(params);
        if (!data) return null;
        // Older than what `sync` knows is fine: it then hears some things twice.
        if (first || !synced) synced = data.synced_at;
        if (first) state.firstUnreadId = data.first_unread_id ?? null;
        state.receipts = mergeReceipts(state.receipts, data.receipts);

        return data;
    }

    /**
     * Everything that changed since the last look: new, edited and deleted messages, reactions
     * and reply counts. Answers with the messages that were new here.
     */
    function sync() {
        syncing ??= catchUp().finally(() => { syncing = null; });

        return syncing;
    }

    async function catchUp() {
        if (!roots.state.ready) {
            await show();

            return [];
        }

        let data;
        try {
            data = await read({ since: synced });
        } catch (error) {
            // Not theirs to read any more.
            if ([403, 404].includes(error?.response?.status)) clear();
            throw error;
        }

        state.receipts = mergeReceipts(state.receipts, data.receipts);

        if (data.reset) {
            const { items, hasNewer } = roots.state;
            // Someone reading old messages stays there.
            await roots.show(hasNewer ? { focus: items[Math.floor(items.length / 2)].ref } : {});
            await state.thread?.timeline.show();
            // Only now: had one of those failed, the next look must hear `reset` again.
            synced = data.synced_at;

            return [];
        }

        synced = data.synced_at;

        return data.messages.filter((message) => settle(message) === 'added');
    }

    /**
     * What Ably or this browser's own request says. A broadcast was written for the person who
     * acted, so whose reactions are "mine" is taken from what is known here.
     */
    function receive(payload, { own = false } = {}) {
        const { message, parent } = payload || {};
        if (!message) return;

        if (parent) {
            const known = roots.find(parent.id);
            const counts = { reply_count: parent.reply_count, last_reply_at: parent.last_reply_at };
            if (known) roots.put({ ...known, ...counts });
            if (state.thread?.parent.id === parent.id) setParent({ ...state.thread.parent, ...counts });
        }

        if (own) {
            settle(message);

            return;
        }
        const known = message.poll ? { ...message, poll: keepMine(find(message.id)?.poll, message.poll) } : message;
        settle(payload.actor_id === viewerId() ? known : withMyReactions(known));
    }

    function withMyReactions(message) {
        const known = find(message.id);
        const mine = new Set((known?.reactions || []).filter((reaction) => reaction.mine).map((reaction) => reaction.emoji));

        return {
            ...message,
            reactions: (message.reactions || []).map((reaction) => ({ ...reaction, mine: mine.has(reaction.emoji) })),
        };
    }

    function settle(message) {
        const thread = state.thread;
        let result = 'outside';

        if (!message.parent_id) {
            result = roots.put(message);
            if (thread?.parent.id === message.id) setParent(merge(thread.parent, message));
        } else if (thread?.parent.id === message.parent_id) {
            result = thread.timeline.put(message);
        }

        if (result !== 'changed') listeners.forEach((listen) => listen(message, result));

        return result;
    }

    function setParent(parent) {
        state.thread = { ...state.thread, parent };
    }

    /**
     * The messages of a period, for a summary: read beside what is on the screen, which stays as it is. The
     * newest come first, and no more is asked for once there are `most`, or `stopped` says that nobody waits for it. `more` says that older ones were left out.
     */
    async function period(span, { most = Infinity, stopped = () => false } = {}) {
        let messages = [];
        let more = true;
        while (more && messages.length < most && !stopped()) {
            const data = await read({ ...span, peek: 1, ...(messages.length ? { before: messages[0].id } : {}) });
            messages = [...data.messages, ...messages];
            more = Boolean(data.has_more) && data.messages.length > 0;
        }

        return { messages, more };
    }

    /** Every thread has a timeline of its own, so a slow answer cannot land in the one opened next. */
    function openThread(parent, params = {}) {
        if (state.thread?.parent.id !== parent.id) {
            state.thread = { parent, timeline: createTimeline((page) => read({ ...page, parent_id: parent.id })) };
        }

        const { timeline } = state.thread;

        return timeline.state.ready && !params.focus ? Promise.resolve(null) : timeline.show(params);
    }

    function closeThread() {
        state.thread = null;
    }

    function find(id) {
        const { thread } = state;

        return roots.find(id) || thread?.timeline.find(id) || (thread?.parent.id === id ? thread.parent : null);
    }

    function locked() {
        const { thread } = state;

        return Boolean(thread?.parent.locked) || [roots, thread?.timeline].some((timeline) => timeline?.state.items.some((message) => message.locked));
    }

    /** Tries the messages again that this device had no key for. */
    async function unlock() {
        const { thread } = state;

        for (const timeline of [roots, thread?.timeline]) {
            const waiting = timeline?.state.items.filter((message) => message.locked) || [];
            if (waiting.length) timeline.replace((await Promise.all(waiting.map(reveal))).filter((message) => !message.locked));
        }

        if (thread?.parent.locked) {
            const parent = await reveal(thread.parent);
            if (state.thread?.parent.id === parent.id && !parent.locked) setParent(parent);
        }
    }

    /** The person comes back to a conversation that was kept. */
    function reopen() {
        if (!readTo) return;
        const waiting = roots.state.items.find((message) => message.id > readTo && message.user?.id !== viewerId() && !message.deleted);
        state.firstUnreadId = waiting?.id ?? null;
    }

    /** Someone else read further, told live. */
    function receiveRead(place) {
        state.receipts = moveReceipt(state.receipts, place);
    }

    /** True when there was something to mark. */
    function markRead() {
        const newest = roots.state.items.at(-1)?.id || 0;
        if (newest <= readTo) return false;
        readTo = newest;

        return true;
    }

    /** `listen(message, result)` hears every message that is not a change to one already shown. */
    function onArrival(listen) {
        listeners.add(listen);

        return () => listeners.delete(listen);
    }

    function clear() {
        roots.clear();
        roots.state.failed = true;
        Object.assign(state, { thread: null, firstUnreadId: null, receipts: null });
        synced = null;
        readTo = 0;
    }

    return { state, roots, show, sync, period, receive, receiveRead, openThread, closeThread, find, locked, unlock, reopen, markRead, readTo: () => readTo, onArrival, clear };
}
