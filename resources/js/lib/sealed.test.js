import assert from 'node:assert/strict';
import test from 'node:test';
import { CHUNK, HEADER, TAG, openSealed, sealFile, sealedSize } from './sealed.js';

/** The same bytes are in `tests/Unit/FileCipherTest.php`: the server writes and reads what this does. */
const SAMPLE = '89534d4b460d0a01010203040506070010ac3868a59655ed2fefd87c5fcb1222ca6584a028';
const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

const hex = (bytes) => Buffer.from(bytes).toString('hex');
const bytesOf = async (blob) => new Uint8Array(await blob.arrayBuffer());
const fixed = (bytes) => bytes.map((_, at) => at + 1);
const random = (size) => {
    const bytes = new Uint8Array(size);
    for (let at = 0; at < size; at += 65536) crypto.getRandomValues(bytes.subarray(at, Math.min(size, at + 65536)));

    return bytes;
};

test('a file is what the server makes of it too', async () => {
    const sealed = await sealFile(new Blob(['hello']), KEY, fixed);

    assert.equal(hex(await bytesOf(sealed)), SAMPLE);
    assert.equal(sealed.type, 'application/octet-stream');

    const opened = await openSealed(new Blob([Buffer.from(SAMPLE, 'hex')]), KEY, 'text/plain');
    assert.equal(await opened.text(), 'hello');
    assert.equal(opened.type, 'text/plain');
});

test('a file of any size comes back as it was', async () => {
    for (const size of [0, 1, 15, CHUNK - 1, CHUNK, CHUNK + 1, 2 * CHUNK, 3 * CHUNK + 77]) {
        const file = random(size);
        const sealed = await sealFile(new Blob([file]), KEY);

        assert.equal(sealed.size, sealedSize(size), `stored size of ${size}`);
        assert.deepEqual(await bytesOf(await openSealed(sealed, KEY)), file, `contents of ${size}`);
    }

    // Two of the same file are not the same in the bucket.
    assert.notEqual(hex(await bytesOf(await sealFile(new Blob(['hello']), KEY))), hex(await bytesOf(await sealFile(new Blob(['hello']), KEY))));
});

test('a file that was changed, cut short or opened with another key is refused', async () => {
    const stored = await bytesOf(await sealFile(new Blob([random(2 * CHUNK + 10)]), KEY));
    const piece = CHUNK + TAG;
    const changed = stored.slice();
    changed[200] ^= 1;
    const header = stored.slice();
    header[10] ^= 1;

    const wrong = {
        'a changed byte': changed,
        'a changed header': header,
        'cut after a whole piece': stored.slice(0, HEADER + piece),
        'cut inside a piece': stored.slice(0, -5),
        'something added': new Uint8Array([...stored, 1]),
        'not encrypted at all': new TextEncoder().encode('plain words '.repeat(40)),
        nothing: new Uint8Array(),
    };

    for (const [what, bytes] of Object.entries(wrong)) {
        await assert.rejects(openSealed(new Blob([bytes]), KEY), what);
    }

    await assert.rejects(openSealed(new Blob([stored]), 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHiA='), 'another key');
});
