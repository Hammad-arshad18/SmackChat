import { defineStore } from 'pinia';
import api from '@/api';
import { forgetPictures } from '@/feedFiles';
import { applyReaction, mergeFeed, withOlder, withPost } from '@/lib/feed';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

/**
 * The company feed as this person has it open. It stays while they are on other pages, so coming
 * back shows it at once, and it then asks only for what changed.
 */
let asked = 0;
let linkAsked = 0;
/** Reactions that are on their way: what the server says meanwhile is older than what was tapped. */
const tapping = new Map();

export const useFeedStore = defineStore('feed', {
    state: () => ({
        slug: null,
        posts: [],
        /** New posts of others that are not shown yet, so that nothing moves under someone who is reading. */
        fresh: [],
        /** A post that was opened by a link to it, alone. It is kept apart: it may be far older than what is loaded. */
        linked: null,
        linkFailed: '',
        hasMore: false,
        syncedAt: null,
        loaded: false,
        failed: '',
        loadingMore: false,
        uploads: { direct: false, types: {} },
        /** This person's own posts that wait for their time: how many, and the posts once the list was opened. */
        scheduledCount: 0,
        scheduled: null,
        /** When this tab last posted: the event that follows is not news here. */
        postedAt: 0,
    }),
    getters: {
        timeline: (state) => state.posts.filter((post) => !post.pinned_at),
        newest: (state) => state.posts.reduce((max, post) => Math.max(max, post.id), 0),
    },
    actions: {
        path(rest = '') {
            return `/workspaces/${this.slug}/feed${rest}`;
        },
        /** The first page, or what changed since it. False when the server did not answer. */
        async sync(slug) {
            if (this.slug !== slug) this.reset(slug);

            return this.loaded ? this.refresh() : this.load();
        },
        async load() {
            const mine = ++asked;
            try {
                const { data } = await api.get(this.path());
                // Another company was opened meanwhile.
                if (mine !== asked) return true;
                this.posts = [...data.pinned, ...data.posts];
                this.fresh = [];
                this.hasMore = data.has_more;
                this.syncedAt = data.synced_at;
                this.uploads = data.uploads;
                this.scheduledCount = data.scheduled;
                if (this.scheduled) this.loadScheduled();
                this.loaded = true;
                this.failed = '';

                return true;
            } catch (error) {
                if (mine === asked && !this.loaded) this.failed = error?.response?.data?.message || 'The feed did not load.';

                return false;
            }
        },
        async more() {
            const oldest = this.timeline.at(-1)?.id;
            if (!this.hasMore || this.loadingMore) return true;
            // Everything that was loaded is gone or pinned: there is no place to go on from.
            if (!oldest) return this.load();

            const mine = asked;
            this.loadingMore = true;
            try {
                const { data } = await api.get(this.path(), { params: { before: oldest } });
                if (mine !== asked) return true;
                this.posts = withOlder(this.posts, data.posts);
                this.hasMore = data.has_more;

                return true;
            } catch {
                return false;
            } finally {
                this.loadingMore = false;
            }
        },
        async refresh() {
            const mine = asked;
            try {
                const { data } = await api.get(this.path('/changes'), { params: { since: this.syncedAt } });
                if (mine !== asked) return true;
                if (data.reset) return this.load();

                const gone = this.posts.filter((post) => data.removed.includes(post.id));
                const merged = mergeFeed(this.posts, { changed: data.posts.filter((post) => !tapping.has(post.id)), removed: data.removed }, !this.hasMore);
                this.posts = merged.posts;
                this.fresh = [...merged.fresh, ...this.fresh.filter((post) => !data.removed.includes(post.id) && !merged.fresh.some((item) => item.id === post.id))];
                this.syncedAt = data.synced_at;
                gone.forEach((post) => forgetPictures(post.files));
                // A post of their own arrived, perhaps one that waited: the list of those is asked for again.
                if (this.scheduledCount && data.posts.some((post) => post.author.id === useAuthStore().user?.id)) this.loadScheduled();
                if (this.linked) {
                    if (data.removed.includes(this.linked.id)) this.unlink('This post was deleted.');
                    else this.linked = data.posts.find((post) => post.id === this.linked.id) || this.linked;
                }

                return true;
            } catch {
                return false;
            }
        },
        /** The person asked for the new posts, or is at the top where they belong. */
        showFresh() {
            if (!this.fresh.length) return;
            this.posts = this.fresh.reduce(withPost, this.posts);
            this.fresh = [];
        },
        /** Opens one post by itself, for a link to it. */
        async openLinked(slug, ref) {
            // The page may open on a link, before anything of this company's feed was asked for.
            if (this.slug !== slug) this.reset(slug);
            const mine = ++linkAsked;
            this.linked = null;
            this.linkFailed = '';
            try {
                const { data } = await api.get(this.path(`/posts/${ref}`));
                if (mine === linkAsked) this.linked = data.post;
            } catch (error) {
                if (mine === linkAsked) this.linkFailed = error?.response?.status === 404 ? 'This post was deleted.' : (error?.response?.data?.message || 'The post did not load.');
            }
        },
        unlink(why = '') {
            linkAsked += 1;
            this.linked = null;
            this.linkFailed = why;
        },
        /**
         * Whether a post has a place among the ones that are loaded. An older one does not while there
         * is more to load: put in, it would be taken for the end of the list, and what lies between
         * would never be asked for.
         */
        holds(post) {
            const oldest = this.timeline.at(-1)?.id ?? Infinity;

            return Boolean(post.pinned_at) || !this.hasMore || post.id >= oldest || post.id > this.newest;
        },
        /** A post this person made or changed: the answer of the server goes straight in. */
        put(post) {
            if (this.linked?.id === post.id) this.linked = post;
            this.posts = this.holds(post) ? withPost(this.posts, post) : this.posts.filter((item) => item.id !== post.id);
            this.fresh = this.fresh.filter((item) => item.id !== post.id);
        },
        patch(id, changes) {
            this.posts = this.posts.map((post) => (post.id === id ? { ...post, ...changes } : post));
            if (this.linked?.id === id) this.linked = { ...this.linked, ...changes };
        },
        drop(id) {
            const post = this.posts.find((item) => item.id === id) || (this.linked?.id === id ? this.linked : null);
            forgetPictures(post?.files);
            this.posts = this.posts.filter((item) => item.id !== id);
            if (this.linked?.id === id) this.unlink('This post was deleted.');
        },
        async publish(body) {
            this.postedAt = Date.now();
            const { data } = await api.post(this.path('/posts'), body);
            // It waits for its time: not on the feed, and news to nobody.
            if (data.post.scheduled_for) {
                if (!data.replayed) this.keepScheduled(data.post);

                return data.post;
            }
            this.postedAt = Date.now();
            this.showFresh();
            this.put(data.post);

            return data.post;
        },
        /** False when the server did not answer. */
        async loadScheduled() {
            const mine = asked;
            try {
                const { data } = await api.get(this.path('/scheduled'));
                if (mine !== asked) return true;
                this.scheduled = data.posts;
                this.scheduledCount = data.posts.length;

                return true;
            } catch {
                return false;
            }
        },
        keepScheduled(post) {
            const others = (this.scheduled || []).filter((item) => item.id !== post.id);
            if (this.scheduled) this.scheduled = [...others, post].sort((a, b) => a.scheduled_for.localeCompare(b.scheduled_for) || a.id - b.id);
            else this.scheduledCount += 1;
            if (this.scheduled) this.scheduledCount = this.scheduled.length;
        },
        dropScheduled(post) {
            forgetPictures(post.files);
            if (this.scheduled) this.scheduled = this.scheduled.filter((item) => item.id !== post.id);
            this.scheduledCount = this.scheduled ? this.scheduled.length : Math.max(0, this.scheduledCount - 1);
        },
        /** Other words, another time, or both, for a post that waits. */
        async reschedule(post, body) {
            const { data } = await api.patch(this.path(`/scheduled/${post.ref}`), body);
            this.keepScheduled(data.post);
        },
        /** Posted without waiting for its time. */
        async postNow(post) {
            this.postedAt = Date.now();
            const { data } = await api.post(this.path(`/scheduled/${post.ref}/publish`));
            this.postedAt = Date.now();
            this.dropScheduled(post);
            this.showFresh();
            this.put(data.post);
        },
        async unschedule(post) {
            await api.delete(this.path(`/scheduled/${post.ref}`));
            this.dropScheduled(post);
        },
        async edit(post, body) {
            const { data } = await api.patch(this.path(`/posts/${post.ref}`), body);
            this.put(data.post);
        },
        async remove(post) {
            await api.delete(this.path(`/posts/${post.ref}`));
            this.drop(post.id);
        },
        async pin(post, on) {
            const { data } = await api[on ? 'put' : 'delete'](this.path(`/posts/${post.ref}/pin`));
            this.put(data.post);
        },
        /** Shown at once. The last tap is what counts, and what the server says to it. */
        async react(post, emoji, on) {
            const turn = (tapping.get(post.id) || 0) + 1;
            tapping.set(post.id, turn);
            const before = post.reactions;
            this.patch(post.id, { reactions: applyReaction(before, emoji, on, useAuthStore().user?.id) });
            try {
                const { data } = await api.put(this.path(`/posts/${post.ref}/reactions`), { emoji, on });
                if (tapping.get(post.id) === turn) this.put(data.post);
            } catch (error) {
                if (tapping.get(post.id) === turn) this.patch(post.id, { reactions: before });
                throw error;
            } finally {
                if (tapping.get(post.id) === turn) tapping.delete(post.id);
            }
        },
        /** The newest post was on the screen: the count in the menu starts after it. */
        async seen() {
            const office = useOfficeStore();
            const newest = this.newest;
            if (!newest || !office.workspace?.feed?.unseen) return;

            office.workspace = { ...office.workspace, feed: { ...office.workspace.feed, unseen: 0 } };
            await api.post(this.path('/seen'), { post_id: newest }).catch(() => {});
        },
        reset(slug = null) {
            asked += 1;
            tapping.clear();
            this.$reset();
            this.slug = slug;
        },
    },
});
