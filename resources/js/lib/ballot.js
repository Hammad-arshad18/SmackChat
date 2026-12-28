/**
 * What a poll says and how it is counted, without a browser or a server.
 *
 * The question and the options are in the sealed document (`document.poll`), known by a random key.
 * The server has only those keys, the settings and the votes (`message.poll`). `ballotOf` joins them.
 */
export const MAX_NEW_OPTIONS = 12;
export const MAX_OPTIONS = 20;
export const QUESTION_LENGTH = 300;
export const OPTION_LENGTH = 120;

const paragraph = (text) => ({ type: 'paragraph', content: [{ type: 'text', text }] });
const clean = (text) => String(text ?? '').replace(/\s+/g, ' ').trim();

/** The options that have something in them, each once whatever its capitals. */
export function filledOptions(texts) {
    const seen = new Set();

    return texts.map(clean).filter((text) => {
        const name = text.toLocaleLowerCase();
        if (!text || seen.has(name)) return false;
        seen.add(name);

        return true;
    });
}

/** Two options that say the same would split their votes. */
export function hasDoubles(texts) {
    return filledOptions(texts).length < texts.map(clean).filter(Boolean).length;
}

/**
 * A new poll as a message: `document` is to be sealed, `poll` is what the server is told.
 * The plain content is for an app that does not know polls: it shows the question and a list.
 */
export function makePoll({ question, options, maxChoices = 1, anonymous = false, results = 'always', allowAdd = false, closesAt = null }, newKey = () => crypto.randomUUID()) {
    const asked = clean(question);
    const choices = filledOptions(options).map((text) => ({ key: newKey(), text }));

    return {
        document: {
            type: 'doc',
            poll: { question: asked, options: choices },
            content: [
                paragraph(asked),
                { type: 'bulletList', content: choices.map(({ text }) => ({ type: 'listItem', content: [paragraph(text)] })) },
            ],
        },
        poll: {
            options: choices.map(({ key }) => key),
            max_choices: maxChoices >= choices.length && !allowAdd ? 0 : maxChoices,
            anonymous,
            results,
            allow_add: allowAdd,
            closes_at: closesAt,
        },
    };
}

/** An option someone adds. It says its own key, so that it cannot be shown under another. */
export function makeOption(text, key = crypto.randomUUID()) {
    return { key, document: { type: 'doc', option: { key, text: clean(text) }, content: [paragraph(clean(text))] } };
}

/** The text of an added option from its opened document, or null when it is not the one it should be. */
export function optionText(document, key) {
    return document?.option?.key === key ? clean(document.option.text) : null;
}

/** A poll that is still on its way, as the server will answer it. */
export function unsentPoll(settings) {
    return {
        ...settings,
        closed: false,
        results_shown: settings.results === 'always',
        voters: 0,
        options: settings.options.map((key) => ({ key, sealed: null, added_by: null, votes: settings.results === 'always' ? 0 : null, mine: false })),
    };
}

/** Everything a card shows, or null when this message is no poll that can be read here. */
export function ballotOf(message) {
    const asked = message?.document?.poll;
    if (!message?.poll || !Array.isArray(asked?.options)) return null;
    const texts = new Map(asked.options.map((option) => [option?.key, clean(option?.text)]));

    return {
        ...message.poll,
        question: clean(asked.question),
        options: message.poll.options.map((option) => ({ ...option, text: texts.get(option.key) || option.text || '' })),
    };
}

/** What someone's choice becomes when they press an option. Null when they may not choose more. */
export function press(chosen, key, maxChoices) {
    if (chosen.includes(key)) return chosen.filter((other) => other !== key);
    if (maxChoices === 1) return [key];

    return maxChoices && chosen.length >= maxChoices ? null : [...chosen, key];
}

/** The count as it will be once a choice has arrived, so that a press shows at once. */
export function withChoice(poll, chosen) {
    const had = poll.options.some((option) => option.mine);

    return {
        ...poll,
        voters: poll.voters - Number(had) + Number(chosen.length > 0),
        options: poll.options.map((option) => {
            const mine = chosen.includes(option.key);

            return { ...option, mine, votes: option.votes === null ? null : option.votes - Number(option.mine) + Number(mine) };
        }),
    };
}

/** Of the people who voted. With several choices the shares add up to more than 100. */
export function share(votes, voters) {
    return voters ? Math.round((votes / voters) * 100) : 0;
}

/** The keys with the most votes; more than one when it is a draw. */
export function leaders(poll) {
    const most = Math.max(0, ...poll.options.map((option) => option.votes || 0));

    return most ? poll.options.filter((option) => option.votes === most).map((option) => option.key) : [];
}

/**
 * A broadcast is the same for everyone: `mine` is null in it, and so are the votes when not everyone
 * may see them yet. What this person knows already stays until they hear their own answer.
 */
export function keepMine(known, incoming) {
    if (!incoming) return incoming;
    const before = new Map((known?.options || []).map((option) => [option.key, option]));
    const older = !incoming.results_shown && Boolean(known?.results_shown);

    return {
        ...incoming,
        results_shown: incoming.results_shown || older,
        voters: older ? known.voters : incoming.voters,
        options: incoming.options.map((option) => {
            const mine = before.get(option.key);

            return {
                ...option,
                text: option.text ?? mine?.text,
                mine: option.mine ?? mine?.mine ?? false,
                votes: older ? mine?.votes ?? 0 : option.votes,
            };
        }),
    };
}
