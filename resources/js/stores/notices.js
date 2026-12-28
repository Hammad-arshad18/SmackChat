import { defineStore } from 'pinia';
import api from '@/api';
import { freshIn, readBy, withNotice } from '@/lib/notices';

/**
 * What this person was told: requests to decide on, answers to theirs. It comes live through Ably, and
 * without that with the members, which every tab asks for. `smack-notice` on `window` is for saying it.
 */
export const useNoticeStore = defineStore('notices', {
    state: () => ({ slug: null, list: [], unread: 0, latest: 0 }),
    actions: {
        /** What the server knows now. Looks only when something changed. */
        async sync(slug, status) {
            const first = this.slug !== slug;
            if (first) Object.assign(this, { slug, list: [], unread: 0, latest: 0 });
            if (!first && status.latest === this.latest && status.unread === this.unread) return;
            await this.load(!first);
        },
        async load(say = true) {
            const slug = this.slug;
            const { data } = await api.get(`/workspaces/${slug}/notices`);
            if (slug !== this.slug) return;
            const fresh = say ? freshIn(data.notices, this.latest) : [];
            this.list = data.notices;
            this.unread = data.unread;
            this.latest = Math.max(this.latest, data.latest);
            // After a long time away it is one line, not twenty.
            if (fresh.length) window.dispatchEvent(new CustomEvent('smack-notice', { detail: { notices: fresh } }));
        },
        receive(notice) {
            if (!notice?.id || this.list.some((row) => row.id === notice.id)) return;
            this.list = withNotice(this.list, notice);
            this.unread = this.list.filter((row) => !row.read).length;
            this.latest = Math.max(this.latest, notice.id);
            window.dispatchEvent(new CustomEvent('smack-notice', { detail: { notices: [notice] } }));
        },
        async read(ids = null) {
            if (ids ? !ids.length : !this.unread) return;
            const slug = this.slug;
            this.list = this.list.map((row) => (!ids || ids.includes(row.id) ? { ...row, read: true } : row));
            this.unread = ids ? Math.max(0, this.unread - ids.length) : 0;
            const { data } = await api.post(`/workspaces/${slug}/notices/read`, ids ? { ids } : {});
            if (slug === this.slug) this.unread = data.unread;
        },
        /** The page that a notice is about is open. */
        opened(path) {
            this.read(readBy(this.list, path)).catch(() => {});
        },
        reset() {
            this.$reset();
        },
    },
});
