/**
 * What the AI on the device is asked, and what is made of its answer. The models are small, so what they are
 * told is short, comes with examples, and is checked afterwards: a summary keeps only points that the
 * conversation has, and a rewrite is held against what was written. ai.js runs the model. Tested in
 * aiText.test.js, so nothing here imports from `@/`.
 */

const escaped = (word) => word.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
const oneLine = (text) => String(text || '').replace(/\s+/g, ' ').trim();
const clip = (text, most) => (text.length > most ? `${text.slice(0, most).trimEnd()}…` : text);

/* ---- Links and code: nothing to rewrite, and a small model bends them. Names stay: it copies those well, and needs them. */

const HELD = /```[\s\S]*?```|`[^`\n]+`|\b(?:https?:\/\/|www\.)[^\s<>()"]+/gi;

export function holdLinks(text) {
    const held = [];

    return {
        text: String(text || '').replace(HELD, (found) => {
            // A full stop after a link belongs to the sentence.
            const [, link, rest] = found.match(/^([\s\S]*?)([.,;:!?]*)$/);
            held.push(found.startsWith('`') ? found : link);

            return `[link ${held.length}]${found.startsWith('`') ? '' : rest}`;
        }),
        held,
    };
}

export function putLinks(text, held) {
    return held.reduce((all, link, index) => all.replace(new RegExp(`\\[link ${index + 1}\\]`, 'gi'), () => link), String(text || ''));
}

/** "@Ada Lovelace" was written, and only "Ada Lovelace" or "@Ada" came back: the mention is whole again. */
export function mendMentions(text, source, names) {
    return names.filter((name) => source.includes(`@${name}`)).reduce((all, name) => {
        if (all.includes(`@${name}`)) return all;
        const first = name.split(' ')[0];
        // It was said to them, and the name went: it goes back in front.
        if (source.trimStart().startsWith(`@${name}`) && !text.includes(first)) return `@${name}, ${/^(?:I\b|I['’]|[A-Z]{2})/.test(all) ? all : all.charAt(0).toLowerCase() + all.slice(1)}`;
        const loose = new RegExp(`@?${escaped(name)}(?![\\p{L}\\p{N}])|@${escaped(first)}(?![\\p{L}\\p{N}])`, 'u');

        return all.replace(loose, `@${name}`);
    }, text);
}

/* ---- What may not get lost. */

const FIGURE = /\p{N}+(?:[.,:/-]\p{N}+)*/gu;
const figures = (text) => [...new Set(String(text || '').match(FIGURE) || [])];

/** Figures, mentions and links of the text that are missing in what the AI made of it. */
export function lostFrom(source, result, names = []) {
    // The numbers of a list may go with the list.
    const words = source.replace(/^\s*\d+[.)]\s/gm, '');

    return [
        ...names.filter((name) => source.includes(`@${name}`) && !result.includes(`@${name}`)).map((name) => `@${name}`),
        ...(source.match(HELD) || []).map((link) => link.replace(/[.,;:!?]+$/, '')).filter((link) => !result.includes(link)),
        ...figures(words.replace(HELD, '')).filter((figure) => !result.includes(figure)),
    ];
}

/* ---- What a model puts around its answer. */

const OPENING = /^(?:sure|certainly|of course|okay|ok|here(?:'s| is| are)|the (?:rewritten|edited|corrected|revised) (?:message|text|version)|(?:rewritten|edited|corrected|revised|final) (?:message|text|version)|message|summary|post|draft)\b[^\n]{0,80}:\s*(?:\n|$)|^(?:message|summary|post|draft|answer)\s*:\s*/i;

export function cleanAnswer(text) {
    let value = String(text || '').replace(/<think>[\s\S]*?(?:<\/think>|$)/gi, '').trim();
    value = value.replace(/^```[a-z]*\n([\s\S]*?)\n?```$/i, '$1').trim();
    for (let round = 0; round < 2; round += 1) value = value.replace(OPENING, '').trim();
    // It went on with another example of its own.
    value = value.split(/\n+(?:Message|Chat|Write|Facts|Task)\s*:/)[0].trim();
    // A place for a name that nobody fills in, alone on its line or after a greeting at the end.
    value = value.replace(/\n+(?:(?:best|kind|warm)?\s*(?:regards|wishes)|thanks|sincerely|cheers|best)?,?\s*\n?\s*\[[^\]\n]*(?:name|position|title)[^\]\n]*\]\s*$/i, '').trim();
    const pair = { '"': '"', '“': '”', '`': '`' }[value[0]];
    if (pair && value.length > 1 && value.endsWith(pair) && !value.slice(1, -1).includes(pair)) value = value.slice(1, -1).trim();

    return value.replace(/\n{3,}/g, '\n\n').replace(/\s+[-–—]\s*$/, '');
}

