/**
 * The text of a letter as it is kept: a detail of the person is `{start_date}`, and something that is asked
 * of whoever writes is `[What happened]`. People never see either. They see a field, and its name in the text.
 */
const GAP = /\{([a-z_]+)\}|\[([^\][\n]{3,80})\]/g;

/** The text in pieces: words, and gaps with what they are called. */
export function piecesOf(text, places = []) {
    const pieces = [];
    let from = 0;
    for (const found of text.matchAll(GAP)) {
        if (found.index > from) pieces.push({ text: text.slice(from, found.index) });
        pieces.push(found[1]
            ? { key: `{${found[1]}}`, label: places.find((place) => place.value === found[1])?.label || found[1].replaceAll('_', ' ') }
            : { key: found[0], label: found[2].charAt(0).toUpperCase() + found[2].slice(1) });
        from = found.index + found[0].length;
    }
    if (from < text.length) pieces.push({ text: text.slice(from) });

    return pieces;
}

/** Each gap once, in the order of the text. */
export const gapsIn = (text, places) => piecesOf(text, places).filter((piece, index, all) => piece.key && all.findIndex((other) => other.key === piece.key) === index);

/** The text with the answers in it. What has no answer stays a gap. */
export const withAnswers = (text, answers) => text.replace(GAP, (gap) => answers[gap]?.trim() || gap);

/** How a detail is asked for: a day from the calendar, a few words, or room for a sentence. */
export function kindOf({ key, label }) {
    if (/^\{(start_date|probation_end|contract_end|last_day|today)\}$/.test(key) || /^(date|day|when|from when|until when)\b/i.test(label)) return 'date';

    return key.startsWith('[') && /^(what|why|how|reason|describe|details)\b/i.test(label) ? 'long' : 'short';
}

/** `2026-12-15` as letters write it, whatever the language of the browser. */
export const letterDay = (date) => (date ? new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(`${date}T12:00:00`)) : '');
