import { defineStore } from 'pinia';
import { hrTabs } from '@/lib/hr';
import api from '@/api';
import { deliverMessage, deliverRead, forgetConversations, keepConversations } from '@/conversations';
import { ensureDevice, retryMissingKeys, revealChannels, revealMessage, shareKnownChannelKeys, shareWithNewDevices, syncChannelKeys } from '@/e2e';
import { sendFromPlace } from '@/lib/place';
import { stopOutbox } from '@/outbox';
import { refreshDelay } from '@/lib/feed';
import { createPoll } from '@/lib/poll';
import { isViewingMessage } from '@/push';
import { bindOffice, followChannels, realtimeBoundTo, realtimeConnected, stopRealtime } from '@/realtime';
import { useAssistantStore } from '@/stores/assistant';
import { useAuthStore } from '@/stores/auth';
import { useFeedStore } from '@/stores/feed';
import { useNoticeStore } from '@/stores/notices';

let channelRefreshTimer = null;
let memberRefreshTimer = null;
let keyShareTimer = null;
let floorTimer = null;
let leaveTimer = null;
let payrollTimer = null;
let assetTimer = null;
let supplyTimer = null;
let hrTimer = null;
let recruitmentTimer = null;
let feedTimer = null;
let polls = [];

/** Many punches at nine o'clock become one reload, and not every manager's at the same moment. */
function queueFloorRefresh(store) {
    if (!store.can('attendance.view') || floorTimer) {
        return;
    }

    floorTimer = setTimeout(() => {
        floorTimer = null;
        store.refreshFloor();
        window.dispatchEvent(new CustomEvent('smack-attendance'));
    }, 800 + Math.random() * 1200);
}

function shiftVersion(day) {
    // A machine day can lose its check-out when someone returns, so events alone do not order it.
    if (day?.version) {
        return day.version;
    }

    const events = day?.events || [];
    const last = events.reduce((max, event) => Math.max(max, Date.parse(event.happened_at) || 0), 0);

    return last * 1000 + events.length;
}

/**
 * With Ably these only catch what it missed. Without it they are how anything
 * arrives. A tab nobody is looking at asks little or nothing, and catches up
 * when it is looked at.
 */
function startPolls(store) {
    stopPolls();
    const every = (live, polling, hiddenPolling = null) => ({ hidden }) => {
        if (realtimeConnected()) return hidden ? null : live;

        return hidden ? hiddenPolling : polling;
    };
    const mayWatchFloor = () => store.can('attendance.view');

    polls = [
        createPoll(() => store.refreshChannels(), every(120000, 10000, 60000)),
        createPoll(() => store.refreshMembers(), every(120000, 60000)),
        createPoll(() => store.refreshToday(), every(300000, 30000, 120000)),
        createPoll(async () => { if (mayWatchFloor()) await store.loadFloor(); }, every(300000, 60000)),
    ];
    polls.forEach((poll) => poll.start());
}

function stopPolls() {
    polls.forEach((poll) => poll.stop());
    polls = [];
}

function queueChannelRefresh(store) {
    clearTimeout(channelRefreshTimer);
    channelRefreshTimer = setTimeout(() => {
        store.refreshChannels().catch(() => {});
    }, 1500);
}

/** Everyone hears a workspace event at once, so each waits a moment of its own. */
function queueMemberRefresh(store) {
    clearTimeout(memberRefreshTimer);
    memberRefreshTimer = setTimeout(() => {
        store.refreshMembers().catch(() => {});
    }, 300 + Math.random() * 1200);
}

/** Who is away and the count in the menu come with the members; an open page about leave looks again too. */
function queueLeaveRefresh(store) {
    queueMemberRefresh(store);
    clearTimeout(leaveTimer);
    leaveTimer = setTimeout(() => window.dispatchEvent(new CustomEvent('smack-leave')), 300 + Math.random() * 1200);
}

/** What waits for this person comes with the members; an open payroll page looks again too. */
function queuePayrollRefresh(store) {
    queueMemberRefresh(store);
    clearTimeout(payrollTimer);
    payrollTimer = setTimeout(() => window.dispatchEvent(new CustomEvent('smack-payroll')), 300 + Math.random() * 1200);
}

