import { defineStore } from 'pinia';
import api, { ensureCsrf } from '@/api';
import { ensureDevice, forgetEncryption, unlockEncryption } from '@/e2e';
import { forgetOutbox } from '@/outbox';
import { clearFeedPictures } from '@/feedFiles';
import { clearAttachmentCache } from '@/lib/attachments';
import { sendFromPlace } from '@/lib/place';
import { WELCOME } from '@/lib/welcome';
import { disablePush } from '@/push';

export const useAuthStore = defineStore('auth', {
    state: () => ({
        user: null,
        ready: false,
    }),
    actions: {
        async bootEncryption(userId, password = null) {
            if (!userId) {
                return;
            }

            await ensureDevice(userId);
            if (password) {
                await unlockEncryption(password);
            }
        },
        async fetchMe() {
            try {
                const { data } = await api.get('/me');
                this.user = data.user;
                if (data.user?.id) {
                    await this.bootEncryption(data.user.id).catch(() => {});
                }
            } catch {
                this.user = null;
            } finally {
                this.ready = true;
            }
        },
        /* Someone can be added to a workspace while this tab is open. A failure keeps the list as it is. */
        async refreshWorkspaces() {
            try {
                const { data } = await api.get('/workspaces');
                if (this.user) this.user.workspaces = data.workspaces;
            } catch {
                // The list from sign-in still stands.
            }
        },
        async register(payload) {
            await ensureCsrf();
            const { data } = await api.post('/register', payload);

            return data;
        },
        async verifyRegistration(payload) {
            await ensureCsrf();
            const { password, ...body } = payload;
            const { data } = await api.post('/register/verify', body);
            this.user = data.user;
            this.ready = true;
            if (data.user?.id) {
                await this.bootEncryption(data.user.id, password).catch(() => {});
            }

            return data.workspace_slug;
        },
        async resendRegistrationCode(email) {
            await ensureCsrf();
            const { data } = await api.post('/register/resend', { email });

            return data;
        },
        async login(payload) {
            await ensureCsrf();
            const { data } = await sendFromPlace((coords) => api.post('/login', { ...payload, ...coords }));
            this.user = data.user;
            this.ready = true;
            if (data.user?.id) {
                await this.bootEncryption(data.user.id, payload.password).catch(() => {});
            }
        },
        async updateProfile(payload) {
            const { data } = await api.patch('/me', payload);
            this.user = data.user;

            return data.user;
        },
        /** The welcome of this version was closed. When the server does not hear it, it comes once more on the next visit. */
        sawWelcome() {
            this.user.welcome_seen = WELCOME;
            api.patch('/me', { welcome_seen: WELCOME }).catch(() => {});
        },
        async updateAvatar(file) {
            const body = new FormData();
            body.append('avatar', file);
            const { data } = await api.post('/me/avatar', body);
            this.user = data.user;

            return data.user;
        },
        async removeAvatar() {
            const { data } = await api.delete('/me/avatar');
            this.user = data.user;

            return data.user;
        },
        async logout() {
            await disablePush().catch(() => {});
            await api.post('/logout');
            forgetOutbox(this.user?.id);
            forgetEncryption();
            await clearAttachmentCache().catch(() => {});
            await clearFeedPictures().catch(() => {});
            this.user = null;
        },
        async adopt(user, password = null) {
            this.user = user;
            this.ready = true;
            if (user?.id) {
                await this.bootEncryption(user.id, password).catch(() => {});
            }
        },
    },
});
