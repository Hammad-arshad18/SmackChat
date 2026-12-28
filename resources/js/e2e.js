import api from '@/api';
import { optionText } from '@/lib/ballot';
import { realtimeConnected } from '@/realtime';

const channelKeys = new Map();
const backedUpChannels = new Set();
const shareInflight = new Set();
const shareTimers = new Map();
const shareCheckedAt = new Map();
// When a key was last asked for and not there. Fifty locked messages ask once, not fifty times.
const missedAt = new Map();
// A page of messages is opened at once and needs one key, asked for once.
const keysOnTheirWay = new Map();
const MISS_WAIT = 3000;
let shareQueue = Promise.resolve();
// Handing out the keys this device holds, one round after the other.
let heldQueue = Promise.resolve();
let backupQueue = Promise.resolve();
let activeUserId = null;
let identity = null;
let masterKey = null;

function storageKey(userId) {
    return `smackchat.e2e.v1.${userId}`;
}

function masterStorageKey(userId) {
    return `smackchat.e2e.master.v1.${userId}`;
}

function bytesToB64(bytes) {
    let binary = '';
    const chunk = 0x8000;

    for (let index = 0; index < bytes.length; index += chunk) {
        binary += String.fromCharCode(...bytes.subarray(index, index + chunk));
    }

    return btoa(binary);
}

function b64ToBytes(value) {
    const binary = atob(value);
    const bytes = new Uint8Array(binary.length);

    for (let index = 0; index < binary.length; index += 1) {
        bytes[index] = binary.charCodeAt(index);
    }

    return bytes;
}

async function aesFromShared(shared, salt, info) {
    const material = await crypto.subtle.importKey('raw', shared, 'HKDF', false, ['deriveKey']);

    return crypto.subtle.deriveKey(
        {
            name: 'HKDF',
            hash: 'SHA-256',
            salt,
            info: new TextEncoder().encode(info),
        },
        material,
        { name: 'AES-GCM', length: 256 },
        false,
        ['encrypt', 'decrypt'],
    );
}

async function deriveKek(password, salt) {
    const material = await crypto.subtle.importKey(
        'raw',
        new TextEncoder().encode(password),
        'PBKDF2',
        false,
        ['deriveKey'],
    );

    return crypto.subtle.deriveKey(
        {
            name: 'PBKDF2',
            salt,
            iterations: 600000,
            hash: 'SHA-256',
        },
        material,
        { name: 'AES-GCM', length: 256 },
        false,
        ['encrypt', 'decrypt'],
    );
}

async function wrapRaw(rawKey, publicKey, deviceId) {
    const recipient = await crypto.subtle.importKey(
        'raw',
        b64ToBytes(publicKey),
        { name: 'ECDH', namedCurve: 'P-256' },
        false,
        [],
    );
    const ephemeral = await crypto.subtle.generateKey(
        { name: 'ECDH', namedCurve: 'P-256' },
        true,
        ['deriveBits'],
    );
    const shared = await crypto.subtle.deriveBits(
        { name: 'ECDH', public: recipient },
        ephemeral.privateKey,
        256,
    );
    const salt = new Uint8Array(await crypto.subtle.exportKey('raw', ephemeral.publicKey));
    const aes = await aesFromShared(shared, salt, `smackchat.wrap.v1.${deviceId}`);
    const nonce = crypto.getRandomValues(new Uint8Array(12));
    const cipher = new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-GCM', iv: nonce }, aes, rawKey));
    const out = new Uint8Array(1 + salt.length + nonce.length + cipher.length);
    out[0] = 1;
    out.set(salt, 1);
    out.set(nonce, 1 + salt.length);
    out.set(cipher, 1 + salt.length + nonce.length);

    return bytesToB64(out);
}

async function unwrapRaw(wrapped, me) {
    const blob = b64ToBytes(wrapped);
    const salt = blob.slice(1, 66);
    const nonce = blob.slice(66, 78);
    const cipher = blob.slice(78);
    const ephemeral = await crypto.subtle.importKey(
        'raw',
        salt,
        { name: 'ECDH', namedCurve: 'P-256' },
        false,
        [],
    );
    const shared = await crypto.subtle.deriveBits(
        { name: 'ECDH', public: ephemeral },
        me.privateKey,
        256,
    );
    const aes = await aesFromShared(shared, salt, `smackchat.wrap.v1.${me.deviceId}`);

    return new Uint8Array(await crypto.subtle.decrypt({ name: 'AES-GCM', iv: nonce }, aes, cipher));
}

