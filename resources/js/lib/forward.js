import { ballotOf } from './ballot.js';

/**
 * A message that is passed on to another conversation, without a browser or a server.
 *
 * It is a new message of whoever forwards it, sealed for its new conversation like any other:
 * `document.forwarded` says whose words they were, and the last block of `content` is a quote of them
 * that begins with a line naming the writer. An app that does not know forwards shows just that.
 * Nothing here is checked by the server, which reads none of it.
 */
export const NOTE_LENGTH = 2000;
/** Each conversation is a message, and its files are copied for it. */
export const MAX_TARGETS = 10;

const text = (value, marks) => ({ type: 'text', text: value, ...(marks ? { marks } : {}) });
const paragraph = (content) => ({ type: 'paragraph', content });
const isRef = (value) => typeof value === 'string' && value.startsWith('v1.');

/** Something was written in this block: an editor leaves an empty paragraph where there was nothing. */
const says = (node) => node?.type !== 'paragraph' || Boolean(node.content?.length);

/** Deleted, or still waiting for its key: there is nothing to pass on. */
export function canForward(message) {
    return Boolean(message && !message.deleted && !message.locked && (message.document || message.attachments?.length));
}

/** A poll is passed on as what it asked. People vote where it was asked. */
function wordsOf(message) {
    const ballot = ballotOf(message);
    if (!ballot) return (message.document?.content || []).filter(says);

    return [
        paragraph([text(ballot.question)]),
        { type: 'bulletList', content: ballot.options.filter((option) => option.text).map((option) => ({ type: 'listItem', content: [paragraph([text(option.text)])] })) },
    ];
}

/** What is typed above a forward: lines as they are, with web addresses that can be pressed. */
export function noteBlocks(note) {
    return String(note || '').trim().split(/\n{2,}/).filter((block) => block.trim()).map((block) => paragraph(
        block.split('\n').flatMap((line, index) => [
            ...(index ? [{ type: 'hardBreak' }] : []),
            ...line.split(/(https?:\/\/[^\s<>"]*[^\s<>".,;:!?)\]])/).filter(Boolean).map((piece) => (
                /^https?:\/\//.test(piece) ? text(piece, [{ type: 'link', attrs: { href: piece } }]) : text(piece)
            )),
        ]),
    ));
}

/**
 * The document to send. `channel` is where the message was written. Only a public channel is named:
 * whoever gets the forward may not know that a private one exists, or who talks to whom.
 */
export function makeForward({ message, channel, note = '' }) {
    const known = forwardOf(message.document);
    const content = noteBlocks(note);

    // Passed on again without a word of its own: still what the first person wrote.
    if (known && !known.note) {
        return { type: 'doc', forwarded: message.document.forwarded, content: [...content, message.document.content.at(-1)] };
    }

    const name = message.user?.name || 'Someone';

    return {
        type: 'doc',
        forwarded: {
            user: { id: message.user?.id ?? null, name },
            at: message.created_at,
            channel: { id: channel.id, type: channel.type, name: channel.type === 'public' ? channel.label : null },
            message: message.ref,
            parent: message.parent_ref || null,
        },
        content: [...content, { type: 'blockquote', content: [paragraph([text(`Forwarded from ${name}`)]), ...wordsOf(message)] }],
    };
}

/** Everything a card shows, or null when this is no forward. It was written by someone else's app, so nothing is taken for granted. */
export function forwardOf(document) {
    const from = document?.forwarded;
    const quote = Array.isArray(document?.content) ? document.content.at(-1) : null;
    if (!from || typeof from !== 'object' || quote?.type !== 'blockquote' || !Array.isArray(quote.content)) return null;

    const note = document.content.slice(0, -1).filter(says);
    const body = quote.content.slice(1);

    return {
        user: { id: Number(from.user?.id) || null, name: String(from.user?.name || 'Someone') },
        at: Number.isNaN(Date.parse(from.at)) ? null : from.at,
        channel: { id: Number(from.channel?.id) || null, type: String(from.channel?.type || ''), name: from.channel?.name ? String(from.channel.name) : null },
        message: isRef(from.message) ? from.message : null,
        parent: isRef(from.parent) ? from.parent : null,
        note: note.length ? { type: 'doc', content: note } : null,
        body: body.length ? { type: 'doc', content: body } : null,
    };
}

/** The same forward under other words. What was forwarded stays as it is. */
export function withNote(document, note) {
    return { ...document, content: [...(note?.content || []).filter(says), document.content.at(-1)] };
}

/** Where the original is, for someone who can read that conversation: `{ slug, query }`, or null. */
export function originalOf(forward, channels) {
    const channel = channels.find((item) => item.id === forward.channel.id);
    if (!channel || !forward.message) return null;

    return { slug: channel.slug, query: forward.parent ? { m: forward.parent, reply: forward.message } : { m: forward.message } };
}

/** "#general", "a private channel": where it was written, as far as this person may know. */
export function placeOf(forward, channels) {
    const channel = channels.find((item) => item.id === forward.channel.id);
    const named = (type, name) => (type === 'dm' ? `your messages with ${name}` : `#${name}`);
    if (channel) return named(channel.type, channel.label);
    if (forward.channel.type === 'public' && forward.channel.name) return `#${forward.channel.name}`;

    return forward.channel.type === 'dm' ? 'a direct message' : 'a private channel';
}

/**
 * Who and where a message can go: the conversations this person can send in, the ones used last first,
 * and then the colleagues they have not written to yet.
 */
export function forwardTargets(channels, members, viewerId) {
    const people = new Map(members.map((person) => [person.id, person]));
    const open = channels
        .filter((channel) => channel.can_post !== false && (channel.type !== 'dm' || people.has(channel.people?.[0]?.id)))
        .sort((a, b) => (b.last_at || '').localeCompare(a.last_at || '') || a.label.localeCompare(b.label))
        // A colleague is the same target before and after their conversation is made.
        .map((channel) => {
            const person = channel.type === 'dm' ? people.get(channel.people[0].id) : null;

            return { key: person ? `person-${person.id}` : `channel-${channel.id}`, label: channel.label, type: channel.type, channelId: channel.id, person };
        });
    const written = new Set(open.map((target) => target.person?.id));
    const others = members
        .filter((person) => person.id !== viewerId && !written.has(person.id))
        .sort((a, b) => a.name.localeCompare(b.name))
        .map((person) => ({ key: `person-${person.id}`, label: person.name, type: 'dm', channelId: null, person }));

    return [...open, ...others];
}