/* ---- Rewrite. */

/** The people of the examples. None of them may turn up in an answer. */
const EXAMPLE_NAMES = ['Oriel', 'Vask', 'Bram', 'Quist', 'Ysolde', 'Marr'];

const REWRITES = {
    grammar: {
        task: 'Correct the spelling, grammar and punctuation. Change nothing else.',
        examples: [['hi @Oriel Vask can u check teh numbers befor 3pm, there wrong i think', 'Hi @Oriel Vask, can you check the numbers before 3pm? They are wrong, I think.'], ['we was late becuase the bus dont came', 'We were late because the bus didn\'t come.']],
    },
    shorter: {
        task: 'Say the same in fewer words. Leave out filler, keep every fact.',
        examples: [['Hey @Oriel Vask, I just wanted to quickly check in with you and ask whether you might possibly have had a chance to look at the numbers yet, because we would need them before 3pm if that is okay.', '@Oriel Vask, have you looked at the numbers yet? We need them before 3pm.'], ['I think it would probably be a good idea if we all met at some point tomorrow to talk about the launch.', 'Let\'s meet tomorrow about the launch.']],
    },
    formal: {
        task: 'Make it professional and polite, in clear, complete sentences. No greeting or sign-off that is not there.',
        examples: [['hey @Oriel Vask wheres the numbers?? need em by 3pm', '@Oriel Vask, could you please send me the numbers by 3pm?'], ['cant make it today, kid is sick, will do the slides tonight', 'I am unable to come in today because my child is ill. I will complete the slides this evening.'], ['u joining the call later or should i take notes for u?', 'Will you be joining the call later, or should I take notes for you?']],
    },
    casual: {
        task: 'Make it friendly and relaxed, as to a colleague one likes. Keep it a work message.',
        examples: [['@Oriel Vask, please provide the figures by 3pm.', 'Hey @Oriel Vask, could you send me the figures by 3pm? Thanks!'], ['The meeting has been rescheduled to Monday.', 'Quick heads-up: we moved the meeting to Monday.']],
    },
    clearer: {
        task: 'Make it clear and easy to read. Keep its tone and about its length.',
        examples: [['the thing with the numbers is @Oriel Vask they are needed before 3pm because after that its too late for the report', '@Oriel Vask, we need the numbers before 3pm. After that it is too late for the report.'], ['about tomorrow i mean the launch, should we meet or is a call enough', 'Should we meet about tomorrow\'s launch, or is a call enough?']],
    },
};

/** Which of them the buttons of the app mean. */
export function rewriteKind({ action, tone, length } = {}) {
    if (action === 'fix-grammar') return 'grammar';
    if (['shorter', 'short'].includes(length)) return 'shorter';
    if (['more-formal', 'formal', 'professional'].includes(tone)) return 'formal';
    if (['more-casual', 'casual'].includes(tone)) return 'casual';

    return 'clearer';
}

const TURN = (text) => `Message:\n${text}`;