async function sealBackup(master, channelId, rawKey) {
    const aes = await crypto.subtle.importKey('raw', master, 'AES-GCM', false, ['encrypt']);
    const nonce = crypto.getRandomValues(new Uint8Array(12));
    const cipher = new Uint8Array(await crypto.subtle.encrypt({
        name: 'AES-GCM',
        iv: nonce,
        additionalData: new TextEncoder().encode(`smackchat.backup.v1.${channelId}`),
    }, aes, rawKey));
    const out = new Uint8Array(1 + nonce.length + cipher.length);
    out[0] = 2;
    out.set(nonce, 1);
    out.set(cipher, 13);

    return bytesToB64(out);
}

async function openBackup(master, channelId, wrapped) {
    const blob = b64ToBytes(wrapped);
    const aes = await crypto.subtle.importKey('raw', master, 'AES-GCM', false, ['decrypt']);

    return new Uint8Array(await crypto.subtle.decrypt({
        name: 'AES-GCM',
        iv: blob.slice(1, 13),
        additionalData: new TextEncoder().encode(`smackchat.backup.v1.${channelId}`),
    }, aes, blob.slice(13)));
}

function persistMaster(userId, raw) {
    masterKey = raw;

    try {
        sessionStorage.setItem(masterStorageKey(userId), bytesToB64(raw));
    } catch {
        /* private mode can block sessionStorage */
    }
}

function restoreMaster(userId) {
    if (masterKey) {
        return masterKey;
    }

    try {
        const stored = sessionStorage.getItem(masterStorageKey(userId));
        if (stored) {
            masterKey = b64ToBytes(stored);
        }
    } catch {
        masterKey = null;
    }

    return masterKey;
}

function clearMaster(userId) {
    masterKey = null;

    try {
        if (userId) {
            sessionStorage.removeItem(masterStorageKey(userId));
        }
    } catch {
        /* ignore */
    }
}

export function forgetEncryption() {
    clearMaster(activeUserId);
    activeUserId = null;
    identity = null;
    channelKeys.clear();
    backedUpChannels.clear();
    shareInflight.clear();
    shareCheckedAt.clear();
    missedAt.clear();
    keysOnTheirWay.clear();
    shareTimers.forEach((timer) => clearTimeout(timer));
    shareTimers.clear();
    shareQueue = Promise.resolve();
    heldQueue = Promise.resolve();
    backupQueue = Promise.resolve();
}

async function openVaultRecord(vault, password) {
    const salt = b64ToBytes(vault.salt);
    const blob = b64ToBytes(vault.wrapped_master);
    const kek = await deriveKek(password, salt);

    return new Uint8Array(await crypto.subtle.decrypt({
        name: 'AES-GCM',
        iv: blob.slice(1, 13),
        additionalData: new TextEncoder().encode('smackchat.vault.v1'),
    }, kek, blob.slice(13)));
}

async function sealVaultRecord(master, password) {
    const salt = crypto.getRandomValues(new Uint8Array(16));
    const kek = await deriveKek(password, salt);
    const nonce = crypto.getRandomValues(new Uint8Array(12));
    const cipher = new Uint8Array(await crypto.subtle.encrypt({
        name: 'AES-GCM',
        iv: nonce,
        additionalData: new TextEncoder().encode('smackchat.vault.v1'),
    }, kek, master));
    const out = new Uint8Array(1 + nonce.length + cipher.length);
    out[0] = 1;
    out.set(nonce, 1);
    out.set(cipher, 13);

    return {
        salt: bytesToB64(salt),
        wrapped_master: bytesToB64(out),
    };
}

export async function unlockEncryption(password) {
    if (!password || !activeUserId || !globalThis.crypto?.subtle) {
        return false;
    }

    let { data } = await api.get('/e2e/vault');

    if (!data.vault) {
        const provisional = crypto.getRandomValues(new Uint8Array(32));
        const sealed = await sealVaultRecord(provisional, password);
        const created = await api.put('/e2e/vault', sealed);
        // Another browser may have won the create race — always unlock whatever the server kept.
        data = { vault: created.data.vault };
    }

    const master = await openVaultRecord(data.vault, password);
    persistMaster(activeUserId, master);
    backedUpChannels.clear();

    for (const [channelId, raw] of channelKeys.entries()) {
        await rememberBackup({ id: channelId }, raw).catch(() => {});
    }

    return true;
}

