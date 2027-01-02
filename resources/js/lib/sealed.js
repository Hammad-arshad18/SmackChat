/**
 * Files as they are stored: encrypted, so that what is in the company's bucket cannot be read
 * without a key. This is the browser's side of `App\Support\FileCipher`, which says what the file
 * looks like. Change both or neither.
 *
 * The browser needs it only for what it sends to or loads from the bucket itself. The key comes
 * from this server with the link, for someone who may have the file, and is not kept.
 */
const MAGIC = [0x89, 0x53, 0x4d, 0x4b, 0x46, 0x0d, 0x0a, 0x01];
export const HEADER = 16;
export const CHUNK = 65536;
export const TAG = 16;
/** What an encrypted file is sent as, whatever it is. */
export const STORED_AS = 'application/octet-stream';

const bytesOf = (base64) => Uint8Array.from(atob(base64), (letter) => letter.charCodeAt(0));

const keyOf = (base64, use) => crypto.subtle.importKey('raw', bytesOf(base64), 'AES-GCM', false, [use]);

/** The 7 random bytes of the header, the number of the chunk, and whether it is the last. */
function nonce(header, number, last) {
    const bytes = new Uint8Array(12);
    bytes.set(header.subarray(8, 15));
    new DataView(bytes.buffer).setUint32(7, number);
    bytes[11] = last ? 1 : 0;

    return bytes;
}

/** How large a file of this size is once it is encrypted. */
export function sealedSize(size) {
    return HEADER + size + Math.max(1, Math.ceil(size / CHUNK)) * TAG;
}

/**
 * Encrypts a file for the bucket. `random` is given only by a test.
 *
 * @param {Blob} file
 * @param {string} key base64, as the upload link came with it
 * @returns {Promise<Blob>}
 */
export async function sealFile(file, key, random = (bytes) => crypto.getRandomValues(bytes)) {
    const secret = await keyOf(key, 'encrypt');
    const header = new Uint8Array(HEADER);
    header.set(MAGIC);
    header.set(random(new Uint8Array(7)), 8);

    const parts = [header];
    const chunks = Math.max(1, Math.ceil(file.size / CHUNK));

    for (let number = 0; number < chunks; number += 1) {
        const plain = await file.slice(number * CHUNK, (number + 1) * CHUNK).arrayBuffer();
        parts.push(await crypto.subtle.encrypt(
            { name: 'AES-GCM', iv: nonce(header, number, number === chunks - 1), additionalData: header, tagLength: TAG * 8 },
            secret,
            plain,
        ));
    }

    return new Blob(parts, { type: STORED_AS });
}

/**
 * Opens a file that came from the bucket. Throws when it is not the file that was stored: changed,
 * cut short, or not encrypted at all.
 *
 * @param {Blob} stored
 * @param {string} key base64, as the download link came with it
 * @param {string} type what the opened file is
 * @returns {Promise<Blob>}
 */
export async function openSealed(stored, key, type = '') {
    const header = new Uint8Array(await stored.slice(0, HEADER).arrayBuffer());

    if (header.length !== HEADER || MAGIC.some((byte, at) => header[at] !== byte)) {
        throw new Error('That is not an encrypted file.');
    }

    const secret = await keyOf(key, 'decrypt');
    const step = CHUNK + TAG;
    const chunks = Math.max(1, Math.ceil((stored.size - HEADER) / step));
    const parts = [];

    for (let number = 0; number < chunks; number += 1) {
        const from = HEADER + number * step;
        const sealed = await stored.slice(from, from + step).arrayBuffer();
        // A wrong key, a changed byte and a missing end all fail here, with the browser's own error.
        parts.push(await crypto.subtle.decrypt(
            { name: 'AES-GCM', iv: nonce(header, number, number === chunks - 1), additionalData: header, tagLength: TAG * 8 },
            secret,
            sealed,
        ));
    }

    return new Blob(parts, { type });
}
