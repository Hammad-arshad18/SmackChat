import assert from 'node:assert/strict';
import test from 'node:test';
import axios from 'axios';
import { discardFile, discardFileLeaving, refusal, sendFile } from './uploads.js';

const file = { name: 'plan.pdf', size: 10 };
const link = { upload: 'v1.abc', url: 'https://bucket.test/key?sig', headers: { 'Content-Type': 'application/pdf' } };
const status = (code) => Object.assign(new Error(String(code)), { response: { status: code } });

function setup({ puts = [], confirms = [] } = {}) {
    const calls = { api: [], put: 0, waits: [] };

    return {
        calls,
        args: {
            path: '/c/attachments',
            file,
            direct: true,
            job: {},
            api: {
                async post(url) {
                    calls.api.push(url);
                    if (url.endsWith('/uploads')) return { data: link };
                    const problem = confirms.shift();
                    if (problem) throw problem;
                    return { data: { attachment: { id: 7 } } };
                },
            },
            async send(url, body, options) {
                calls.put += 1;
                assert.equal(url, link.url);
                assert.equal(body, file);
                assert.deepEqual(options.headers, link.headers);
                const problem = puts.shift();
                if (problem) throw problem;
                options.onUploadProgress({ loaded: 5, total: 10 });
            },
            async wait(ms) { calls.waits.push(ms); },
        },
    };
}

test('uploads to storage, then has the server check it', async () => {
    const { calls, args } = setup();
    const seen = [];
    assert.deepEqual(await sendFile({ ...args, onProgress: (value) => seen.push(value) }), { id: 7 });
    assert.deepEqual(calls.api, ['/c/attachments/uploads', '/c/attachments/uploads/v1.abc']);
    assert.deepEqual(seen, [50, 100]);
});

test('a dropped upload is tried again, waiting longer each time, then gives up', async () => {
    const drop = () => new Error('Network Error');
    const once = setup({ puts: [drop(), status(503)] });
    await sendFile(once.args);
    assert.deepEqual(once.calls.waits, [1000, 2000]);

    const dead = setup({ puts: [drop(), drop(), drop(), drop(), drop()] });
    await assert.rejects(sendFile(dead.args), /Could not reach file storage/);
    assert.equal(dead.calls.put, 4);
});

test('a refused or cancelled upload is not repeated', async () => {
    const expired = setup({ puts: [status(403)] });
    await assert.rejects(sendFile(expired.args), /link ran out/);
    assert.equal(expired.calls.put, 1);

    const cancelled = setup({ puts: [new axios.CanceledError()] });
    await assert.rejects(sendFile(cancelled.args), (error) => axios.isCancel(error));
    assert.equal(cancelled.calls.put, 1);
});

test('retry after a lost answer does not send the file again, but a refused file is sent anew', async () => {
    const { calls, args } = setup({ confirms: [status(503), status(422)] });
    await assert.rejects(sendFile(args));
    await assert.rejects(sendFile(args));
    assert.equal(calls.put, 1);
    await sendFile(args);
    assert.equal(calls.put, 2);
});

test('a file taken back is deleted however far it got', async () => {
    const deleted = [];
    const api = { async delete(url) { deleted.push(url); throw status(503); } };
    const path = '/c/attachments';

    // Cancelled while uploading: the link was handed out, so something may be there.
    const { args } = setup({ puts: [new axios.CanceledError()] });
    await assert.rejects(sendFile(args));
    await discardFile({ api, path, job: args.job });
    await discardFile({ api, path, job: args.job, ref: 'v1.file' });
    // Nothing was started, or it went through this server.
    await discardFile({ api, path, job: {} });

    assert.deepEqual(deleted, ['/c/attachments/uploads/v1.abc', '/attachments/v1.file']);
});