/** The same for assets. */
function queueAssetRefresh(store) {
    queueMemberRefresh(store);
    clearTimeout(assetTimer);
    assetTimer = setTimeout(() => window.dispatchEvent(new CustomEvent('smack-assets')), 300 + Math.random() * 1200);
}

/** The same for supplies requests. */
function queueSupplyRefresh(store) {
    queueMemberRefresh(store);
    clearTimeout(supplyTimer);
    supplyTimer = setTimeout(() => window.dispatchEvent(new CustomEvent('smack-supplies')), 300 + Math.random() * 1200);
}

/** The same for recruitment. */
function queueRecruitmentRefresh(store) {
    queueMemberRefresh(store);
    clearTimeout(recruitmentTimer);
    recruitmentTimer = setTimeout(() => window.dispatchEvent(new CustomEvent('smack-recruitment')), 300 + Math.random() * 1200);
}

/** The same for HR management. */
function queueHrRefresh(store) {
    queueMemberRefresh(store);
    clearTimeout(hrTimer);
    hrTimer = setTimeout(() => window.dispatchEvent(new CustomEvent('smack-hr')), 300 + Math.random() * 1200);
}

/**
 * The feed is different: a reaction is not a reason for every tab to ask who works here. Only an open
 * feed looks, each tab after a wait of its own, and a burst of events is one look. A new post is
 * counted here, and the next list of people puts the count right.
 */
function queueFeedRefresh(store, posted) {
    const feed = store.workspace?.feed;
    if (posted && feed?.enabled && Date.now() - useFeedStore().postedAt > 5000) {
        store.workspace = { ...store.workspace, feed: { ...feed, unseen: feed.unseen + 1 } };
    }
    if (feedTimer) return;

    feedTimer = setTimeout(() => {
        feedTimer = null;
        window.dispatchEvent(new CustomEvent('smack-feed'));
    }, refreshDelay(store.members.length || undefined));
}

function queueKeyShare(store) {
    clearTimeout(keyShareTimer);
    keyShareTimer = setTimeout(() => shareWithNewDevices(store), 300 + Math.random() * 1500);
}

