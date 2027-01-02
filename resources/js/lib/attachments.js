import api from '@/api';
import { openSealed } from '@/lib/sealed';

const CACHE_NAME = 'smack-attachments-v1';
const MAX_MEMORY = 48;
const blobUrls = new Map();
const blobs = new Map();
const inflight = new Map();
const refs = new Map();
const lru = [];

function touch(id) {
    const at = lru.indexOf(id);
    if (at !== -1) {
        lru.splice(at, 1);
    }
    lru.push(id);
}

function evictIdle() {
    while (blobUrls.size > MAX_MEMORY && lru.length) {
        const oldest = lru[0];
        if ((refs.get(oldest) || 0) > 0) {
            touch(oldest);
            if (lru[0] === oldest) {
                break;
            }
            continue;
        }

        lru.shift();
        const url = blobUrls.get(oldest);
        if (url) {
            URL.revokeObjectURL(url);
            blobUrls.delete(oldest);
            blobs.delete(oldest);
        }
    }
}

export function attachmentIdFromUrl(url) {
    const match = String(url || '').match(/\/attachments\/(\d+)/);

    return match ? Number(match[1]) : null;
}

export function attachmentRefFromUrl(url) {
    const match = String(url || '').match(/\/attachments\/(v1\.[A-Za-z0-9_-]+)/);

    return match ? match[1] : null;
}

async function readDisk(id) {
    if (typeof caches === 'undefined') {
        return null;
    }

    try {
        const cache = await caches.open(CACHE_NAME);
        const hit = await cache.match(diskKey(id));
        if (!hit || !hit.ok) {
            return null;
        }

        const type = hit.headers.get('Content-Type') || '';
        if (type.includes('application/json') || type.includes('text/html')) {
            return null;
        }

        return hit.blob();
    } catch {
        return null;
    }
}

async function writeDisk(id, blob) {
    if (typeof caches === 'undefined' || !blob) {
        return;
    }

    const type = blob.type || 'application/octet-stream';
    if (type.includes('application/json') || type.includes('text/html')) {
        return;
    }

    try {
        const cache = await caches.open(CACHE_NAME);
        await cache.put(diskKey(id), new Response(blob.slice(0, blob.size, type), {
            status: 200,
            headers: {
                'Content-Type': type,
                'Cache-Control': 'private, max-age=604800, immutable',
            },
        }));
    } catch {
        /* quota / private mode */
    }
}

function diskKey(id) {
    return `/api/attachments/${id}`;
}

function remember(id, blob) {
    const existing = blobUrls.get(id);
    if (existing) {
        touch(id);

        return existing;
    }

    const url = URL.createObjectURL(blob);
    blobUrls.set(id, url);
    blobs.set(id, blob);
    touch(id);
    evictIdle();
    writeDisk(id, blob);

    return url;
}

/**
 * A file in the company's bucket comes straight from there, with a link that works for a few minutes.
 * What is in the bucket is encrypted: the link comes with the key, and the file is opened here.
 */
async function download(token, direct) {
    const { data } = direct ? await api.get(`/attachments/${token}/link`, { params: { sealed: 1 } }) : { data: null };

    // A link that does not run out is this server's own address: the file is not where browsers can reach it any more.
    if (!data?.expires_at) {
        const response = await api.get(`/attachments/${token}`, {
            responseType: 'blob',
            headers: { Accept: '*/*' },
        });

        return response.data;
    }

    const response = await fetch(data.url, { credentials: 'omit' });
    if (!response.ok) return null;

    return data.key ? openSealed(await response.blob(), data.key, data.type) : response.blob();
}

export async function fetchAttachmentBlobUrl(id, ref = null, direct = false) {
    if (!id && !ref) {
        return null;
    }

    const key = id || ref;

    if (blobUrls.has(key)) {
        touch(key);

        return blobUrls.get(key);
    }

    if (inflight.has(key)) {
        return inflight.get(key);
    }

    const token = ref || id;

    const promise = (async () => {
        const cached = await readDisk(key);
        if (cached && cached.size > 0) {
            return remember(key, cached);
        }

        const data = await download(token, direct && ref);
        const type = String(data?.type || '');

        if (!data || !(data instanceof Blob) || data.size === 0) {
            return null;
        }

        if (type.includes('application/json') || type.includes('text/html')) {
            return null;
        }

        const blob = data.type ? data : new Blob([data], { type: 'application/octet-stream' });

        return remember(key, blob);
    })()
        .catch(() => null)
        .finally(() => {
            inflight.delete(key);
        });

    inflight.set(key, promise);

    return promise;
}

export function retainAttachment(id) {
    if (!id) {
        return;
    }

    refs.set(id, (refs.get(id) || 0) + 1);
}

export function releaseAttachment(id) {
    if (!id) {
        return;
    }

    const next = (refs.get(id) || 1) - 1;
    if (next <= 0) {
        refs.delete(id);

        return;
    }

    refs.set(id, next);
}

/** @deprecated use releaseAttachment — kept for older call sites */
export function releaseAttachmentBlob(id) {
    releaseAttachment(id);
}

export function cachedAttachmentUrl(id) {
    if (!id || !blobUrls.has(id)) {
        return null;
    }

    touch(id);

    return blobUrls.get(id);
}

/** The file behind `cachedAttachmentUrl`. Read text from this: the CSP does not let the page fetch a blob: address. */
export function cachedAttachmentBlob(id) {
    return blobs.get(id) || null;
}

const TEXT = ['txt', 'md', 'log', 'csv'];

/** How the app itself can show a file: image, video, pdf or text. Null is a file that can only be downloaded. */
export function previewOf(item) {
    if (['image', 'video'].includes(item?.kind)) return item.kind;
    if (item?.extension === 'pdf') return 'pdf';

    return TEXT.includes(item?.extension) ? 'text' : null;
}

export function warmAttachmentCache(id, blob) {
    if (!id || !(blob instanceof Blob) || blob.size === 0) {
        return null;
    }

    return remember(id, blob);
}

export async function clearAttachmentCache() {
    for (const url of blobUrls.values()) {
        URL.revokeObjectURL(url);
    }

    blobUrls.clear();
    blobs.clear();
    inflight.clear();
    refs.clear();
    lru.splice(0, lru.length);

    if (typeof caches === 'undefined') {
        return;
    }

    try {
        await caches.delete(CACHE_NAME);
    } catch {
        /* private mode */
    }
}

export function attachmentFrameStyle(item, { maxWidth = 420 } = {}) {
    const width = Number(item?.width) || 0;
    const height = Number(item?.height) || 0;

    if (width > 0 && height > 0) {
        return {
            width: '100%',
            maxWidth: `${Math.min(maxWidth, width)}px`,
            aspectRatio: `${width} / ${height}`,
        };
    }

    if (item?.kind === 'video') {
        return {
            width: '100%',
            maxWidth: `${maxWidth}px`,
            aspectRatio: '16 / 9',
        };
    }

    return {
        width: '100%',
        maxWidth: '280px',
        aspectRatio: '4 / 3',
    };
}
