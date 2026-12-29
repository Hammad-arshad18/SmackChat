import { fitWithin } from '@/lib/feed';

/**
 * Gets a picture ready for the feed, in the browser: no larger than a screen needs, turned the way
 * the phone meant it, and without what a camera writes into a file, such as where it was taken.
 * It also makes the small copy that the feed shows first.
 *
 * Only the web app does this. A file that reaches the server another way is kept as it came.
 */
const LONGEST = 2560;
const SMALL = 720;
const QUALITY = 0.86;

const toBlob = (canvas, type, quality) => new Promise((resolve) => canvas.toBlob(resolve, type, quality));

function draw(bitmap, longest, fill = '') {
    const { width, height } = fitWithin(bitmap.width, bitmap.height, longest);
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d');
    if (fill) {
        context.fillStyle = fill;
        context.fillRect(0, 0, width, height);
    }
    context.drawImage(bitmap, 0, 0, width, height);

    return canvas;
}

/** A WebP where the browser can make one, otherwise a JPEG on white: a JPEG has nothing see-through. */
async function small(bitmap) {
    const webp = await toBlob(draw(bitmap, SMALL), 'image/webp', 0.8);
    if (webp?.type === 'image/webp') return new File([webp], 'small.webp', { type: 'image/webp' });

    const jpeg = await toBlob(draw(bitmap, SMALL, '#fff'), 'image/jpeg', 0.8);

    return jpeg?.type === 'image/jpeg' ? new File([jpeg], 'small.jpg', { type: 'image/jpeg' }) : null;
}

/**
 * `{ file, thumb }`: what to upload, and its small copy or null. A document, a GIF (it would stop
 * moving) and anything the browser cannot read come back as they are.
 */
export async function prepare(file) {
    const type = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp' }[file.name.split('.').pop().toLowerCase()];
    if (!type || typeof createImageBitmap !== 'function') return { file, thumb: null };

    let bitmap;
    try {
        bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' });
    } catch {
        return { file, thumb: null };
    }

    try {
        const thumb = await small(bitmap).catch(() => null);
        // A JPEG is always written again, which is what drops the camera's notes. The others only when they are too large.
        const again = type === 'image/jpeg' || Math.max(bitmap.width, bitmap.height) > LONGEST;
        const blob = again ? await toBlob(draw(bitmap, LONGEST), type, QUALITY) : null;

        // A browser that cannot write this kind answers with a PNG: then the file stays as it is.
        return { file: blob?.type === type ? new File([blob], file.name, { type }) : file, thumb };
    } finally {
        bitmap.close?.();
    }
}
