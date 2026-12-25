import { shallowReactive } from 'vue';

/**
 * Messages on their way. Each is kept until the server has it, or until the person deletes it.
 * The server knows a message by `id` (`client_id` there), so sending one twice posts it once.
 *
 * `storage` reads and writes the list, `mine(item)` says whether it can be sent from here now,
 * `deliver(item)` sends it, `delivered(item, answer)` and `refused(item)` hear how that went.
 * `alone(work)` keeps other tabs from sending the same list at the same time.
 */
export function createOutbox({ storage, mine, deliver, delivered, refused = () => {}, alone = (work) => work() }) {
    const state = shallowReactive({ items: storage.read(), sending: null });
    let running = null;
    let again = false;

    function change(update) {
        // Another tab may have changed the list since.
        state.items = update(storage.read(state.items));
        storage.write(state.items);
    }

    function add(item) {
        change((items) => [...items, { ...item, error: '' }]);
    }

    function remove(id) {
        change((items) => items.filter((item) => item.id !== id));
    }

    function mark(id, marks) {
        change((items) => items.map((item) => (item.id === id ? { ...item, ...marks } : item)));
    }

    /** Sends what waits, oldest first. Rejects when something still has to wait. */
    function flush() {
        if (running) {
            again = true;

            return running;
        }

        running = alone(sendAll).finally(() => { running = null; });

        return running;
    }

    async function sendAll() {
        // A conversation whose key is not here yet holds up its own messages, not the others.
        const held = new Set();
        let problem = null;

        do {
            again = false;
            for (;;) {
                state.items = storage.read(state.items);
                const item = state.items.find((entry) => !entry.error && !held.has(entry.channelId) && mine(entry));
                if (!item) break;

                state.sending = item.id;
                // From here on it may be posted, even when no answer comes back.
                mark(item.id, { tried: true });
                try {
                    const answer = await deliver(item);
                    await delivered(item, answer);
                    remove(item.id);
                } catch (error) {
                    const reason = refusal(error);
                    if (reason) {
                        mark(item.id, { error: reason });
                        refused({ ...item, error: reason });
                    } else {
                        problem = error;
                        held.add(item.channelId);
                        // No answer at all: the others would not get through either.
                        if (error?.request && !error.response) throw error;
                    }
                } finally {
                    state.sending = null;
                }
            }
        } while (again);

        if (problem) throw problem;
    }

    function reload() {
        state.items = storage.read(state.items);
    }

    return { state, add, remove, retry: (id) => mark(id, { error: '' }), flush, reload };
}

/**
 * Why the server will never take this message, or '' when it may still. Only SmackChat's own answer
 * counts: a page from the host in front of it, a lost connection and a busy server all pass.
 */
export function refusal(error) {
    if (error?.refused) return error.message;
    const { status, data } = error?.response || {};
    // Laravel's own words for this name a class.
    if (status === 404 && typeof data?.message === 'string') return 'This conversation is no longer here.';
    if (![400, 403, 409, 413, 422].includes(status) || typeof data?.message !== 'string') return '';

    return Object.values(data.errors || {})[0]?.[0] || data.message;
}
