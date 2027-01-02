import axios from 'axios';
import { sealFile } from './sealed.js';

/**
 * Sends one chat file. When browsers can reach the company's bucket it goes
 * straight there with a short-lived link and this server only checks it
 * afterwards; otherwise it goes through this server. A link that comes with a
 * `key` wants the file encrypted with it first: nothing is stored as it came.
 *
 * Only the upload to R2 is tried again by itself, waiting longer each time.
 * Anything this server refuses waits for the person to press Retry.
 */
const FIRST_WAIT = 1000;
const TRIES = 4;

const pause = (ms, signal) => new Promise((resolve, reject) => {
    const timer = setTimeout(resolve, ms);
    signal?.addEventListener('abort', () => {
        clearTimeout(timer);
        reject(new axios.CanceledError());
    }, { once: true });
});

const percent = (event) => (event.total ? Math.round((event.loaded / event.total) * 100) : 0);

/** Worth another try: no answer at all, or storage says it is busy. */
const passing = (error) => !error.response || [408, 429].includes(error.response.status) || error.response.status >= 500;

/**
 * Why a file would be refused, or '' when it may be sent. `types` is extension => largest size, and
 * `supported` what to say of a kind that is not among them: the feed takes fewer than chat.
 */
export function refusal(file, types = {}, supported = 'Images, videos, PDFs, documents, and ZIP files are supported.') {
    const extension = file.name.includes('.') ? file.name.split('.').pop().toLowerCase() : '';

    if (!types[extension]) return supported;
    if (!file.size) return 'That file is empty.';
    if (file.size > types[extension]) return `Files must be ${Math.round(types[extension] / 1024 / 1024)} MB or smaller.`;

    return '';
}

async function put(link, file, { onProgress, signal, send, wait }) {
    for (let attempt = 1; ; attempt += 1) {
        try {
            await send(link.url, file, {
                headers: link.headers,
                signal,
                onUploadProgress: (event) => onProgress(percent(event)),
            });

            return;
        } catch (error) {
            if (axios.isCancel(error)) throw error;
            if (!passing(error)) {
                throw new Error(error.response.status === 403
                    ? 'The upload link ran out. Try again.'
                    : 'File storage refused that file. Try again.');
            }
            if (attempt === TRIES) {
                throw new Error('Could not reach file storage. Check your connection and try again.');
            }
            onProgress(0);
            await wait(FIRST_WAIT * 2 ** (attempt - 1), signal);
        }
    }
}

/**
 * `path` is where files of this kind go: the channel's attachments path, or the feed's files. `job` is an empty object kept with
 * the file: after a failure it remembers what is already in R2, so Retry does
 * not send the file twice, and `discardFile` knows what to delete. `files` is where a checked file
 * is deleted, as for `discardFile`: one that was taken back while it went through this server is
 * deleted there as soon as the server has answered.
 */
export async function sendFile({ api, path, file, direct, job = {}, onProgress = () => {}, signal, send = axios.put, wait = pause, files = '/attachments', seal = sealFile }) {
    const throughServer = () => {
        const form = new FormData();
        form.append('file', file);
        // Not stopped with `signal`: this server keeps a file it has received even when the browser
        // no longer waits for the answer. So the answer is awaited, and the file deleted by it.
        const sending = api.post(path, form, { onUploadProgress: (event) => onProgress(percent(event)) });

        return new Promise((resolve, reject) => {
            let taken = false;
            const take = () => {
                taken = true;
                reject(new axios.CanceledError());
            };

            if (signal?.aborted) take();
            else signal?.addEventListener('abort', take, { once: true });

            sending.then(({ data }) => {
                signal?.removeEventListener('abort', take);
                if (taken) api.delete(`${files}/${data.attachment.ref}`).catch(() => {});
                else resolve(data.attachment);
            }, (error) => {
                if (!taken) reject(error);
            });
        });
    };

    if (!direct && !job.sent) return throughServer();

    if (!job.sent) {
        let link;
        try {
            // `sealed` says that this app can encrypt: without it the server gives no link for an encrypted file.
            ({ data: link } = await api.post(`${path}/uploads`, { name: file.name, size: file.size, sealed: true }, { signal }));
        } catch (error) {
            // The owner disconnected or changed the bucket after this page was loaded.
            if (error?.response?.status === 409) return throughServer();
            throw error;
        }
        job.upload = link.upload;
        await put(link, link.key ? await seal(file, link.key) : file, { onProgress, signal, send, wait });
        job.sent = link.upload;
    }

    onProgress(100);

    try {
        const { data } = await api.post(`${path}/uploads/${job.sent}`, null, { signal });

        return data.attachment;
    } catch (error) {
        // The server looked and said no: that copy is gone.
        if ([404, 422].includes(error?.response?.status)) job.sent = null;
        throw error;
    }
}

/**
 * Deletes a file that was taken back before it was sent, however far it got:
 * `ref` when it is an attachment already, otherwise what `job` remembers.
 * `files` is where a checked file is deleted: chat's own address, or the `path` of the feed.
 * What this misses, the server clears at night.
 */
export async function discardFile({ api, path, job = {}, ref, files = '/attachments' }) {
    if (!ref && !job.upload) return;

    await api.delete(ref ? `${files}/${ref}` : `${path}/uploads/${job.upload}`).catch(() => {});
}

/**
 * The same while the page is being closed or reloaded, when an ordinary request is dropped: these
 * are sent in a way the browser finishes without the page. What this misses, the server clears at night.
 */
export function discardFileLeaving({ path, job = {}, ref, files = '/attachments', base = '/api', send = globalThis.fetch, cookie = globalThis.document?.cookie || '' }) {
    if (!ref && !job.upload) return;

    const token = cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length);

    try {
        Promise.resolve(send(`${base}${ref ? `${files}/${ref}` : `${path}/uploads/${job.upload}`}`, {
            method: 'DELETE',
            keepalive: true,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', ...(token ? { 'X-XSRF-TOKEN': decodeURIComponent(token) } : {}) },
        })).catch(() => {});
    } catch {
        // A page that is going away has nobody to tell.
    }
}
