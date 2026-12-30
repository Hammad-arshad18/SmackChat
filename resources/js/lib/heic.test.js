import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { acceptWithHeic, heicToJpeg, isHeic, jpegName, withoutHeic } from './heic.js';

const photo = (name, type = '') => new File(['heic'], name, { type });
const jpeg = async () => new Blob(['jpeg'], { type: 'image/jpeg' });

test('a HEIC photo is known by its name or its type', () => {
    assert.equal(isHeic(photo('IMG_1.HEIC')), true);
    assert.equal(isHeic(photo('a.heif')), true);
    assert.equal(isHeic(photo('blob', 'image/heic')), true);
    assert.equal(isHeic(photo('a.jpg', 'image/jpeg')), false);
    assert.equal(isHeic(photo('heic')), false);
    assert.equal(isHeic(null), false);
});

test('the JPEG keeps the name and loses the ending', () => {
    assert.equal(jpegName('IMG_0042.HEIC'), 'IMG_0042.jpg');
    assert.equal(jpegName('my.trip.heif'), 'my.trip.jpg');
    assert.equal(jpegName('blob'), 'blob.jpg');
    assert.equal(jpegName(''), 'photo.jpg');
});

test('an accept list gets the photos that are converted', () => {
    assert.match(acceptWithHeic('.jpg,.png'), /^\.jpg,\.png,\.heic,\.heif/);
    assert.equal(acceptWithHeic(''), '');
});

test('the next decoder is tried when one cannot read the photo', async () => {
    const tried = [];
    const made = await heicToJpeg(photo('a.heic', 'image/heic'), [
        async () => { tried.push('own'); return null; },
        async () => { tried.push('broken'); throw new Error('no'); },
        async () => { tried.push('loaded'); return jpeg(); },
    ]);

    assert.deepEqual(tried, ['own', 'broken', 'loaded']);
    assert.equal(made.name, 'a.jpg');
    assert.equal(made.type, 'image/jpeg');
    assert.equal(await made.text(), 'jpeg');
});

test('a decoder that answers with another kind of picture does not count', async () => {
    await assert.rejects(heicToJpeg(photo('a.heic'), [async () => new Blob(['png'], { type: 'image/png' }), async () => new Blob([], { type: 'image/jpeg' })]), /could not be read/);
});

test('only the HEIC photos of a list change, and the order stays', async () => {
    const started = [];
    const list = [photo('a.pdf', 'application/pdf'), photo('b.heic'), photo('c.png', 'image/png'), photo('d.HEIF')];
    const made = await withoutHeic(list, { onStart: (count) => started.push(count), convert: (file) => heicToJpeg(file, [jpeg]) });

    assert.deepEqual(made.map((file) => file.name), ['a.pdf', 'b.jpg', 'c.png', 'd.jpg']);
    assert.equal(made[0], list[0]);
    assert.deepEqual(started, [2]);
});

test('a list without one is given back without anyone being told', async () => {
    const list = [photo('a.pdf'), undefined, photo('c.png')];
    const made = await withoutHeic(list, { onStart: () => assert.fail('nothing to convert'), convert: () => assert.fail('nothing to convert') });

    assert.deepEqual(made, [list[0], list[2]]);
    assert.deepEqual(await withoutHeic(null), []);
});

test('a photo that cannot be read is left out and said', async () => {
    const problems = [];
    const made = await withoutHeic([photo('bad.heic'), photo('ok.jpg')], { onProblem: (file, why) => problems.push([file.name, why]), convert: (file) => heicToJpeg(file, []) });

    assert.deepEqual(made.map((file) => file.name), ['ok.jpg']);
    assert.equal(problems[0][0], 'bad.heic');
    assert.match(problems[0][1], /JPEG/);
});

test('a decoder that never answers is given up on', async () => {
    const made = await heicToJpeg(photo('a.heic'), [() => new Promise(() => {}), jpeg], 20);

    assert.equal(made.name, 'a.jpg');
});

test('the decoder that is loaded is the one the Content-Security-Policy of production allows', () => {
    const source = readFileSync(new URL('./heic.js', import.meta.url), 'utf8');

    assert.match(source, /import\('heic-to\/csp'\)/);
    assert.doesNotMatch(source, /import\('heic-to'\)/);
});