export function rewritePrompt(text, kind, missing = [], strict = false) {
    const { task, examples } = REWRITES[kind];

    return {
        system: [
            'You edit work messages. The person gives you a message they are about to send to someone else.',
            task,
            'Never answer the message, not even a question in it. Add no facts. Use the language it is written in.',
            'Keep names, @mentions, numbers, dates, lists and marks like [link 1] as they are.',
            'Return only the edited message.',
            strict && isQuestion(text) ? 'It is a question to the other person, and stays that question.' : '',
            missing.length ? `The edited message must contain: ${missing.join(', ')}.` : '',
        ].filter(Boolean).join(' '),
        examples: examples.map(([before, after]) => ({ user: TURN(before), assistant: after })),
        user: TURN(text),
    };
}

const isQuestion = (text) => /[?؟？]\s*$/.test(text.trim());

/**
 * A text in the pieces it is edited in: every line for itself, without the mark of a list or a heading before it.
 * So a list stays a list whatever the model does. `keep` is a line with nothing to edit, such as a link. Put
 * together with `lead` before each and `gap` after it, the pieces are the text again.
 */
export function inPieces(text, kind = '') {
    // Of several lines the ones with a few words are greetings and names. Shorter than short nothing can be made.
    const few = kind === 'shorter' ? 8 : 4;
    const alone = !String(text || '').trim().includes('\n');
    const lines = String(text || '').split(/(\n+)/);
    const pieces = [];
    for (let at = 0; at < lines.length; at += 2) {
        const [, lead, words] = lines[at].match(/^(\s*(?:[-*•]\s+|\d+[.)]\s+|#{1,6}\s+|>\s+)?)([\s\S]*)$/);
        const plain = words.replace(/\[link \d+\]/gi, '');
        pieces.push({ lead, text: words, gap: lines[at + 1] || '', keep: (plain.match(/[\p{L}\p{N}]+/gu) || []).length < (plain !== words ? 4 : alone ? 2 : few) });
    }

    return pieces;
}

/** Room for an answer, in tokens. A rewrite is about as long as what it is made of, so a long one is not cut off. */
export const rewriteTokens = (text) => Math.min(800, Math.max(90, Math.ceil(text.length / 2.6) + 40));

/** What is short has to be clear, not different: it is corrected. In other words it would soon say something else. */
export const kindFor = (text, kind) => (kind === 'clearer' && text.length < 120 ? 'grammar' : kind);

/** One character over and over: what a model writes whose numbers ran over on this graphics chip. */
export const isBroken = (text) => /(\S)\1{11,}/.test(text) || (text.length >= 8 && new Set(text.replace(/\s/g, '')).size <= 2);

/** People of our examples who turned up in an answer although nobody named them. */
const strangers = (text, source) => EXAMPLE_NAMES.filter((name) => text.includes(name) && !source.includes(name));

/** Nothing one would send: empty, or far longer than what was written, which is an answer and not an edit. */
export function isNoRewrite(source, result, kind) {
    if (!result.trim() || isBroken(result) || strangers(result, source).length) return true;
    // An answer to the question, or an order made of it.
    if (isQuestion(source) && !/[?؟？]/.test(result)) return true;
    // Said by an example, and not by the person.
    if (REWRITES[kind].examples.some(([, after]) => after === result.trim())) return true;
    // A question that came back as what the other person might say.
    if (isQuestion(source) && /\bI(?:'m|’m| am| will|'ll|’ll)\b/.test(result) && !/\bi(?:'m|’m|m| am| will|'ll|’ll|ll)\b/i.test(source)) return true;
    // Half of it is gone, and nobody asked for that.
    if (kind !== 'shorter' && source.length > 40 && result.length < source.length * 0.5) return true;
    const room = kind === 'grammar' ? 1.5 : kind === 'shorter' ? 1.1 : 2.4;

    return result.length > source.length * room + 60;
}

/* ---- Write. */

/**
 * What a message may need to know, one line each. All of it is on the device or the person's own, and only what
 * the request is about is given: a small model writes everything into the message that it is told.
 *
 * `about` is `{ me: { name, title }, company, today, place: { label, type, topic }, people: [{ name, title, away }],
 * shift, leave: { left: [], ahead: [] }, holidays: [] }`, whatever of it is known.
 */
export function factsFor(request, about = {}) {
    const asks = (words) => words.test(request);
    const named = (person) => request.toLowerCase().includes(person.name.toLowerCase()) || new RegExp(`(?<![\\p{L}])${escaped(person.name.split(' ')[0])}(?![\\p{L}])`, 'iu').test(request);
    const { me, company, today, place, people = [], shift, leave, holidays = [] } = about;
    const direct = place?.type === 'dm' ? people.find((person) => person.name === place.label) : null;
    const off = asks(/\b(leave|vacation|holidays?|day off|days off|time off|off (?:on|from|until)|away|annual|sick|out of office|ooo)\b/i);
    const lines = [
        today && asks(/\b(today|tonight|tomorrow|yesterday|week|month|year|date|(?:mon|tues|wednes|thurs|fri|satur|sun)day|leave|vacation|holidays?|days? off|away)\b/i) && `Today is ${today}.`,
        me && `I am ${me.name}${me.title ? `, ${me.title}` : ''}${company && place ? ` at ${company}` : ''}.`,
        place && (place.type === 'dm' ? `I write to ${place.label}${direct?.title ? `, ${direct.title}` : ''}.` : `I write to everyone in ${place.label}${place.topic ? `, which is about ${oneLine(place.topic).replace(/[.\s]+$/, '')}` : ''}.`),
        ...people.filter((person) => person !== direct && named(person)).slice(0, 4).map((person) => `${person.name}${person.title ? ` is ${person.title}` : ' works here'}${person.away ? ` and is away (${person.away})` : ''}.`),
        direct?.away && `${direct.name} is away (${direct.away}).`,
        shift && asks(/\b(shift|check(?:ed|ing)?[- ]?(?:in|out)|clock|hours|break|lunch|working|leaving|home)\b/i) && shift,
        ...(off ? (leave?.ahead || []).slice(0, 2) : []),
        // Told more than it was asked about, a small model mixes the dates up.
        ...(off && asks(/\b(left|remaining|balance|how many|quota)\b/i) ? (leave?.left || []).slice(0, 2) : []),
        ...(asks(/\b(public )?holidays?\b/i) ? holidays.slice(0, 2) : []),
    ];

    return lines.filter(Boolean);
}

const TONES = {
    formal: 'The tone is professional and polite.',
    casual: 'The tone is friendly and relaxed.',
    neutral: 'The tone is natural and to the point.',
};
const SAYS = { formal: ['more-formal', 'professional'], casual: ['more-casual'] };
const toneOf = (tone) => (TONES[tone] ? tone : Object.keys(SAYS).find((key) => SAYS[key].includes(tone)) || 'neutral');

const chatLines = (messages, most = 8, room = 1500) => {
    const lines = messages.map((message) => ({ name: message.name || message.user?.name || 'Someone', text: oneLine(message.text) })).filter((line) => line.text)
        .slice(-most).map((line) => `${line.name}: ${clip(line.text, 300)}`);
    while (lines.length > 1 && lines.join('\n').length > room) lines.shift();

    return lines;
};

/**
 * `kind` is `message` for a chat and `post` for the feed. With `messages` it is written into that conversation,
 * with `current` it changes what is there as the request says.
 */
export function writePrompt(request, { kind = 'message', tone, facts = [], messages = [], current = '', reply = false } = {}) {
    const post = kind === 'post';
    const said = chatLines(messages);
    const what = post ? 'a post for the news feed of a company, which all colleagues read' : reply ? 'the next message of a work chat, as an answer to what was said' : 'a message for a work chat';

    return {
        system: [
            `You write ${what}. The person tells you what to say. Put it into good sentences of their own, as "I", ready to ${post ? 'post' : 'send'}.`,
            TONES[toneOf(tone)],
            reply ? 'When they do not say what to answer, write that you will look into it. Never say that something is done.' : '',
            post ? 'Two to five sentences. A short list with "- " only where there are several things.' : 'One to three sentences.',
            'Say only what they ask for. The facts are there to get names, dates and times right: leave out the ones that were not asked for. Never make up a name, a date, a time, a place or a reason.',
            'No subject line, no signature, no [brackets] to fill in, except marks like [link 1], which stay as they are.',
            `Return only the ${post ? 'post' : 'message'}.`,
        ].filter(Boolean).join(' '),
        examples: post ? [
            { user: 'Facts:\n- Today is Monday, 4 May 2026.\n- I am Oriel Vask, Office manager.\n\nWrite: the kitchen on floor 2 is closed until wednesday, use floor 3', assistant: 'The kitchen on floor 2 is closed until Wednesday. Please use the one on floor 3 until then. Thank you for your patience!' },
            { user: 'The post so far:\nThe kitchen on floor 2 is closed.\n\nChange it like this: say until when, wednesday', assistant: 'The kitchen on floor 2 is closed until Wednesday.' },
        ] : [
            { user: 'Facts:\n- Today is Monday, 4 May 2026.\n- I am Oriel Vask, Office manager.\n- I write to Bram Quist, Support lead.\n\nWrite: ask if he has the numbers, need them by 3', assistant: 'Hi Bram, do you have the numbers yet? I need them by 3.' },
            { user: 'Facts:\n- I am Oriel Vask, Office manager.\n- I write to everyone in #general.\n\nWrite: running 10 min late for standup', assistant: 'Hi all, I am running 10 minutes late for the standup.' },
            { user: 'Facts:\n- I am Oriel Vask, Office manager.\n- I write to Bram Quist, Support lead.\n- I am on a course from Mon, 11 May to Wed, 13 May 2026.\n\nWrite: tell him about my course and that ysolde takes my calls', assistant: 'Hi Bram, I am on a course from Monday, 11 May to Wednesday, 13 May. Ysolde will take my calls while I am away.' },
            ...(reply ? [{ user: 'Chat:\nBram Quist: Can the kitchen order wait until Monday?\n\nWrite: yes but not longer', assistant: 'Yes, Monday is fine, but it cannot wait longer than that.' }, { user: 'Chat:\nBram Quist: Do we have a spare desk on floor 3?\n\nWrite: a short reply', assistant: 'Good question. Let me check and get back to you.' }] : []),
        ],
        user: [
            facts.length ? `Facts:\n${facts.map((fact) => `- ${fact}`).join('\n')}` : '',
            said.length && (reply || !post) ? `Chat:\n${said.join('\n')}` : '',
            current ? `The ${post ? 'post' : 'message'} so far:\n${current}` : '',
            `${current ? 'Change it like this' : 'Write'}: ${request}`,
        ].filter(Boolean).join('\n\n'),
    };
}

/** Figures in what was written that nobody gave: a time or a date that was made up. */
export const inventedIn = (text, given) => {
    const known = new Set(figures(given).flatMap((figure) => [figure, ...figure.split(/[.,:/-]/)]).map((figure) => figure.replace(/^0+(?=\p{N})/u, '')));

    return figures(text.replace(/\[link \d+\]/gi, '')).filter((figure) => ![figure, ...figure.split(/[.,:/-]/)].every((part) => known.has(part.replace(/^0+(?=\p{N})/u, '')) || part === ''));
};

/** It speaks about itself instead of doing what it was asked. */
export const isTalk = (text) => /\b(?:as an ai|language model|(?:from|by) the user|any text from|you can start writing)\b/i.test(text);

/** What is said to be done already although nobody said so: "I have updated the report". */
export function claimsIn(text, given) {
    const known = new Set(stems(given));

    return [...text.matchAll(/\bI(?:['’]ve| have)(?: just| already)? (\p{L}{3,}(?:ed|en|nt|ne|de|ld))\b/gu)].filter(([, verb]) => verb !== 'been' && !known.has(verb.toLowerCase().slice(0, 5))).map(([said]) => said);
}

/** The text without the sentences that have one of these words, or as it is when nothing would be left. */
export function withoutSentences(text, words) {
    const left = text.split('\n').map((line) => line.split(/(?<=[.!?])\s+/).filter((sentence) => !words.some((word) => sentence.includes(word))).join(' ')).join('\n').trim();

    return left || text;
}

/* ---- Summary. */

/**
 * A conversation as lines to read: who, when, what. Without what a machine wrote and what was deleted. `when`
 * gives the time of a message in words.
 */
export function transcriptLines(messages, when = () => '') {
    return (messages || []).map((message) => {
        if (!message || message.deleted || message.system_type) return '';
        const files = (message.attachments || []).map((file) => file.name).filter(Boolean);
        const text = clip(oneLine(message.text || message.excerpt), 600);
        if (!text && !files.length) return '';
        const at = when(message);

        return `${message.user?.name || message.name || 'Someone'}${at ? ` (${at})` : ''}: ${[text, files.length && `[sent ${files.join(', ')}]`].filter(Boolean).join(' ')}`;
    }).filter(Boolean);
}

/** The lines in parts of at most `room` characters, oldest first. Of a long conversation the newest `most` parts. */
export function transcriptParts(lines, room, most) {
    const parts = [];
    let part = [];
    let size = 0;
    for (const line of lines.toReversed()) {
        if (part.length && size + line.length + 1 > room) {
            parts.unshift(part.join('\n'));
            if (parts.length === most) return parts;
            part = [];
            size = 0;
        }
        part.unshift(clip(line, room));
        size += line.length + 1;
    }
    if (part.length) parts.unshift(part.join('\n'));

    return parts;
}

export function summaryPrompt(transcript, { points = 4 } = {}) {
    return {
        system: [
            'You read a work chat for someone who missed it, and write down what matters.',
            `Write at most ${points} points, each on its own line starting with "- ", each one short sentence with the name of the person it is about.`,
            'First what was decided: say the result, not that it was discussed. Then who will do what and by when, then questions nobody answered.',
            'Use only what the chat says. Leave out greetings and thanks. Return only the points.',
        ].join(' '),
        examples: [{
            user: 'Chat:\nOriel Vask (Mon 09:02): morning all\nOriel Vask (Mon 09:03): the kitchen floor is wet, we use the one upstairs until the 14th\nBram Quist (Mon 09:10): ok. I will put up a sign before lunch\nYsolde Marr (Mon 09:12): who waters the plants down there?',
            assistant: '- The kitchen upstairs is used until the 14th, because the floor of the other one is wet.\n- Bram will put up a sign before lunch.\n- Ysolde asks who waters the plants. Nobody has answered yet.',
        }, {
            user: 'Chat:\nYsolde Marr (Tue 14:00): we must pick a colour for the door, red or green\nBram Quist (Tue 14:02): visitors overlook the red one\nOriel Vask (Tue 14:05): then green. Bram paints it on Thursday',
            assistant: '- The door will be green, because visitors overlook red. Bram paints it on Thursday.',
        }],
        user: `Chat:\n${transcript}`,
    };
}

/** Everything in one point is no list. */
const inSentences = (point) => {
    const sentences = point.split(/(?<=[\p{L}\p{N})][.!?])\s+(?=\p{Lu})/u);

    return sentences.length > 2 ? sentences : [point];
};

const COMMON = new Set('about after again also because been before being both could does done each from have having here into just like more most much need needs only other over said says should some still such than that their them then there these they this those through today tomorrow under until very want wants were what when where which while will with would your yours team everyone person people message chat asked asks told tells answered nobody yet'.split(' '));
/** Long words without their ending, so that "moved" is found in "moving". */
const stems = (text) => (String(text).toLowerCase().match(/[\p{L}]{4,}/gu) || []).filter((word) => !COMMON.has(word)).map((word) => word.slice(0, 5));

/**
 * The points of an answer that the conversation really has. One with a figure that nobody wrote, or with
 * hardly a word of what was said, is made up and goes. So does one that says the same as another.
 */
export function groundedPoints(answer, source) {
    const known = new Set(stems(source));
    const numbers = new Set(figures(source));
    const kept = [];

    for (const raw of cleanAnswer(answer).split('\n')) {
        const line = raw.trim();
        // A heading, or an introduction.
        if (!line || /^#|:\s*$/.test(line)) continue;
        const point = line.replace(/^(?:[-*•–]|\d+[.)])\s*/, '').trim();
        const words = stems(point);
        if (!words.length || figures(point).some((figure) => !numbers.has(figure))) continue;
        const share = words.filter((word) => known.has(word)).length / words.length;
        // A name that nobody in the conversation has. The first word of a sentence is large anyway.
        const names = [...point.matchAll(/(?<=[\p{L}\p{N},)'’] )\p{Lu}[\p{L}]{2,}/gu)].map(([name]) => name);
        if (share < 0.6 || strangers(point, source).length || names.some((name) => !source.toLowerCase().includes(name.toLowerCase().slice(0, 5)))) continue;
        const same = kept.some((other) => {
            const theirs = new Set(stems(other));

            return words.filter((word) => theirs.has(word)).length / words.length > 0.75;
        });
        if (!same) kept.push(...inSentences(point));
    }

    return kept;
}

export const asList = (points) => points.map((point) => `- ${point}`).join('\n');

/* What makes a message worth telling someone who missed it, and how much. */
const WEIGHTS = [
    [/\b(?:decid\w+|agreed?|confirm\w*|approved?|final(?:ly|ised|ized)?|settled|let'?s|we(?:'ll| will| have to| need to| must| move| moved)|instead|postpon\w+|cancel\w*|from now on)\b/i, 3],
    [/\b(?:i(?:'ll| will| can| am going to)|will (?:send|do|finish|take|call|check|tell|bring)|finish\w*|responsible|you get|on it)\b/i, 2],
    [/\b(?:by|before|until|till|deadline|due|on|from) (?:the )?(?:mon|tues|wednes|thurs|fri|satur|sun)day|\b(?:tomorrow|tonight|today|next week|\d{1,2}(?:st|nd|rd|th)|\d{1,2} (?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec))/i, 2],
    [/\b(?:fail\w*|down|broken|urgent|problem|issue|block\w*|asap|wrong|missing|late|delay\w*)\b/i, 2],
    [/\?\s*$/, 1.5],
    [/\p{N}/u, 1],
    [/\[sent /, 1],
];

/**
 * The lines of a transcript that matter most, as they were written and in their order. For a device whose
 * model is too small to be trusted with a summary: what is quoted cannot be made up.
 */
export function keyLines(lines, most = 5) {
    return lines.map((line, index) => {
        const said = line.slice(line.indexOf(': ') + 2);
        const words = said.split(' ').length;

        return { line, index, score: (words < 4 ? -3 : 0) + (words > 8 ? 0.5 : 0) + index / lines.length + WEIGHTS.reduce((sum, [pattern, weight]) => sum + (pattern.test(said) ? weight : 0), 0) };
    }).filter((entry) => entry.score > 1.4).sort((a, b) => b.score - a.score).slice(0, most).sort((a, b) => a.index - b.index).map((entry) => clip(entry.line, 220));
}

/** Of a long part of a conversation the lines worth reading, so that a small model is not led astray by the rest. */
export function worthReading(transcript, most = 12) {
    const lines = transcript.split('\n');
    if (lines.length <= most) return transcript;
    const key = keyLines(lines, most);

    return key.length >= most / 2 ? key.join('\n') : transcript;
}

/**
 * A summary with nothing left out: the points of the model, and in their own words the messages that matter
 * and that no point speaks of.
 */
export function withLeftOut(points, quotes, most = 7) {
    const told = new Set(points.flatMap(stems));
    const missing = quotes.filter((quote) => {
        const words = stems(quote.slice(quote.indexOf(': ') + 2));

        return words.length > 1 && words.filter((word) => told.has(word)).length / words.length < 0.5;
    });

    return [...points, ...missing.map((quote) => quote.replace(/^(.+?)(?: \([^)]*\))?: /, '**$1:** '))].slice(0, most);
}