export async function ensureDevice(userId) {
    if (!userId || !globalThis.crypto?.subtle || !globalThis.localStorage) {
        return null;
    }

    if (identity?.userId === userId && identity.privateKey) {
        restoreMaster(userId);

        return identity;
    }

    if (identity?.userId !== userId) {
        channelKeys.clear();
        backedUpChannels.clear();
        shareCheckedAt.clear();
        missedAt.clear();
        clearMaster(identity?.userId);
    }

    activeUserId = userId;
    restoreMaster(userId);
    const key = storageKey(userId);
    let stored = null;

    try {
        stored = JSON.parse(localStorage.getItem(key) || 'null');
    } catch {
        stored = null;
    }

    let privateKey;
    let publicKey;

    if (stored?.jwk && stored.publicKey) {
        privateKey = await crypto.subtle.importKey(
            'jwk',
            stored.jwk,
            { name: 'ECDH', namedCurve: 'P-256' },
            true,
            ['deriveBits'],
        );
        publicKey = stored.publicKey;
    } else {
        const pair = await crypto.subtle.generateKey(
            { name: 'ECDH', namedCurve: 'P-256' },
            true,
            ['deriveBits'],
        );
        publicKey = bytesToB64(new Uint8Array(await crypto.subtle.exportKey('raw', pair.publicKey)));
        stored = {
            jwk: await crypto.subtle.exportKey('jwk', pair.privateKey),
            publicKey,
        };
        localStorage.setItem(key, JSON.stringify(stored));
        privateKey = pair.privateKey;
    }

    const { data } = await api.post('/e2e/devices', { public_key: publicKey });
    stored.deviceId = data.device.id;
    localStorage.setItem(key, JSON.stringify(stored));
    identity = {
        userId,
        deviceId: data.device.id,
        privateKey,
        publicKey,
    };

    return identity;
}

async function bundleFor(office, channel) {
    const { data } = await api.get(`/workspaces/${office.slug}/channels/${channel.slug}/keys`);

    return data;
}

/**
 * What this device needs to know of a conversation's key: its own copy, whether anyone has one,
 * and the devices still without. One conversation's answer and the answer for all of them
 * (`keysFor`) are both read as this.
 */
function viewOf(bundle, me) {
    return {
        wrap: bundle.wraps.find((item) => item.device_id === me.deviceId)?.wrapped || null,
        started: bundle.wraps.length > 0,
        missing: bundle.devices.filter((device) => !bundle.wraps.some((item) => item.device_id === device.id)),
        backedUp: false,
    };
}

/**
 * Every conversation at once, by channel id: one request where there was one for each.
 * Null when the server could not say.
 */
