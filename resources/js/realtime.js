import Ably from 'ably';
import api from '@/api';
import { retryWait, spread } from '@/lib/poll';

let client = null;
let live = false;
let ready = Promise.resolve(false);
let bound = null;
let pass = null;
let renewing = null;
let restartTimer = null;
let failures = 0;
const subscriptions = [];

export function whenRealtime() {
    return ready;
}

/** True only while the line is open. A client that lost its connection is not live. */
export function realtimeConnected() {
    return live;
}

export function realtimeBoundTo(workspaceId) {
    return bound?.workspaceId === workspaceId;
}

function setLive(next) {
    if (live === next) return;
    live = next;
    // Polls change pace on this, and catch up on what was missed.
    window.dispatchEvent(new CustomEvent('smack-live', { detail: { live } }));
}

async function fetchPass(slug) {
    const { data } = await api.get('/realtime/token', { params: slug ? { workspace: slug } : {} });

    return data.enabled && data.token ? data : null;
}

/** Ably asks here for its first pass and for every later one, before the old one runs out. */
async function authorize(slug, callback) {
    try {
        const next = pass || await fetchPass(slug);
        pass = null;
        if (!next) throw new Error('Realtime is off for this workspace.');
        // Without `issued` Ably does not take this for a pass, and never connects.
        callback(null, { token: next.token, issued: Date.now(), expires: next.expires, clientId: String(next.clientId) });
    } catch (error) {
        callback(error?.message || 'No realtime pass.', null);
    }
}

/**
 * Connect for one workspace. A workspace may bring its own Ably app, so the
 * token request names the workspace; the server picks that office's key.
 */
export function bindOffice(workspace, channels, userId, onMessage, onShift, onWorkspaceEvent, onCallEvent, onRead, onNotice) {
    stopRealtime();

    if (!workspace?.id) {
        return ready;
    }

    bound = {
        workspaceId: workspace.id,
        slug: workspace.slug,
        userId,
        channelIds: new Set(channels.map((channel) => channel.id)),
        onMessage,
        onShift,
        onWorkspaceEvent,
        onCallEvent,
        onRead,
        onNotice,
    };
    failures = 0;
    // No key anywhere: polling is the plan, so there is nothing to ask for.
    ready = workspace.realtime?.mode === 'polling' ? Promise.resolve(false) : connect(bound);

    return ready;
}

async function connect(office) {
    let first = null;

    try {
        first = await fetchPass(office.slug);
    } catch (error) {
        restartLater(office, error);

        return false;
    }

    if (bound !== office) {
        return false;
    }

    if (!first) {
        restartLater(office);

        return false;
    }

    closeClient();
    pass = first;
    client = new Ably.Realtime({
        authCallback: (params, callback) => authorize(office.slug, callback),
        clientId: String(first.clientId),
        disconnectedRetryTimeout: 30000,
        suspendedRetryTimeout: 60000,
    });
    const mine = client;

    client.connection.on((change) => {
        if (client !== mine) return;
        setLive(change.current === 'connected');
        if (change.current === 'connected') failures = 0;
        // Ably gives up for good in this state. Start again, later each time.
        if (change.current === 'failed') restartLater(office);
    });

    office.channelIds.forEach((channelId) => listenToChannel(office, channelId));

    if (office.userId) {
        listen(`smackchat:ws:${office.workspaceId}:shift:${office.userId}`, 'shift', (message) => office.onShift(message.data));
        // The same channel: nobody else can listen to it.
        listen(`smackchat:ws:${office.workspaceId}:shift:${office.userId}`, 'notice', (message) => office.onNotice?.(message.data));
    }

    if (office.onWorkspaceEvent) {
        listen(`smackchat:ws:${office.workspaceId}:events`, null, (message) => office.onWorkspaceEvent(message.name, message.data));
    }

    return true;
}

function restartLater(office, error = null) {
    if (bound !== office) return;
    failures += 1;
    clearTimeout(restartTimer);
    // The first tries of a struggling server come slowly: 20 s, 40 s, up to 5 minutes.
    restartTimer = setTimeout(() => {
        if (bound === office) ready = connect(office);
    }, spread(retryWait(failures + 2, error)));
}

function listen(name, event, handler) {
    const channel = client.channels.get(name);
    // A channel this person may no longer read refuses; the polls still cover the rest.
    Promise.resolve(event ? channel.subscribe(event, handler) : channel.subscribe(handler)).catch(() => {});
    const unsubscribe = () => (event ? channel.unsubscribe(event, handler) : channel.unsubscribe(handler));
    subscriptions.push(unsubscribe);
}

function listenToChannel(office, channelId) {
    const name = `smackchat:ws:${office.workspaceId}:ch:${channelId}`;
    listen(name, 'message', (message) => office.onMessage(message.data));

    if (office.onCallEvent) {
        listen(name, 'call', (message) => office.onCallEvent(channelId, message.data));
    }

    if (office.onRead) {
        listen(name, 'read', (message) => office.onRead(channelId, message.data));
    }
}

/**
 * Listen to channels this person was just let into. A pass names the channels
 * it opens, so a new one comes first; without it Ably refuses the channel.
 */
export async function followChannels(channelIds) {
    const office = bound;
    const fresh = office ? channelIds.filter((id) => !office.channelIds.has(id)) : [];

    if (!fresh.length) return;
    fresh.forEach((id) => office.channelIds.add(id));
    const mine = client;
    if (!mine) return;

    renewing ??= mine.auth.authorize().catch(() => {}).finally(() => { renewing = null; });
    await renewing;
    if (client === mine && bound === office) fresh.forEach((id) => listenToChannel(office, id));
}

export function publishTyping(workspaceId, channelId, payload) {
    if (!live) {
        return;
    }

    client.channels.get(`smackchat:ws:${workspaceId}:typing:${channelId}`).publish('typing', payload).catch(() => {});
}

export function watchTyping(workspaceId, channelId, handler) {
    if (!client) {
        return () => {};
    }

    const channel = client.channels.get(`smackchat:ws:${workspaceId}:typing:${channelId}`);
    const listener = (message) => handler(message.data);
    Promise.resolve(channel.subscribe('typing', listener)).catch(() => {});

    return () => channel.unsubscribe('typing', listener);
}

function closeClient() {
    subscriptions.splice(0).forEach((unsubscribe) => unsubscribe());
    const old = client;
    client = null;
    pass = null;
    old?.close();
    setLive(false);
}

export function stopRealtime() {
    bound = null;
    clearTimeout(restartTimer);
    ready = Promise.resolve(false);
    closeClient();
}