test('a file taken back on its way through this server is deleted once the server has it', async () => {
    const deleted = [];
    let answer;
    const api = {
        post: () => new Promise((resolve) => { answer = resolve; }),
        async delete(url) { deleted.push(url); },
    };
    const stop = new AbortController();
    const sending = sendFile({ api, path: '/feed/files', files: '/feed/files', file, direct: false, signal: stop.signal });

    stop.abort();
    await assert.rejects(sending, (error) => axios.isCancel(error));
    assert.deepEqual(deleted, []);

    // The server did not hear of the browser giving up: it kept the file and says so.
    answer({ data: { attachment: { ref: 'v1.kept' } } });
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(deleted, ['/feed/files/v1.kept']);

    // One that nobody took back is simply returned.
    const kept = sendFile({ api, path: '/c/attachments', file, direct: false, signal: new AbortController().signal });
    answer({ data: { attachment: { ref: 'v1.sent' } } });
    assert.deepEqual(await kept, { ref: 'v1.sent' });
    assert.equal(deleted.length, 1);
});

test('files are deleted while the page is closing, in a way the browser finishes', () => {
    const sent = [];
    const send = (url, options) => { sent.push([url, options]); return Promise.reject(new Error('gone')); };
    const cookie = 'theme=dark; XSRF-TOKEN=abc%3D; other=1';

    discardFileLeaving({ path: '/c/attachments', job: { upload: 'v1.abc' }, send, cookie });
    discardFileLeaving({ path: '/feed/files', files: '/feed/files', ref: 'v1.file', send, cookie });
    discardFileLeaving({ path: '/c/attachments', job: {}, send, cookie });
    discardFileLeaving({ path: '/c/attachments', ref: 'v1.x', send: () => { throw new Error('no fetch'); }, cookie: '' });

    assert.deepEqual(sent.map(([url]) => url), ['/api/c/attachments/uploads/v1.abc', '/api/feed/files/v1.file']);
    assert.equal(sent[0][1].method, 'DELETE');
    assert.equal(sent[0][1].keepalive, true);
    assert.equal(sent[0][1].headers['X-XSRF-TOKEN'], 'abc=');
});

test('says why a file cannot be sent', () => {
    const types = { pdf: 1024 * 1024 };
    assert.equal(refusal(file, types), '');
    assert.match(refusal({ name: 'run.exe', size: 1 }, types), /supported/);
    assert.match(refusal({ name: 'pdf', size: 1 }, types), /supported/);
    assert.match(refusal({ name: 'a.PDF', size: 0 }, types), /empty/);
    assert.match(refusal({ name: 'a.PDF', size: 2e6 }, types), /1 MB/);
});

test('goes through the server when the bucket stopped taking uploads from browsers', async () => {
    const { calls, args } = setup();
    const post = args.api.post;
    globalThis.FormData ??= class { append() {} };
    args.file = new File(['hello'], 'plan.pdf');
    args.api.post = async (url, body) => {
        if (!url.endsWith('/uploads')) return post(url, body);
        calls.api.push(url);
        throw status(409);
    };
    assert.deepEqual(await sendFile(args), { id: 7 });
    assert.deepEqual(calls.api, ['/c/attachments/uploads', '/c/attachments']);
    assert.equal(calls.put, 0);
});

test('a link that comes with a key gets the file encrypted, and says that this app can', async () => {
    const asked = [];
    const sent = [];
    const args = {
        path: '/c/attachments',
        file,
        direct: true,
        job: {},
        api: {
            async post(url, body) {
                asked.push(body);
                return url.endsWith('/uploads') ? { data: { ...link, key: 'a2V5' } } : { data: { attachment: { id: 7 } } };
            },
        },
        async send(url, body) {
            sent.push(body);
        },
        seal: async (plain, key) => ({ sealed: plain, key }),
    };

    assert.deepEqual(await sendFile(args), { id: 7 });
    assert.deepEqual(asked[0], { name: 'plan.pdf', size: 10, sealed: true });
    // What goes to the bucket is never the file as it is.
    assert.deepEqual(sent, [{ sealed: file, key: 'a2V5' }]);
});

test('a link without a key sends the file as it is', async () => {
    const { calls, args } = setup();
    const sent = [];
    const send = args.send;
    args.send = async (url, body, options) => {
        sent.push(body);
        return send(url, body, options);
    };
    args.seal = async () => assert.fail('Nothing to encrypt with.');

    await sendFile(args);
    assert.deepEqual(sent, [file]);
    assert.equal(calls.put, 1);
});

