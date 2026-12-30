/**
 * HEIC and HEIF photos, which iPhones take, become JPEGs in the browser before anything is done
 * with them: only Safari can show one, and this server cannot open one at all. Every place that
 * takes a picture passes what was chosen through `withoutHeic` first, so the rest of the app, and
 * the server, only ever see a JPEG.
 *
 * The browser's own decoder is tried first (Safari has one). Otherwise a decoder of some 3 MB is
 * loaded, once, and only when someone picks such a photo.
 */
export const HEIC_EXTENSIONS = ['heic', 'heif'];
export const HEIC_ACCEPT = '.heic,.heif,image/heic,image/heif';

/** What the web app writes its own JPEGs at (pictures.js): the server leaves those as they are. */
const QUALITY = 0.86;
/** A phone's 12 megapixels pass untouched. Past this a canvas on an iPhone draws nothing. */
const LONGEST = 4096;
/** A decoder that says nothing for this long is given up on: a photo must never just disappear. */
const PATIENCE = 60_000;

const within = (promise, ms) => new Promise((resolve, reject) => {
    const timer = setTimeout(() => reject(new Error('The decoder did not answer.')), ms);
    promise.then(resolve, reject).finally(() => clearTimeout(timer));
});

const extensionOf = (name = '') => (name.includes('.') ? name.split('.').pop().toLowerCase() : '');

/** By its name or by what the browser calls it. Windows and Android often give no type at all. */
export function isHeic(file) {
    return HEIC_EXTENSIONS.includes(extensionOf(file?.name)) || /^image\/hei[cf](-sequence)?$/i.test(file?.type || '');
}

/** `IMG_0042.HEIC` → `IMG_0042.jpg`. */
export function jpegName(name = '') {
    const base = HEIC_EXTENSIONS.includes(extensionOf(name)) ? name.slice(0, name.lastIndexOf('.')) : name;

    return `${base || 'photo'}.jpg`;
}

/** A list for an `accept` attribute, with the photos that are converted added to it. */
export const acceptWithHeic = (accept) => (accept ? `${accept},${HEIC_ACCEPT}` : accept);

/** The browser's own decoder, turned the way the phone meant it. Null where it has none. */
async function builtIn(file) {
    if (typeof createImageBitmap !== 'function' || typeof document === 'undefined') return null;

    let bitmap;
    try {
        bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
        return null;
    }

    try {
        const scale = Math.min(1, LONGEST / Math.max(bitmap.width, bitmap.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));
        const context = canvas.getContext('2d');
        // A JPEG has nothing see-through.
        context.fillStyle = '#fff';
        context.fillRect(0, 0, canvas.width, canvas.height);
        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

        return await new Promise((resolve) => { canvas.toBlob(resolve, 'image/jpeg', QUALITY); });
    } finally {
        bitmap.close?.();
    }
}

/**
 * The decoder that is loaded when the browser has none. It has to be the `csp` build: the other
 * one makes code from text, which the page's Content-Security-Policy forbids in production (and
 * only there, so it works on a developer's machine and nowhere else).
 */
async function loaded(file) {
    const { heicTo } = await import('heic-to/csp');

    return heicTo({ blob: file, type: 'image/jpeg', quality: QUALITY });
}

/**
 * The photo as a JPEG `File` with the same name but its ending. Throws, with words for the person,
 * when neither decoder can read it. `decoders` is for tests.
 */
export async function heicToJpeg(file, decoders = [builtIn, loaded], patience = PATIENCE) {
    for (const decode of decoders) {
        const blob = await within(Promise.resolve().then(() => decode(file)), patience).catch((error) => {
            // Why, for whoever looks into it. Nothing of the photo is in it.
            console.warn('HEIC decoder failed:', error?.message || error);

            return null;
        });
        if (blob?.type === 'image/jpeg' && blob.size) {
            return new File([blob], jpegName(file.name), { type: 'image/jpeg', lastModified: file.lastModified || Date.now() });
        }
    }

    throw new Error('That HEIC photo could not be read. Save it as a JPEG and try again.');
}

/**
 * The same files, in the same order, with every HEIC photo as a JPEG. One that cannot be read is
 * left out and `onProblem(file, why)` is told. `onStart(count)` says that some are being
 * converted, which takes a second or two each.
 */
export async function withoutHeic(files, { onStart = () => {}, onProblem = () => {}, convert = heicToJpeg } = {}) {
    const list = [...(files || [])].filter(Boolean);
    const which = list.map(isHeic);
    if (!which.some(Boolean)) return list;

    onStart(which.filter(Boolean).length);

    const made = [];
    // One after the other: each needs the memory of a whole photo.
    for (const [index, file] of list.entries()) {
        if (!which[index]) {
            made.push(file);
            continue;
        }

        try {
            made.push(await convert(file));
        } catch (error) {
            onProblem(file, error.message);
        }
    }

    return made;
}

/** `withoutHeic` for a page that tells people things with toasts. */
export function withoutHeicToast(files, toast) {
    return withoutHeic(files, {
        onStart: (count) => toast.add({ severity: 'info', summary: count === 1 ? 'Converting a HEIC photo' : `Converting ${count} HEIC photos`, detail: 'It is saved as a JPEG, which every device can open.', life: 3000 }),
        onProblem: (file, why) => toast.add({ severity: 'warn', summary: file.name, detail: why, life: 6000 }),
    });
}
