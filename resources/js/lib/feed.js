/**
 * What the feed page works out without a browser: where a changed post goes, how pictures are laid
 * out, and how a caption names people. Tested in feed.test.js, so nothing here imports from `@/`.
 */

/** A card shows this many pictures. The rest is behind "+3". */
const PICTURES_SHOWN = 4;

/** Pinned posts first, newest pin on top. Then the newest post. */
function inOrder(posts) {
    return [...posts].sort((a, b) => {
        if (a.pinned_at || b.pinned_at) {
            return (b.pinned_at || '').localeCompare(a.pinned_at || '') || b.id - a.id;
        }

        return b.id - a.id;
    });
}

/**
 * Puts what changed into the posts on the page. `complete` says the page has every post there is.
 *
 * A known post is replaced and a removed one dropped. An unknown one that is newer than everything on
 * the page is `fresh`: the page decides when to show it, so nothing moves under someone who is reading.
 * An unknown older one belongs to a part that was not loaded yet, unless it is pinned.
 */
export function mergeFeed(posts, { changed = [], removed = [] }, complete = false) {
    const gone = new Set(removed);
    const byId = new Map(posts.filter((post) => !gone.has(post.id)).map((post) => [post.id, post]));
    const plain = posts.filter((post) => !post.pinned_at).map((post) => post.id);
    const newest = plain.length ? Math.max(...plain) : 0;
    const oldest = plain.length ? Math.min(...plain) : Infinity;
    const fresh = [];

    for (const post of changed) {
        if (gone.has(post.id)) continue;

        const loaded = complete || post.id >= oldest;

        if (post.pinned_at || (byId.has(post.id) && loaded)) byId.set(post.id, post);
        else if (post.id > newest) fresh.push(post);
        else if (loaded) byId.set(post.id, post);
        // It was pinned and is not any more: it goes back to a part that is not loaded.
        else byId.delete(post.id);
    }

    return { posts: inOrder(byId.values()), fresh: inOrder(fresh) };
}

/** A page of older posts under the ones that are there. */
export function withOlder(posts, older) {
    const known = new Set(posts.map((post) => post.id));

    return inOrder([...posts, ...older.filter((post) => !known.has(post.id))]);
}

/** One post, new or changed, wherever it belongs. */
export function withPost(posts, post) {
    return inOrder([...posts.filter((item) => item.id !== post.id), post]);
}

/**
 * Posts in the days they were made on, in the order they have. `dayOf` gives the date (YYYY-MM-DD) of a post
 * by the clock the page shows.
 */
export function inDays(posts, dayOf) {
    const days = [];
    for (const post of posts) {
        const date = dayOf(post);
        if (days.at(-1)?.date === date) days.at(-1).posts.push(post);
        else days.push({ date, posts: [post] });
    }

    return days;
}

const PLAIN = ['paragraph'];

/** Something short that was only said: no files, no list or heading. It is set larger, or it would be lost between pictures. */
export function isShort(post) {
    return !post.files.length && Boolean(post.text) && post.text.length <= 180 && (post.document?.content || []).every((node) => PLAIN.includes(node.type));
}

/** Long enough to be folded in a list of posts. */
export const isLong = (post) => (post.text || '').length > 900 || (post.document?.content || []).length > 14;

/** What a post is called where only a line of it is shown: how it begins, or the name of its first file. */
export function postTitle(post, most = 90) {
    const line = (post.text || '').split('\n').map((part) => part.trim()).find(Boolean) || post.files[0]?.name || 'A post';
    if (line.length <= most) return line;
    const cut = line.slice(0, most);

    return `${cut.slice(0, cut.lastIndexOf(' ') > most / 2 ? cut.lastIndexOf(' ') : most).replace(/[\s,.;:]+$/, '')}…`;
}

/** Everyone who reacted, each once, in the order of the reactions. */
export const reactedBy = (reactions) => [...new Set(reactions.flatMap((reaction) => reaction.user_ids || []))];

/** What a tap on a reaction makes of the list, before the server has answered. */
export function applyReaction(reactions, emoji, on, me) {
    const others = (ids) => (ids || []).filter((id) => id !== me);
    let found = false;
    const next = reactions.map((reaction) => {
        if (reaction.emoji !== emoji) return reaction;
        found = true;
        if (reaction.mine === on) return reaction;

        return { ...reaction, mine: on, count: reaction.count + (on ? 1 : -1), user_ids: on ? [...others(reaction.user_ids), me] : others(reaction.user_ids) };
    }).filter((reaction) => reaction.count > 0);

    return found || !on ? next : [...next, { emoji, count: 1, mine: true, user_ids: [me] }];
}

