import { defineStore } from 'pinia';
import api from '@/api';
import { ensureDevice, revealChannels, revealMessage, shareKnownChannelKeys, syncChannelKeys } from '@/e2e';
import { sendFromPlace } from '@/lib/place';
import { bindOffice, realtimeConnected, stopRealtime, subscribeChannel } from '@/realtime';
import { useAuthStore } from '@/stores/auth';

let channelRefreshTimer = null;
let shiftPoll = null;
let officePoll = null;
let floorTimer = null;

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

function watchOffice(store) {
    clearTimeout(officePoll);

    const tick = async () => {
        if (!store.slug) {
            return;
        }

        try {
            await Promise.all([store.refreshMembers(), store.refreshChannels(), store.can('attendance.view') && store.floorRows.some((row) => row.source !== 'app') ? store.refreshFloor() : null]);
        } catch {
            /* retry next tick */
        }

        if (!store.slug) {
            return;
        }

        const wait = realtimeConnected() ? 30000 : 8000;
        officePoll = setTimeout(tick, wait);
    };

    const wait = realtimeConnected() ? 30000 : 8000;
    officePoll = setTimeout(tick, wait);
}

function watchShift(store) {
    clearTimeout(shiftPoll);

    const tick = async () => {
        if (!store.slug) {
            return;
        }

        try {
            await store.refreshToday();
        } catch {
            /* the next pass retries */
        }

        if (!store.slug) {
            return;
        }

        shiftPoll = setTimeout(tick, shiftWait(store));
    };

    shiftPoll = setTimeout(tick, shiftWait(store));
}

function shiftWait(store) {
    if (realtimeConnected()) {
        return 20000;
    }

    const status = store.today?.status;

    return status === 'open' || status === 'on_break' ? 5000 : 8000;
}

function queueChannelRefresh(store) {
    clearTimeout(channelRefreshTimer);
    channelRefreshTimer = setTimeout(() => {
        store.refreshChannels();
    }, 1500);
}

export const useOfficeStore = defineStore('office', {
    state: () => ({
        workspace: null,
        channels: [],
        members: [],
        invitations: [],
        today: null,
        floorRows: [],
        monthRows: [],
        loadedMonth: null,
        typing: '',
    }),
    getters: {
        slug: (state) => state.workspace?.slug,
        manages: (state) => ['owner', 'admin'].includes(state.workspace?.role),
        /** Owners and admins can do all of lib/permissions.js; a member, what the owner gave them. */
        can: (state) => (permission) => Boolean(state.workspace?.permissions?.includes(permission)),
        /** False when this person's office uses only the attendance machine. */
        punchesHere: (state) => state.workspace?.attendance?.type !== 'machine',
        isOwner: (state) => state.workspace?.role === 'owner',
        rooms: (state) => state.channels.filter((channel) => channel.type === 'public' || channel.type === 'private'),
        directs: (state) => state.channels.filter((channel) => channel.type === 'dm'),
        timesheet: (state) => state.channels.find((channel) => channel.type === 'attendance'),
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
            bindOffice(
                this.workspace,
                this.channels,
                userId,
                (payload) => this.ingest(payload),
                (payload) => this.applyShift(payload?.day),
                async (event) => {
                    if (event === 'attendance.changed') {
                        queueFloorRefresh(this);
                    }
                    if (event === 'member.joined' || event === 'channel.created') {
                        await Promise.all([this.refreshMembers(), this.refreshChannels()]);
                    }
                },
                (channelId, payload) => {
                    window.dispatchEvent(new CustomEvent('smack-call', { detail: { channelId, ...payload } }));
                },
            );
            watchShift(this);
            watchOffice(this);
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
            window.dispatchEvent(new CustomEvent('smack-message', { detail: next }));
            const message = next?.message;
            const channel = this.channels.find((item) => item.id === message?.channel_id);

            if (next?.event !== 'message.reacted' && channel && message) {
                channel.excerpt = message.excerpt || channel.excerpt;
                channel.last_at = message.created_at || channel.last_at;
            }

            if (next?.event !== 'message.reacted') {
                queueChannelRefresh(this);
            }
        },
        scheduleRefresh() {
            queueChannelRefresh(this);
        },
        async refreshChannels() {
            if (!this.slug) {
                return;
            }

            const previousIds = new Set(this.channels.map((c) => c.id));
            const { data } = await api.get(`/workspaces/${this.slug}/channels`);
            this.channels = data.channels;
            shareKnownChannelKeys(this);
            await revealChannels(this);

            if (this.workspace?.id) {
                for (const channel of this.channels) {
                    if (!previousIds.has(channel.id)) {
                        subscribeChannel(
                            this.workspace.id,
                            channel.id,
                            (payload) => this.ingest(payload),
                            (channelId, payload) => {
                                window.dispatchEvent(new CustomEvent('smack-call', { detail: { channelId, ...payload } }));
                            },
                        );
                    }
                }
            }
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
                async (event) => {
                    if (event === 'attendance.changed') {
                        queueFloorRefresh(this);
                    }
                    if (event === 'member.joined' || event === 'channel.created') {
                        await Promise.all([this.refreshMembers(), this.refreshChannels()]);
                    }
                },
                (channelId, payload) => {
                    window.dispatchEvent(new CustomEvent('smack-call', { detail: { channelId, ...payload } }));
                },
            );
        },
        async refreshMembers() {
            const { data } = await api.get(`/workspaces/${this.slug}/members`);
            this.members = data.members;
            this.invitations = data.invitations;
            await this.applyAccess(data.viewer);
        },
        /** The owner may change someone's access while their tab is open. */
        async applyAccess(viewer) {
            const before = this.workspace;
            if (!viewer || !before || (viewer.role === before.role && String(viewer.permissions) === String(before.permissions))) {
                return;
            }

            const sawEveryone = this.can('attendance.view');
            this.workspace = { ...before, role: viewer.role, permissions: viewer.permissions };

            if (this.can('attendance.view') !== sawEveryone) {
                await this.refreshFloor();
                window.dispatchEvent(new CustomEvent('smack-attendance'));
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
        async refreshFloor() {
            if (!this.slug) {
                return;
            }

            const { data } = await api.get(`/workspaces/${this.slug}/attendance/floor`).catch(() => ({ data: { rows: [] } }));
            this.floorRows = data.rows || [];
        },
        async loadMonth(month) {
            if (!this.slug) {
                return [];
            }

            const { data } = await api.get(`/workspaces/${this.slug}/attendance`, { params: { month } });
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
                window.dispatchEvent(new CustomEvent('smack-message', { detail: { event: 'message.created', message: data.message } }));
            }

            await Promise.all([this.refreshChannels(), this.refreshFloor()]);

            return data;
        },
        reset() {
            clearTimeout(shiftPoll);
            shiftPoll = null;
            clearTimeout(officePoll);
            officePoll = null;
            clearTimeout(floorTimer);
            floorTimer = null;
            stopRealtime();
            this.workspace = null;
            this.channels = [];
            this.members = [];
            this.invitations = [];
            this.today = null;
            this.floorRows = [];
            this.monthRows = [];
            this.loadedMonth = null;
        },
    },
});
