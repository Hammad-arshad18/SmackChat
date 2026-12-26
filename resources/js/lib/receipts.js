/**
 * Who has seen what in a conversation. The server says how far each person has read:
 * `{ seen: [{ user_id, message_id }], hidden: [user_id] }`, or null when the viewer does not
 * share their own. `hidden` are the people who do not share theirs.
 */

/** A newer answer. A place told live may be ahead of an answer that was already on its way. */
export function mergeReceipts(known, next) {
    if (!next) return null;
    const places = new Map((known?.seen || []).map((place) => [place.user_id, place.message_id || 0]));

    return {
        hidden: next.hidden,
        seen: next.seen.map((place) => ({ ...place, message_id: Math.max(place.message_id || 0, places.get(place.user_id) || 0) || null })),
    };
}

/** Someone read further, told live. */
export function moveReceipt(known, { user_id: userId, message_id: messageId } = {}) {
    if (!known?.seen.some((place) => place.user_id === userId)) return known;

    return mergeReceipts(known, {
        hidden: known.hidden,
        seen: known.seen.map((place) => (place.user_id === userId ? { ...place, message_id: messageId } : place)),
    });
}

/** The people around one message: who saw it, who did not yet, and who does not say. */
export function readersOf(receipts, messageId) {
    const saw = (place) => (place.message_id || 0) >= messageId;
    const people = receipts?.seen || [];

    return {
        seen: people.filter(saw).map((place) => place.user_id),
        waiting: people.filter((place) => !saw(place)).map((place) => place.user_id),
        hidden: receipts?.hidden || [],
    };
}

/**
 * The words under the viewer's own messages, by message id. Only the newest one has them, and in
 * a direct message also the last one that was seen: what holds for it holds for those above.
 */
export function receiptLabels(receipts, messages, viewerId, isDm) {
    const labels = {};
    if (!receipts?.seen.length) return labels;

    const mine = messages.filter((message) => message.user?.id === viewerId && !message.deleted && !message.system_type);
    const newest = mine.at(-1);
    if (!newest) return labels;

    const { seen, waiting, hidden } = readersOf(receipts, newest.id);
    if (seen.length) {
        const everyone = !waiting.length && !hidden.length && seen.length > 1;
        labels[newest.id] = isDm ? 'Seen' : everyone ? 'Seen by everyone' : `Seen by ${seen.length}`;

        return labels;
    }

    // With an answer under it, "Sent" would only raise a question.
    if (newest === messages.at(-1)) labels[newest.id] = 'Sent';
    if (isDm) {
        const last = mine.findLast((message) => readersOf(receipts, message.id).seen.length);
        if (last) labels[last.id] = 'Seen';
    }

    return labels;
}