/** How the pictures of a post stand together: `one`, `two`, `three` or `four`, and how many are not shown. */
export function gridLayout(count) {
    const shown = Math.min(count, PICTURES_SHOWN);

    return { kind: ['none', 'one', 'two', 'three', 'four'][shown], shown, more: count - shown };
}

/** The shape of a picture that stands alone: its own, but never a thin strip or a tower. */
export function frameRatio(width, height) {
    const ratio = width > 0 && height > 0 ? width / height : 4 / 3;

    return Math.min(16 / 9, Math.max(4 / 5, ratio));
}

/** A size no larger than `max` on its longer side, with the same shape. */
export function fitWithin(width, height, max) {
    const scale = Math.min(1, max / Math.max(width, height));

    return { width: Math.max(1, Math.round(width * scale)), height: Math.max(1, Math.round(height * scale)) };
}

/**
 * A caption or a comment in pieces: plain text, and the people it names. Shown as text nodes, never as HTML.
 * Longer names first, so that "@Ann Lee" is not taken for "@Ann".
 */
export function textParts(text, mentions = []) {
    if (!text) return [];

    const names = [...mentions].sort((a, b) => b.name.length - a.name.length);
    const parts = [];
    let plain = '';
    let at = 0;

    while (at < text.length) {
        const named = text[at] === '@' ? names.find((person) => text.startsWith(person.name, at + 1)) : null;

        if (named) {
            if (plain) parts.push({ text: plain });
            parts.push({ text: `@${named.name}`, mention: named.id });
            plain = '';
            at += named.name.length + 1;
        } else {
            plain += text[at];
            at += 1;
        }
    }
    if (plain) parts.push({ text: plain });

    return parts;
}

/** The name being typed after an "@" just before the caret: where it starts and what it says so far. */
export function mentionQuery(text, caret) {
    const before = text.slice(0, caret);
    const at = before.lastIndexOf('@');

    if (at < 0 || (at > 0 && !/\s/.test(before[at - 1]))) return null;
    const query = before.slice(at + 1);

    // A name is a few words at most, on one line.
    return query.length > 40 || query.includes('\n') || query.split(' ').length > 3 ? null : { from: at, query };
}

/** The text with the chosen name in place of what was typed, and where the caret goes. */
export function insertMention(text, caret, from, name) {
    const head = `${text.slice(0, from)}@${name} `;

    return { text: head + text.slice(caret), caret: head.length };
}

/** Of the people who were picked, the ones whose name is still in the text. */
export function mentionsIn(text, picked) {
    return picked.filter((person, index) => text.includes(`@${person.name}`) && picked.findIndex((other) => other.id === person.id) === index);
}

/**
 * How long an open page waits after hearing that the feed changed. Everyone hears it at the same
 * moment, so each tab takes a time of its own, and the server is asked a little at a time: the
 * more people a company has, the longer the time they share. Never under 1.2 seconds: the server
 * says a burst of changes once a second, and a page that looked sooner would miss the rest of it.
 */
export const refreshDelay = (people = Infinity, random = Math.random()) => 1200 + Math.round(random * Math.min(10000, Math.max(800, people * 40)));

/** How often an open feed looks by itself: seldom while live events arrive, often when there are none. */
export const feedPollWait = (live, hidden) => (hidden ? null : (live ? 120000 : 10000));

/** Why a post cannot be sent yet, or '' when it can. A post is words, files, or both. */
export function postBlock(files, most, hasWords = false) {
    if (!files.length && !hasWords) return 'Write something, or add a picture or a document.';
    if (files.length > most) return `A post takes ${most} files at most.`;
    if (files.some((file) => file.status === 'failed')) return 'Remove the file that failed, or try it again.';
    if (files.some((file) => file.status !== 'done')) return 'Wait for the files to finish uploading.';

    return '';
}

/** Starts of a wish, for someone who does not know what to ask an AI for. The person finishes the sentence. */
export const POST_AI_IDEAS = [
    { label: 'Welcome someone new', wish: 'Welcome our new colleague ' },
    { label: 'Announce an event', wish: 'Announce an event: ' },
    { label: 'Share good news', wish: 'Share good news: ' },
    { label: 'A reminder', wish: 'Remind everyone to ' },
];

