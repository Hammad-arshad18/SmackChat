import { shallowReactive } from 'vue';

/**
 * The part of a conversation (or of a thread) that is loaded: an unbroken run of
 * messages in the order of their ids. `hasOlder` and `hasNewer` say what lies
 * outside it. A message is only ever shown in its own place: one that belongs
 * outside the run waits until that part is loaded.
 */
export function createTimeline(read) {
    const state = shallowReactive({
        items: [],
        hasOlder: false,
        hasNewer: false,
        ready: false,
        loading: false,
        failed: false,
        loadingOlder: false,
        loadingNewer: false,
        olderFailed: false,
        newerFailed: false,
    });
    // Counts the runs that were shown. An answer meant for an earlier one is dropped.
    let run = 0;
    // What came live while an answer that may not know it was on its way.
    let early = [];

    function takeEarly() {
        const waiting = early;
        early = [];
        waiting.forEach(place);
    }

    /** Replaces the run: the newest page, or what is around a message. Null when something else was shown meanwhile. */
    async function show(params = {}) {
        const mine = ++run;
        early = [];
        Object.assign(state, { loading: true, failed: false, loadingOlder: false, loadingNewer: false });

        try {
            const data = await read(params);
            if (mine !== run) return null;
            Object.assign(state, {
                items: data.messages,
                hasOlder: Boolean(data.has_more),
                hasNewer: Boolean(data.has_newer),
                ready: true,
                loading: false,
                olderFailed: false,
                newerFailed: false,
            });
            takeEarly();

            return data;
        } catch (error) {
            if (mine !== run) return null;
            Object.assign(state, { loading: false, failed: true });
            throw error;
        }
    }

    async function older() {
        if (!state.hasOlder || state.loadingOlder || state.loading || !state.items.length) return;
        const mine = run;
        Object.assign(state, { loadingOlder: true, olderFailed: false });

        try {
            const data = await read({ before: state.items[0].id });
            if (mine !== run) return;
            const known = new Set(state.items.map((message) => message.id));
            state.items = [...data.messages.filter((message) => !known.has(message.id)), ...state.items];
            state.hasOlder = Boolean(data.has_more);
        } catch {
            // Scrolling does not ask again by itself. The person can.
            if (mine === run) state.olderFailed = true;
        } finally {
            if (mine === run) state.loadingOlder = false;
        }
    }

    async function newer() {
        if (!state.hasNewer || state.loadingNewer || state.loading || !state.items.length) return;
        const mine = run;
        early = [];
        Object.assign(state, { loadingNewer: true, newerFailed: false });

        try {
            const data = await read({ after: state.items.at(-1).id });
            if (mine !== run) return;
            const known = new Set(state.items.map((message) => message.id));
            state.items = [...state.items, ...data.messages.filter((message) => !known.has(message.id))];
            state.hasNewer = Boolean(data.has_newer);
            state.loadingNewer = false;
            takeEarly();
        } catch {
            if (mine === run) state.newerFailed = true;
        } finally {
            if (mine === run) state.loadingNewer = false;
        }
    }

    function find(id) {
        return state.items.find((message) => message.id === id) || null;
    }

    /** A message that is new or has changed. Says what became of it: `added`, `changed` or `outside`. */
    function put(message) {
        if (state.loading || state.loadingNewer) early.push(message);

        return place(message);
    }

    function place(message) {
        const { items } = state;
        // Most messages are the newest, so look from the end.
        let at = items.length;
        while (at > 0 && items[at - 1].id > message.id) at -= 1;

        if (at > 0 && items[at - 1].id === message.id) {
            state.items = [...items.slice(0, at - 1), merge(items[at - 1], message), ...items.slice(at)];

            return 'changed';
        }

        const beyond = at === items.length ? state.hasNewer : at === 0 && state.hasOlder;
        if (!state.ready || beyond) return 'outside';
        state.items = [...items.slice(0, at), message, ...items.slice(at)];

        return 'added';
    }

    /** Puts another version of each message in place, like one that could be opened at last. */
    function replace(messages) {
        const next = new Map(messages.map((message) => [message.id, message]));
        state.items = state.items.map((message) => next.get(message.id) || message);
    }

    /** Lets go of the oldest part of a long run. It loads again when someone scrolls there. */
    function trim(limit) {
        if (state.hasNewer || state.loading || state.items.length <= limit) return;
        run += 1;
        Object.assign(state, { items: state.items.slice(-limit), hasOlder: true, loadingOlder: false });
    }

    function clear() {
        run += 1;
        early = [];
        Object.assign(state, { items: [], hasOlder: false, hasNewer: false, ready: false, loading: false, loadingOlder: false, loadingNewer: false });
    }

    return { state, show, older, newer, put, find, replace, trim, clear };
}

/** A newer version of a message. What it cannot say because this device could not open it stays as it was. */
export function merge(existing, incoming) {
    if (!existing) return incoming;
    if (incoming.deleted) return { ...existing, ...incoming, document: null, text: '', sealed: null };

    const same = !incoming.sealed || incoming.sealed === existing.sealed;

    return {
        ...existing,
        ...incoming,
        document: incoming.document || (same ? existing.document : null),
        text: incoming.text || (same ? existing.text : ''),
        excerpt: incoming.excerpt || (same ? existing.excerpt : null),
        sealed: incoming.sealed || existing.sealed,
        locked: Boolean(incoming.locked && !(same && existing.document)),
    };
}
