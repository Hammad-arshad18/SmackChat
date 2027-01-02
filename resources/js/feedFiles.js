import api from '@/api';
import { openSealed } from '@/lib/sealed';
import { useUiStore } from '@/stores/ui';

/**
 * How the browser gets the pictures and documents of the feed.
 *
 * From a bucket that browsers can reach, a picture is fetched with a short-lived link and kept
 * (in memory, and in CacheStorage for the next visit), so a page of pictures is one request to
 * this server. What is in the bucket is encrypted: such a link comes with the key, and the file is
 * opened here. The page's policy does not let an <img> point at the bucket, so it is always a blob.
 * Otherwise a picture is an ordinary address of this server, which the browser keeps by itself.
 */
// Not `smack-…`: the service worker clears those when it is updated.
const CACHE = 'smackfeed-v1';
const KEPT = 80;
const AT_ONCE = 4;

const urls = new Map();
const loading = new Map();
let running = 0;
const queue = [];

const base = (slug, file) => `/workspaces/${slug}/feed/files/${file.ref}`;
/** The address of a file on this server, for an <img> or a download. */
export const streamUrl = (slug, file, small = false) => `/api${base(slug, file)}${small ? '?size=thumb' : ''}`;
const key = (file) => `/feed-picture/${file.ref}`;

/** A few at a time: a screen of pictures must not be forty requests at once. */
function inTurn(work) {
    return new Promise((resolve, reject) => {
        const run = () => {
            running += 1;
            work().then(resolve, reject).finally(() => {
                running -= 1;
                queue.shift()?.();
            });
        };
        if (running < AT_ONCE) run();
        else queue.push(run);
    });
}

function remember(file, blob) {
    const url = URL.createObjectURL(blob);
    urls.set(file.ref, url);
    // The oldest goes when there are too many. Pictures on the screen ask again when they are needed.
    if (urls.size > KEPT) {
        const [oldest, old] = urls.entries().next().value;
        URL.revokeObjectURL(old);
        urls.delete(oldest);
    }

    return url;
}

async function stored(file) {
    try {
        const hit = await (await caches.open(CACHE)).match(key(file));

        return hit ? await hit.blob() : null;
    } catch {
        return null;
    }
}

async function store(file, blob) {
    try {
        await (await caches.open(CACHE)).put(key(file), new Response(blob, { headers: { 'Content-Type': blob.type } }));
    } catch {
        /* private mode, or no room */
    }
}

const live = (link) => Boolean(link?.url) && (!link.expires_at || Date.parse(link.expires_at) - Date.now() > 15000);

async function fromBucket(slug, file, small) {
    let link = small ? file.thumb : null;
    if (!live(link)) {
        ({ data: link } = await api.get(`${base(slug, file)}/link`, { params: { sealed: 1, ...(small ? { size: 'thumb' } : {}) } }));
    }
    if (!link?.url) return null;

    const answer = await fetch(link.url, { credentials: 'omit' });
    if (!answer.ok) throw new Error('The bucket did not give the file.');

    return link.key ? openSealed(await answer.blob(), link.key, link.type) : answer.blob();
}

/** The app can load it from the bucket itself, as it is or encrypted. */
const reachable = (file) => file.direct || file.sealed;

/**
 * Where an <img> gets the small copy of a picture. Null when it could not be loaded from the bucket:
 * the caller then shows `streamUrl`, which always works.
 */
export function pictureUrl(slug, file) {
    if (!reachable(file)) return Promise.resolve(streamUrl(slug, file, true));
    if (urls.has(file.ref)) return Promise.resolve(urls.get(file.ref));
    if (loading.has(file.ref)) return loading.get(file.ref);

    const work = inTurn(async () => {
        const kept = await stored(file);
        if (kept) return remember(file, kept);

        const blob = await fromBucket(slug, file, true);
        if (!blob) return null;
        store(file, blob);

        return remember(file, blob);
    }).catch(() => null).finally(() => loading.delete(file.ref));
    loading.set(file.ref, work);

    return work;
}

/** The whole file, to look at or to download: `{ url, blob }`. Whoever asked gives the address back. */
async function whole(slug, file) {
    let blob = null;
    if (reachable(file)) blob = await fromBucket(slug, file, false).catch(() => null);
    if (!blob) ({ data: blob } = await api.get(base(slug, file), { responseType: 'blob', headers: { Accept: '*/*' } }));

    return { url: URL.createObjectURL(blob), blob };
}

/**
 * Opens the files of a post inside the app, at the one that was pressed. With the `post` they are
 * of, the viewer shows who posted it and what it says beside them.
 */
export function openFiles(slug, files, index, post = null) {
    useUiStore().openMediaPreview({
        index,
        about: post ? { author: post.author, at: post.created_at, document: post.document, text: post.text } : null,
        items: files.map((file) => ({ name: file.name, extension: file.extension, kind: file.kind, load: () => whole(slug, file) })),
    });
}

/** A post is gone: its pictures are not kept here either. */
export function forgetPictures(files) {
    for (const file of files || []) {
        if (urls.has(file.ref)) {
            URL.revokeObjectURL(urls.get(file.ref));
            urls.delete(file.ref);
        }
        if (typeof caches !== 'undefined') caches.open(CACHE).then((cache) => cache.delete(key(file))).catch(() => {});
    }
}

/** Signing out leaves nothing of the feed on this device. */
export async function clearFeedPictures() {
    urls.forEach((url) => URL.revokeObjectURL(url));
    urls.clear();
    loading.clear();
    if (typeof caches !== 'undefined') await caches.delete(CACHE).catch(() => {});
}
