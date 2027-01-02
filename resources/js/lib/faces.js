/** How a person without a photo is shown: the letters, and which of the six grounds of tokens.css. */
export const FACES = 6;

/** The first letter of the first and of the last word. One word gives one letter. */
export function initials(name) {
    const words = String(name || '').trim().split(/\s+/).filter(Boolean);
    if (!words.length) return '?';
    const letters = words.length === 1 ? [words[0]] : [words[0], words[words.length - 1]];

    return letters.map((word) => [...word][0]).join('').toUpperCase();
}

/** 1 to 6, always the same for the same person. An id when there is one, because a name can change. */
export function faceTint(key) {
    const number = Number(key);
    if (key !== '' && key !== null && Number.isInteger(number)) return (Math.abs(number) % FACES) + 1;

    return ([...String(key || '')].reduce((sum, letter) => sum + letter.codePointAt(0), 0) % FACES) + 1;
}