const pad = (number) => String(number).padStart(2, '0');
const atNine = (from, days) => new Date(from.getFullYear(), from.getMonth(), from.getDate() + days, 9, 0, 0, 0);

/** Times people schedule a post for most, counted from `now`: later today, tomorrow morning, Monday morning. */
export function scheduleChoices(now = new Date()) {
    const later = new Date(now.getTime() + 60 * 60 * 1000);
    later.setMinutes(Math.ceil(later.getMinutes() / 15) * 15, 0, 0);
    const toMonday = ((8 - now.getDay()) % 7) || 7;

    return [
        { label: 'In an hour', at: later },
        { label: 'Tomorrow morning', at: atNine(now, 1) },
        // Tomorrow is Monday: said already.
        ...(toMonday > 1 ? [{ label: 'Monday morning', at: atNine(now, toMonday) }] : []),
    ];
}

/** A moment as a `datetime-local` field has it, in the time of this device. */
export function toLocalField(date) {
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** "Today at 14:30", "Tomorrow at 09:00", "Mon, 4 Jan at 09:00": when a post goes out, in the time of this device. */
export function scheduleLabel(value, now = new Date()) {
    const at = new Date(value);
    const days = Math.round((new Date(at.getFullYear(), at.getMonth(), at.getDate()) - new Date(now.getFullYear(), now.getMonth(), now.getDate())) / 86400000);
    const time = new Intl.DateTimeFormat(undefined, { hour: 'numeric', minute: '2-digit' }).format(at);
    const day = days === 0 ? 'Today' : days === 1 ? 'Tomorrow' : new Intl.DateTimeFormat(undefined, {
        weekday: 'short', day: 'numeric', month: 'short', ...(at.getFullYear() !== now.getFullYear() ? { year: 'numeric' } : {}),
    }).format(at);

    return `${day} at ${time}`;
}

/** What an AI can do with a text that is there. The server has the same list: FeedWriter::ACTIONS. */
export const POST_AI_ACTIONS = [
    { value: 'improve', label: 'Improve', device: { action: 'rewrite' } },
    { value: 'shorter', label: 'Shorter', device: { length: 'shorter' } },
    { value: 'formal', label: 'More formal', device: { tone: 'more-formal' } },
    { value: 'friendly', label: 'Friendlier', device: { tone: 'more-casual' } },
    { value: 'spelling', label: 'Fix spelling', device: { action: 'fix-grammar' } },
];

const inlineText = (nodes = []) => nodes.map((node) => {
    if (node.type === 'text') return node.marks?.some((mark) => mark.type === 'bold') ? `**${node.text}**` : node.text;
    if (node.type === 'mention') return `@${node.attrs?.label || 'someone'}`;
    if (node.type === 'hardBreak') return '\n';

    return inlineText(node.content);
}).join('');

/**
 * A document of the editor as plain lines, for an AI to read: an empty line between paragraphs,
 * "## " before a heading, "- " and "1. " before the lines of a list, and ** around what is bold.
 * `textToDocument` reads the same back.
 */
export function documentText(document) {
    const block = (node) => {
        if (node.type === 'heading') return `## ${inlineText(node.content)}`;
        if (node.type === 'bulletList') return (node.content || []).map((item) => `- ${(item.content || []).map(block).join(' ')}`).join('\n');
        if (node.type === 'orderedList') return (node.content || []).map((item, index) => `${index + 1}. ${(item.content || []).map(block).join(' ')}`).join('\n');
        if (node.type === 'blockquote') return (node.content || []).map(block).join('\n');
        if (node.type === 'horizontalRule') return '';

        return inlineText(node.content);
    };

    return (document?.content || []).map(block).filter(Boolean).join('\n\n').trim();
}

/** A piece of a line as pieces of text: what is between ** is bold, and "@Name" of someone known names them. */
function inlineNodes(line, people) {
    const names = [...people].sort((a, b) => b.name.length - a.name.length);
    const nodes = [];
    const push = (text, bold) => {
        if (!text) return;
        const last = nodes.at(-1);
        // Next to a piece of the same kind, it is one piece.
        if (last?.type === 'text' && Boolean(last.marks) === bold) last.text += text;
        else nodes.push(bold ? { type: 'text', text, marks: [{ type: 'bold' }] } : { type: 'text', text });
    };

    line.split(/(\*\*[^*]+\*\*)/).forEach((piece) => {
        const bold = /^\*\*[^*]+\*\*$/.test(piece);
        const text = bold ? piece.slice(2, -2) : piece;
        let plain = '';
        for (let at = 0; at < text.length;) {
            const named = text[at] === '@' ? names.find((person) => text.startsWith(person.name, at + 1)) : null;
            if (named) {
                push(plain, bold);
                plain = '';
                nodes.push({ type: 'mention', attrs: { id: String(named.id), label: named.name } });
                at += named.name.length + 1;
            } else {
                plain += text[at];
                at += 1;
            }
        }
        push(plain, bold);
    });

    return nodes;
}

/**
 * What an AI wrote, as a document for the editor. It knows the little structure the AI was told it
 * may use, and takes everything else for words. `people` are who "@Name" may name: `{ id, name }`.
 */
export function textToDocument(text, people = []) {
    const paragraph = (line) => ({ type: 'paragraph', content: inlineNodes(line, people) });
    const item = (line) => ({ type: 'listItem', content: [paragraph(line)] });
    const content = [];
    let open = [];
    const close = () => {
        if (!open.length) return;
        // Lines that follow each other are one paragraph, with a break between them.
        content.push({ type: 'paragraph', content: open.flatMap((line, index) => [...(index ? [{ type: 'hardBreak' }] : []), ...inlineNodes(line, people)]) });
        open = [];
    };

    for (const raw of String(text || '').replace(/\r/g, '').split('\n')) {
        const line = raw.trim();
        const bullet = line.match(/^[-*•]\s+(.*)$/);
        const step = line.match(/^\d+[.)]\s+(.*)$/);
        const heading = line.match(/^#{1,6}\s+(.*)$/);
        const last = content.at(-1);

        if (!line) {
            close();
        } else if (heading) {
            close();
            content.push({ type: 'heading', attrs: { level: 2 }, content: inlineNodes(heading[1].replace(/\*\*/g, ''), people) });
        } else if (bullet || step) {
            close();
            const kind = bullet ? 'bulletList' : 'orderedList';
            if (last?.type === kind) last.content.push(item((bullet || step)[1]));
            else content.push({ type: kind, content: [item((bullet || step)[1])] });
        } else {
            open.push(line);
        }
    }
    close();

    return { type: 'doc', content: content.length ? content : [{ type: 'paragraph' }] };
}

const KINDS = {
    pdf: { label: 'PDF', tone: 'pdf', icon: 'pi pi-file-pdf' },
    doc: { label: 'Word', tone: 'word', icon: 'pi pi-file-word' },
    docx: { label: 'Word', tone: 'word', icon: 'pi pi-file-word' },
    xls: { label: 'Excel', tone: 'sheet', icon: 'pi pi-file-excel' },
    xlsx: { label: 'Excel', tone: 'sheet', icon: 'pi pi-file-excel' },
    csv: { label: 'CSV', tone: 'sheet', icon: 'pi pi-table' },
    ppt: { label: 'PowerPoint', tone: 'slides', icon: 'pi pi-desktop' },
    pptx: { label: 'PowerPoint', tone: 'slides', icon: 'pi pi-desktop' },
    txt: { label: 'Text', tone: 'text', icon: 'pi pi-align-left' },
};

/** What a document is called, its icon, and the colour it is known by: people find "the red PDF" before they read a name. */
export const documentKind = (extension) => KINDS[extension] || { label: (extension || 'File').toUpperCase(), tone: 'text', icon: 'pi pi-file' };

/**
 * What the side of the page shows of the posts that are loaded: the newest pictures, the newest
 * documents, and who posted, most often first.
 */
export function feedDigest(posts, { pictures = 9, documents = 5, people = 6 } = {}) {
    const newest = [...posts].sort((a, b) => b.id - a.id);
    const files = newest.flatMap((post) => post.files.map((file) => ({ file, post })));
    const authors = new Map();
    for (const post of newest) {
        if (!post.author.id) continue;
        const known = authors.get(post.author.id) || { person: post.author, posts: 0 };
        authors.set(post.author.id, { ...known, posts: known.posts + 1 });
    }

    return {
        pictures: files.filter((item) => item.file.kind === 'image').slice(0, pictures),
        documents: files.filter((item) => item.file.kind !== 'image').slice(0, documents),
        people: [...authors.values()].sort((a, b) => b.posts - a.posts).slice(0, people),
    };
}