export const useOfficeStore = defineStore('office', {
    state: () => ({
        workspace: null,
        channels: [],
        members: [],
        invitations: [],
        today: null,
        /** What waits for this person's decision, of every kind, and whether they ever decide on anything. */
        approvals: { shown: false, waiting: 0 },
        floorRows: [],
        monthRows: [],
        loadedMonth: null,
        typing: '',
    }),
    getters: {
        slug: (state) => state.workspace?.slug,
        manages: (state) => ['owner', 'admin'].includes(state.workspace?.role),
        /** The owner can do all of lib/permissions.js, an admin all but payroll and approving employee documents. Beyond that, what the owner gave them. */
        can: (state) => (permission) => Boolean(state.workspace?.permissions?.includes(permission)),
        /** Whether the company uses this part of HR management: a key of HR_FEATURES in lib/hr.js. */
        hr: (state) => (feature) => Boolean(state.workspace?.hr?.features?.includes(feature)),
        /** The tabs of the HR page this person has. None: the page is not there for them. */
        hrTabs() {
            return hrTabs(this.hr, this.can);
        },
        /** False when this person's office uses only the attendance machine. */
        punchesHere: (state) => state.workspace?.attendance?.type !== 'machine',
        /** Whether this person's punches can need the position of their device. */
        needsLocation() {
            return this.punchesHere && Boolean(this.workspace?.location_restricted) && this.workspace.location_mode !== 'network';
        },
        isOwner: (state) => state.workspace?.role === 'owner',
        rooms: (state) => state.channels.filter((channel) => channel.type === 'public' || channel.type === 'private'),
        directs: (state) => state.channels.filter((channel) => channel.type === 'dm'),
        timesheet: (state) => state.channels.find((channel) => channel.type === 'attendance'),
        /** The viewer's own leave today, if any: { type, half, until }. */
        myLeave: (state) => state.members.find((member) => member.id === useAuthStore().user?.id)?.on_leave || null,
        totalUnread: (state) => state.channels.reduce((total, channel) => total + (channel.unread || 0), 0),
        catchUp: (state) => state.channels
            .filter((channel) => channel.unread > 0)
            .sort((a, b) => (b.last_at || '').localeCompare(a.last_at || '')),
        onlineMembers: (state) => state.members.filter((member) => member.online || member.id === useAuthStore().user?.id),
        awayMembers: (state) => state.members.filter((member) => !member.online && member.id !== useAuthStore().user?.id),
        myFloorRow: (state) => state.floorRows.find((row) => row.user_id === state.today?.user_id) || null,
        activeFloor: (state) => state.floorRows.filter((row) => row.status === 'open' || row.status === 'on_break'),
    },
    actions: {
        async load(slug) {
            const [workspace, channels, members, today, floor] = await Promise.all([
                api.get(`/workspaces/${slug}`),
                api.get(`/workspaces/${slug}/channels`),
                api.get(`/workspaces/${slug}/members`),
                api.get(`/workspaces/${slug}/attendance/today`),
                api.get(`/workspaces/${slug}/attendance/floor`).catch(() => ({ data: { rows: [] } })),
            ]);

            this.workspace = workspace.data.workspace;
            this.channels = channels.data.channels;
            this.members = members.data.members;
            this.invitations = members.data.invitations;
            this.approvals = members.data.approvals;
            useNoticeStore().sync(slug, members.data.notices).catch(() => {});
            this.today = today.data.day;
            this.floorRows = floor.data.rows || [];
            const userId = useAuthStore().user?.id;
            if (userId) {
                try {
                    await ensureDevice(userId);
                    await syncChannelKeys(this);
                    await revealChannels(this);
                } catch {
                    /* channel list still loads; sending waits until a device key is ready */
                }
            }
            // Saving the schedule loads the office again; the open line stays.
            if (realtimeBoundTo(this.workspace.id)) {
                followChannels(this.channels.map((channel) => channel.id));
            } else {
                this.reconnectRealtime();
            }
            startPolls(this);
        },
        applyShift(day) {
            if (!day || (this.today && shiftVersion(day) < shiftVersion(this.today))) {
                return;
            }

            this.today = day;

            // One live floor row per person — replace by user, never append a second copy.
            const floorIndex = this.floorRows.findIndex((row) => Number(row.user_id) === Number(day.user_id));
            if (floorIndex !== -1) {
                this.floorRows.splice(floorIndex, 1, { ...this.floorRows[floorIndex], ...day });
            } else if (day.status === 'open' || day.status === 'on_break') {
                this.floorRows.push(day);
            }

            const monthIndex = this.monthRows.findIndex((row) => row.id === day.id);
            if (monthIndex !== -1) {
                this.monthRows.splice(monthIndex, 1, { ...this.monthRows[monthIndex], ...day });
            } else if (day.id) {
                this.monthRows.push(day);
            }
        },
        async refreshToday() {
            if (!this.slug) {
                return;
            }

            const { data } = await api.get(`/workspaces/${this.slug}/attendance/today`);

            if (data.day) {
                this.applyShift(data.day);

                return;
            }

            if (!this.today || this.today.status === 'completed') {
                this.today = null;
            }
        },
        ingest(payload) {
            this.deliver(payload);
        },
        async deliver(payload) {
            let next = payload;
            if (payload?.message?.cipher === 'e2e') {
                next = { ...payload, message: await revealMessage(this, payload.message) };
            }
            deliverMessage(this, useAuthStore().user?.id, next);
            window.dispatchEvent(new CustomEvent('smack-message', { detail: next }));
            const message = next?.message;
            const channel = this.channels.find((item) => item.id === message?.channel_id);

            if (['message.reacted', 'poll.changed'].includes(next?.event)) {
                return;
            }

            // An edit, a delete, or a channel this list does not have yet.
            if (next?.event !== 'message.created' || !channel || !message) {
                queueChannelRefresh(this);

                return;
            }

            // The message says all the list needs. `latest_id` keeps a message
            // the list was loaded with from being counted twice.
            if (this.noteLatest(message)) {
                if (message.user?.id !== useAuthStore().user?.id && !isViewingMessage(channel.id, message.parent_id)) {
                    channel.unread = (channel.unread || 0) + 1;
                }
            }
        },
        /** Shows a message as the latest of its conversation in the list. False when the list knew it. */
        noteLatest(message) {
            const channel = this.channels.find((item) => item.id === message.channel_id);
            if (!channel || message.id <= (channel.latest_id || 0)) {
                return false;
            }

            channel.latest_id = message.id;
            channel.excerpt = message.excerpt || channel.excerpt;
            channel.last_at = message.created_at || channel.last_at;

            return true;
        },
        scheduleRefresh() {
            queueChannelRefresh(this);
        },
        async refreshChannels() {
            if (!this.slug) {
                return;
            }

            const { data } = await api.get(`/workspaces/${this.slug}/channels`);
            this.channels = data.channels;
            keepConversations(this, useAuthStore().user?.id);
            shareKnownChannelKeys(this);
            followChannels(this.channels.map((channel) => channel.id));
            await revealChannels(this);
        },
        reconnectRealtime() {
            if (!this.workspace) {
                return;
            }

            bindOffice(
                this.workspace,
                this.channels,
                useAuthStore().user?.id,
                (payload) => this.ingest(payload),
                (payload) => this.applyShift(payload?.day),
                (event) => this.onOfficeEvent(event),
                (channelId, payload) => {
                    window.dispatchEvent(new CustomEvent('smack-call', { detail: { channelId, ...payload } }));
                },
                (channelId, place) => deliverRead(this, useAuthStore().user?.id, channelId, place),
                (notice) => useNoticeStore().receive(notice),
            );
        },
        onOfficeEvent(event) {
            if (event === 'attendance.changed') {
                queueFloorRefresh(this);
            }
            if (['member.joined', 'member.changed', 'assistant.changed'].includes(event)) {
                queueMemberRefresh(this);
            }
            if (event === 'leave.changed') {
                queueLeaveRefresh(this);
            }
            if (event === 'payroll.changed') {
                queuePayrollRefresh(this);
            }
            if (event === 'assets.changed') {
                queueAssetRefresh(this);
            }
            // Told to too many people to say it to each of them.
            if (event === 'notices.changed') {
                queueMemberRefresh(this);
            }
            if (event === 'supplies.changed') {
                queueSupplyRefresh(this);
            }
            if (event === 'hr.changed') {
                queueHrRefresh(this);
            }
            if (event === 'recruitment.changed') {
                queueRecruitmentRefresh(this);
            }
            if (event === 'feed.posted' || event === 'feed.changed') {
                queueFeedRefresh(this, event === 'feed.posted');
            }
            if (['member.joined', 'channel.created', 'channel.changed'].includes(event)) {
                queueChannelRefresh(this);
            }
            // A new device, or someone let into a channel, cannot read it until a teammate shares the key.
            if (event === 'keys.needed' || event === 'channel.changed') {
                queueKeyShare(this);
            }
            if (event === 'keys.shared') {
                retryMissingKeys();
                window.dispatchEvent(new CustomEvent('smack-keys'));
                revealChannels(this).catch(() => {});
            }
        },
        async refreshMembers() {
            if (!this.slug) {
                return;
            }

            let answer;
            try {
                answer = await api.get(`/workspaces/${this.slug}/members`);
            } catch (error) {
                // Removed, or their access was revoked, while this tab was open. Shell.vue takes them out.
                if (error?.response?.status === 403 && error.response.data?.message) {
                    window.dispatchEvent(new CustomEvent('smack-shut-out', { detail: error.response.data.message }));
                }
                throw error;
            }
            const { data } = answer;
            this.members = data.members;
            this.invitations = data.invitations;
            this.approvals = data.approvals;
            useNoticeStore().sync(this.slug, data.notices).catch(() => {});
            // An owner or admin turned it on or off, or chose another model.
            if (this.workspace && JSON.stringify(this.workspace.assistant) !== JSON.stringify(data.assistant)) {
                this.workspace = { ...this.workspace, assistant: data.assistant };
            }
            if (this.workspace && JSON.stringify(this.workspace.payroll) !== JSON.stringify(data.payroll)) {
                this.workspace = { ...this.workspace, payroll: data.payroll };
            }
            if (this.workspace && JSON.stringify(this.workspace.assets) !== JSON.stringify(data.assets)) {
                this.workspace = { ...this.workspace, assets: data.assets };
            }
            if (this.workspace && JSON.stringify(this.workspace.supplies) !== JSON.stringify(data.supplies)) {
                this.workspace = { ...this.workspace, supplies: data.supplies };
            }
            if (this.workspace && JSON.stringify(this.workspace.recruitment) !== JSON.stringify(data.recruitment)) {
                this.workspace = { ...this.workspace, recruitment: data.recruitment };
            }
            if (this.workspace && JSON.stringify(this.workspace.hr) !== JSON.stringify(data.hr)) {
                this.workspace = { ...this.workspace, hr: data.hr };
            }
            if (this.workspace && JSON.stringify(this.workspace.feed) !== JSON.stringify(data.feed)) {
                this.workspace = { ...this.workspace, feed: data.feed };
            }
            await this.applyAccess(data.viewer);
        },
        /** The owner may change someone's access while their tab is open. */
        async applyAccess(viewer) {
            const before = this.workspace;
            if (!viewer || !before || (viewer.role === before.role && String(viewer.permissions) === String(before.permissions))) {
                return;
            }

            const sawEveryone = this.can('attendance.view');
            const moderated = this.can('chat.moderate');
            this.workspace = { ...before, role: viewer.role, permissions: viewer.permissions };

            if (this.can('attendance.view') !== sawEveryone) {
                await this.refreshFloor();
                window.dispatchEvent(new CustomEvent('smack-attendance'));
            }
            // Whether they can send in a limited channel comes with the channel list.
            if (this.can('chat.moderate') !== moderated) {
                await this.refreshChannels();
            }
        },
        async updateLogo(file) {
            const body = new FormData();
            body.append('logo', file);
            const { data } = await api.post(`/workspaces/${this.slug}/logo`, body);
            this.workspace = { ...this.workspace, ...data.workspace };
            return data.workspace;
        },
        async removeLogo() {
            const { data } = await api.delete(`/workspaces/${this.slug}/logo`);
            this.workspace = { ...this.workspace, ...data.workspace };
            return data.workspace;
        },
        async loadFloor() {
            if (!this.slug) {
                return;
            }

            const { data } = await api.get(`/workspaces/${this.slug}/attendance/floor`);
            this.floorRows = data.rows || [];
        },
        /** For the side of other work: a floor that did not load is no reason to fail that. */
        async refreshFloor() {
            await this.loadFloor().catch(() => {});
        },
        /** The viewer's own days. The team's month is for the Attendance page, which asks for it itself. */
        async loadMonth(month) {
            if (!this.slug) {
                return [];
            }

            const { data } = await api.get(`/workspaces/${this.slug}/attendance`, { params: { month, mine: 1 } });
            this.monthRows = data.rows;
            this.loadedMonth = month;

            return data.rows;
        },
        async markAllRead() {
            await api.post(`/workspaces/${this.slug}/channels/read-all`);
            this.channels = this.channels.map((channel) => ({ ...channel, unread: 0 }));
        },
        async punch(action) {
            const url = `/workspaces/${this.slug}/attendance/punch`;
            const { data } = await sendFromPlace((coords) => api.post(url, { action, ...coords }));
            this.today = data.day;

            if (data.message) {
                const posted = { event: 'message.created', message: data.message };
                deliverMessage(this, useAuthStore().user?.id, posted, { own: true });
                window.dispatchEvent(new CustomEvent('smack-message', { detail: posted }));
            }

            // The punch is made. A list that did not load is no reason to say that it failed.
            await Promise.all([this.refreshChannels().catch(() => {}), this.refreshFloor()]);

            return data;
        },
        reset() {
            stopPolls();
            [channelRefreshTimer, memberRefreshTimer, keyShareTimer, floorTimer, leaveTimer, payrollTimer, assetTimer, supplyTimer, hrTimer, recruitmentTimer, feedTimer].forEach((timer) => clearTimeout(timer));
            floorTimer = null;
            feedTimer = null;
            useFeedStore().reset();
            stopRealtime();
            forgetConversations();
            stopOutbox();
            useAssistantStore().reset();
            this.workspace = null;
            this.channels = [];
            this.members = [];
            this.invitations = [];
            this.today = null;
            this.approvals = { shown: false, waiting: 0 };
            useNoticeStore().reset();
            this.floorRows = [];
            this.monthRows = [];
            this.loadedMonth = null;
        },
    },
});