async function keysFor(office, me) {
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/keys`, { params: { device: me.deviceId } });
        const devices = new Map(data.devices.map((device) => [device.id, device]));

        return new Map(data.channels.map((entry) => [entry.id, {
            wrap: entry.wrap || null,
            started: entry.started,
            missing: entry.missing.map((id) => devices.get(id)).filter(Boolean),
            backedUp: entry.backed_up,
        }]));
    } catch {
        return null;
    }
}

async function rememberBackup(channel, raw) {
    const master = restoreMaster(activeUserId);
    if (!master || !channel?.id || backedUpChannels.has(channel.id)) {
        return;
    }

    const wrapped = await sealBackup(master, channel.id, raw);
    await api.put('/e2e/vault/channels', {
        channels: [{ channel_id: channel.id, wrapped }],
    });
    backedUpChannels.add(channel.id);
}

async function publishWraps(office, channel, wraps) {
    if (!wraps.length) {
        return bundleFor(office, channel);
    }

    try {
        const { data } = await api.put(`/workspaces/${office.slug}/channels/${channel.slug}/keys`, { wraps });

        return data;
    } catch (error) {
        if (error?.response?.status !== 409) {
            throw error;
        }

        return bundleFor(office, channel);
    }
}

async function wrapsForDevices(raw, devices) {
    const wraps = [];

    for (const device of devices) {
        wraps.push({
            device_id: device.id,
            wrapped: await wrapRaw(raw, device.public_key, device.id),
        });
    }

    return wraps;
}

async function shareMissing(office, channel, raw, { force = false } = {}) {
    if (!office?.slug || !channel?.slug || !channel?.id || shareInflight.has(channel.id)) {
        return;
    }

    if (!force && !shareDue(channel)) {
        return;
    }

    shareInflight.add(channel.id);
    shareCheckedAt.set(channel.id, Date.now());

    try {
        const bundle = await bundleFor(office, channel);
        await shareTo(office, channel, raw, bundle.devices.filter((device) => !bundle.wraps.some((item) => item.device_id === device.id)));
    } finally {
        shareInflight.delete(channel.id);
    }
}

/** Ably says when someone needs a key (`keys.needed`), so looking is only a safety net. */
function shareDue(channel) {
    return Date.now() - (shareCheckedAt.get(channel.id) || 0) >= (realtimeConnected() ? 600000 : 60000);
}

/** Give a conversation's key to the devices that were found without it. */
async function shareTo(office, channel, raw, missing) {
    shareCheckedAt.set(channel.id, Date.now());

    if (missing.length) {
        await publishWraps(office, channel, await wrapsForDevices(raw, missing));
    }
}

/** The same, in its turn: many conversations together are a burst the server has to absorb. */
function shareInTurn(office, channel, raw, missing) {
    shareCheckedAt.set(channel.id, Date.now());

    if (missing.length) {
        shareQueue = shareQueue.then(() => shareTo(office, channel, raw, missing)).catch(() => {});
    }
}

/**
 * Give the keys this device holds to whoever is missing them: one question for all the
 * conversations, and an answer only where a device is without. When the server does not
 * answer, nothing more is asked of it until the next round.
 */
function shareHeld(office, { force = false } = {}) {
    heldQueue = heldQueue.then(async () => {
        const due = (office?.channels || []).filter((channel) => channel?.id && channel.slug
            && channelKeys.has(channel.id) && (force || shareDue(channel)));
        if (!due.length || !office.slug) {
            return;
        }

        const me = await ensureDevice(activeUserId);
        const views = me ? await keysFor(office, me) : null;

        for (const channel of views ? due : []) {
            const raw = channelKeys.get(channel.id);
            const view = views.get(channel.id);
            if (raw && view) {
                await shareTo(office, channel, raw, view.missing).catch(() => {});
            }
        }
    }).catch(() => {});

    return heldQueue;
}

function queueShareMissing(office, channel, raw, options = {}) {
    if (!channel?.id) {
        return;
    }

    clearTimeout(shareTimers.get(channel.id));
    shareTimers.set(channel.id, setTimeout(() => {
        // One channel after the other: together they are a burst the server has to absorb.
        shareQueue = shareQueue.then(() => shareMissing(office, channel, raw, options)).catch(() => {});
    }, 75));
}

/** Someone has a new device, or joined a channel: give them the keys this device holds. */
export function shareWithNewDevices(office) {
    return shareHeld(office, { force: true });
}

/** A teammate handed out keys, so what was locked is worth asking for again. */
export function retryMissingKeys() {
    missedAt.clear();
}

async function recoverFromVault(office, channel, me, view) {
    const master = restoreMaster(activeUserId);
    if (!master) {
        return null;
    }

    const { data } = await api.get(`/e2e/vault/channels/${channel.id}`);
    if (!data.backup?.wrapped) {
        return null;
    }

    const raw = await openBackup(master, channel.id, data.backup.wrapped);
    const mine = view.missing.filter((device) => device.user_id === me.userId);

    if (mine.length) {
        await publishWraps(office, channel, await wrapsForDevices(raw, mine));
    }

    return raw;
}

/**
 * A conversation's key. `view` is what the answer for all conversations said about this one,
 * so that it is not asked for again.
 */
export async function sessionKey(office, channel, { patient = false, view = null } = {}) {
    if (!office?.slug || !channel?.id || !activeUserId) {
        return null;
    }

    if (channelKeys.has(channel.id)) {
        const cached = channelKeys.get(channel.id);
        if (view) {
            shareInTurn(office, channel, cached, view.missing);
        } else {
            queueShareMissing(office, channel, cached);
        }
        backUp(channel, cached, view);

        return cached;
    }

    if (patient && !view && Date.now() - (missedAt.get(channel.id) || 0) < MISS_WAIT) {
        return null;
    }

    if (!keysOnTheirWay.has(channel.id)) {
        keysOnTheirWay.set(channel.id, fetchKey(office, channel, view).finally(() => keysOnTheirWay.delete(channel.id)));
    }

    return keysOnTheirWay.get(channel.id);
}

/** Keep a copy in the vault, in its turn, unless the server said it has one. */
function backUp(channel, raw, view) {
    if (view?.backedUp) {
        backedUpChannels.add(channel.id);
    }
    if (backedUpChannels.has(channel.id)) {
        return;
    }

    backupQueue = backupQueue.then(() => rememberBackup(channel, raw)).catch(() => {});
}

async function fetchKey(office, channel, given = null) {
    const me = await ensureDevice(activeUserId);
    if (!me) {
        return null;
    }

    let view = given || viewOf(await bundleFor(office, channel), me);

    if (!view.wrap && !view.started && view.missing.some((device) => device.id === me.deviceId)) {
        // Nobody has a key yet, so this device makes it for everyone in the conversation.
        const made = crypto.getRandomValues(new Uint8Array(32));
        view = viewOf(await publishWraps(office, channel, await wrapsForDevices(made, view.missing)), me);
        // Someone may have made one in the same moment. What the server kept is the key.
    }

    if (!view.wrap) {
        try {
            const recovered = await recoverFromVault(office, channel, me, view);
            if (recovered) {
                channelKeys.set(channel.id, recovered);
                queueShareMissing(office, channel, recovered, { force: true });

                return recovered;
            }
        } catch {
            /* vault missing or password not unlocked yet */
        }

        missedAt.set(channel.id, Date.now());

        return null;
    }

    const raw = await unwrapRaw(view.wrap, me);
    channelKeys.set(channel.id, raw);
    // The answer above already says who is missing the key.
    shareInTurn(office, channel, raw, view.missing);
    backUp(channel, raw, view);

    return raw;
}

export async function syncChannelKeys(office) {
    if (!office?.slug || !activeUserId) {
        return;
    }

    const me = await ensureDevice(activeUserId);
    if (!me) {
        return;
    }

    const channels = (office.channels || []).filter((channel) => channel?.id && channel?.slug);
    if (channels.every((channel) => channelKeys.has(channel.id))) {
        // The office was loaded again and this device has every key already.
        shareHeld(office);

        return;
    }

    const views = await keysFor(office, me);
    if (!views) {
        // The server did not answer. A conversation asks for its own key when it is opened.
        return;
    }

    for (const channel of channels) {
        const view = views.get(channel.id);
        if (!view) {
            // Not in the answer: it was made or opened to this person a moment ago.
            continue;
        }

        try {
            await sessionKey(office, channel, { patient: true, view });
        } catch {
            /* keep going; locked channels retry later */
        }
    }
}

export function shareKnownChannelKeys(office) {
    return shareHeld(office);
}

export async function sealDocument(office, channel, document) {
    const raw = await sessionKey(office, channel);

    if (!raw) {
        throw new Error('This conversation is still waiting for a key from a teammate who already has it. Sign in again on a device that can read the chat, or wait for that device to come online.');
    }

    const aes = await crypto.subtle.importKey('raw', raw, 'AES-GCM', false, ['encrypt']);
    const nonce = crypto.getRandomValues(new Uint8Array(12));
    const cipher = new Uint8Array(await crypto.subtle.encrypt({
        name: 'AES-GCM',
        iv: nonce,
        additionalData: new TextEncoder().encode(`smackchat.message.v1.${channel.id}`),
    }, aes, new TextEncoder().encode(JSON.stringify(document))));
    const out = new Uint8Array(1 + nonce.length + cipher.length);
    out[0] = 1;
    out.set(nonce, 1);
    out.set(cipher, 13);

    return bytesToB64(out);
}

export function plainText(node) {
    if (!node || typeof node !== 'object') {
        return '';
    }

    const type = node.type || '';

    if (type === 'text') {
        return String(node.text || '');
    }

    if (type === 'mention') {
        return `@${node.attrs?.label || 'someone'}`;
    }

    if (type === 'hardBreak') {
        return '\n';
    }

    let text = '';

    for (const child of node.content || []) {
        text += plainText(child);
    }

    if (['paragraph', 'heading', 'listItem', 'blockquote', 'codeBlock'].includes(type)) {
        text += '\n';
    }

    return text;
}

function excerptFor(text, attachmentCount) {
    const flat = text.replace(/\s+/g, ' ').trim();

    if (flat) {
        return flat.length > 90 ? `${flat.slice(0, 89)}…` : flat;
    }

    if (attachmentCount === 1) {
        return 'Sent an attachment';
    }

    if (attachmentCount > 1) {
        return `Sent ${attachmentCount} attachments`;
    }

    return '';
}

export function snippetAround(text, needle) {
    const flat = text.replace(/\s+/g, ' ').trim();
    const at = flat.toLowerCase().indexOf(needle.trim().toLowerCase());
    const start = at < 0 ? 0 : Math.max(0, at - 46);
    const slice = flat.slice(start, start + 150);

    return `${start > 0 ? '…' : ''}${slice}${flat.length > start + 150 ? '…' : ''}`;
}

/** One import for each conversation key, not one for each message. */
const openingKeys = new WeakMap();

function openingKey(raw) {
    if (!openingKeys.has(raw)) {
        openingKeys.set(raw, crypto.subtle.importKey('raw', raw, 'AES-GCM', false, ['decrypt']));
    }

    return openingKeys.get(raw);
}

async function openSealed(aes, channelId, sealed) {
    const blob = b64ToBytes(sealed);
    const plain = await crypto.subtle.decrypt({
        name: 'AES-GCM',
        iv: blob.slice(1, 13),
        additionalData: new TextEncoder().encode(`smackchat.message.v1.${channelId}`),
    }, aes, blob.slice(13));

    return JSON.parse(new TextDecoder().decode(plain));
}

/** Options that people added to a poll are sealed one by one. One that does not open leaves the rest readable. */
async function openPoll(aes, channelId, poll) {
    const options = await Promise.all(poll.options.map(async (option) => {
        if (!option.sealed) return option;
        const text = await openSealed(aes, channelId, option.sealed).then((document) => optionText(document, option.key)).catch(() => null);

        return { ...option, text };
    }));

    return { ...poll, options };
}

export async function revealMessage(office, message) {
    if (!message || message.deleted || message.cipher !== 'e2e' || message.document || !message.sealed) {
        return message;
    }

    const channel = office.channels?.find((item) => item.id === message.channel_id);

    if (!channel) {
        return { ...message, locked: true };
    }

    try {
        const raw = await sessionKey(office, channel, { patient: true });

        if (!raw) {
            return { ...message, locked: true };
        }

        const aes = await openingKey(raw);
        const document = await openSealed(aes, channel.id, message.sealed);
        const text = plainText(document).trim();

        return {
            ...message,
            document,
            text,
            poll: message.poll ? await openPoll(aes, channel.id, message.poll) : null,
            excerpt: document.poll ? excerptFor(`Poll: ${document.poll.question}`) : excerptFor(text, message.attachments?.length || 0),
            locked: false,
        };
    } catch {
        return { ...message, locked: true };
    }
}

export async function revealChannels(office) {
    for (const channel of office.channels || []) {
        if (!channel.latest_sealed) {
            continue;
        }

        const message = await revealMessage(office, {
            channel_id: channel.id,
            cipher: 'e2e',
            sealed: channel.latest_sealed,
            deleted: false,
            attachments: [],
        });

        if (message.excerpt) {
            channel.excerpt = message.excerpt;
        }
    }
}

export async function searchMessages(office, needle, channelSlug = null) {
    const params = {};

    if (channelSlug) {
        params.channel = channelSlug;
    }

    const { data } = await api.get(`/workspaces/${office.slug}/search`, { params });
    const query = needle.trim().toLowerCase();
    const results = [];

    for (const result of data.results || []) {
        const message = await revealMessage(office, result.message);
        const text = (message.text || '').replace(/\s+/g, ' ').trim();

        if (!text.toLowerCase().includes(query)) {
            continue;
        }

        results.push({
            ...result,
            message,
            snippet: snippetAround(text, needle.trim()),
        });

        if (results.length >= 60) {
            break;
        }
    }

    return results;
}
