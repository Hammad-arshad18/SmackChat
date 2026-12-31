<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { errorText } from '@/api';
import EmojiPicker from '@/components/EmojiPicker.vue';
import PostBox from '@/components/feed/PostBox.vue';
import PostCard from '@/components/feed/PostCard.vue';
import ScheduledPosts from '@/components/feed/ScheduledPosts.vue';
import FeedPicture from '@/components/feed/FeedPicture.vue';
import { openFiles } from '@/feedFiles';
import { documentKind, feedDigest, feedPollWait } from '@/lib/feed';
import { realtimeConnected } from '@/realtime';
import { useRefresh } from '@/refresh';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** The company feed: what people showed each other, newest first, with the pinned posts on top. */
const office = useOfficeStore();
const feed = useFeedStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const page = ref(null);
const sentinel = ref(null);
const reactionPop = ref(null);
const reactionFor = ref(null);
const moreFailed = ref(false);

const settings = computed(() => office.workspace.feed);
/** Beside the posts on a wide screen: what people come back to look for. */
const digest = computed(() => feedDigest(feed.posts));
const showRail = computed(() => !single.value && feed.loaded && feed.posts.length > 0);
const openPictures = (index) => openFiles(office.slug, digest.value.pictures.map((item) => item.file), index);
const openDocument = (file) => openFiles(office.slug, [file], 0);
const postsLabel = (count) => (count === 1 ? '1 post' : `${count} posts`);
const single = computed(() => (typeof route.query.post === 'string' ? route.query.post : ''));
const atTop = () => (page.value?.scrollTop || 0) < 200;
const watching = () => document.visibilityState === 'visible' && document.hasFocus();

/** New posts go in while the person is at the top; further down they wait behind a button. */
function settle() {
    if (single.value || !feed.loaded) return;
    if (atTop()) feed.showFresh();
    // Seen is what was on the screen of someone who is looking.
    if (atTop() && watching() && !feed.fresh.length) feed.seen();
}

async function sync() {
    // A tab nobody looks at asks nothing. It catches up when it is looked at again.
    if (document.visibilityState === 'hidden' && feed.loaded) return true;
    const worked = await feed.sync(office.slug);
    settle();

    return worked;
}
// Without a live line nothing says that someone reacted or commented, so the open page looks itself.
useRefresh('smack-feed', sync, ({ hidden }) => feedPollWait(realtimeConnected(), hidden));

async function showFresh() {
    feed.showFresh();
    await nextTick();
    page.value?.scrollTo({ top: 0, behavior: 'smooth' });
    settle();
}

let watcher = null;
async function loadMore() {
    moreFailed.value = !await feed.more();
}
onMounted(() => {
    // The page scrolls, not the window.
    watcher = new IntersectionObserver((entries) => {
        if (entries.some((entry) => entry.isIntersecting) && !moreFailed.value) loadMore();
    }, { root: page.value, rootMargin: '600px 0px' });
    window.addEventListener('focus', settle);
});
// The mark at the end of the list is only there while there is more to load.
watch(sentinel, (element) => {
    watcher?.disconnect();
    if (element) watcher?.observe(element);
});
onBeforeUnmount(() => {
    watcher?.disconnect();
    window.removeEventListener('focus', settle);
});

watch(single, (ref) => (ref ? feed.openLinked(office.slug, ref) : feed.unlink()), { immediate: true });
const linkedPost = computed(() => feed.linked);
const linkFailed = computed(() => feed.linkFailed);
const whole = () => router.replace({ query: {} });

function pick(event, post) {
    reactionFor.value = post;
    reactionPop.value.toggle(event);
}
async function picked(emoji) {
    reactionPop.value?.hide();
    try {
        await feed.react(reactionFor.value, emoji, true);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Feed', detail: errorText(error), life: 5000 });
    }
}
</script>

<template>
    <div ref="page" class="page feed-page" @scroll.passive="settle">
        <!-- Outside the columns, so that it takes no room and nothing moves when it comes. -->
        <div v-if="feed.fresh.length && !single" class="feed-fresh-bar">
            <button type="button" class="feed-fresh" @click="showFresh">
                <i class="pi pi-arrow-up" aria-hidden="true" /> {{ feed.fresh.length === 1 ? '1 new post' : `${feed.fresh.length} new posts` }}
            </button>
        </div>

        <div class="feed-layout" :class="{ railed: showRail }">
            <h1 class="sr-only">Feed of {{ office.workspace.name }}</h1>
            <div class="feed-column">
                <template v-if="single">
                    <button type="button" class="feed-back" @click="whole"><i class="pi pi-arrow-left" aria-hidden="true" /> The whole feed</button>
                    <div v-if="linkFailed" class="feed-empty"><span class="feed-empty-mark"><i class="pi pi-images" aria-hidden="true" /></span><h2>{{ linkFailed }}</h2><p>It may have been taken down by whoever posted it or by a moderator.</p></div>
                    <div v-else-if="!linkedPost" class="feed-ghost" aria-hidden="true"><span /><span /><span /></div>
                    <PostCard v-else :key="linkedPost.id" :post="linkedPost" open @pick="pick" />
                </template>

                <template v-else>
                    <PostBox v-if="settings.can_post && feed.loaded" />
                    <p v-else-if="feed.loaded" class="feed-note"><i class="pi pi-megaphone" aria-hidden="true" /> <span>Only people the owner chose post here. You can read{{ settings.comments ? ', comment' : '' }}{{ settings.reactions ? ' and react' : '' }}.</span></p>

                    <ScheduledPosts v-if="feed.loaded" />

                    <div v-if="feed.failed" class="feed-empty"><span class="feed-empty-mark"><i class="pi pi-wifi" aria-hidden="true" /></span><h2>The feed did not load</h2><p>{{ feed.failed }}</p><Button label="Try again" severity="secondary" outlined @click="sync" /></div>
                    <template v-else-if="!feed.loaded">
                        <div v-for="ghost in 2" :key="ghost" class="feed-ghost" aria-hidden="true"><span /><span /><span /></div>
                    </template>
                    <template v-else>
                        <PostCard v-for="post in feed.posts" :key="post.id" :post="post" @pick="pick" />
                        <div v-if="!feed.posts.length" class="feed-empty">
                            <span class="feed-empty-mark"><i class="pi pi-images" aria-hidden="true" /></span>
                            <h2>Nothing here yet</h2>
                            <p>{{ settings.can_post ? 'Pictures from the office, a new policy, the plan for next quarter: the first post is yours.' : 'Posts will show up here as soon as someone shares one.' }}</p>
                        </div>
                        <div v-if="feed.hasMore" ref="sentinel" class="feed-more">
                            <Button v-if="moreFailed" label="Show older posts" severity="secondary" outlined @click="loadMore" />
                            <div v-else class="feed-ghost" aria-hidden="true"><span /><span /><span /></div>
                        </div>
                        <p v-else-if="feed.posts.length > 5" class="feed-end">You have seen it all</p>
                    </template>
                </template>
            </div>

            <aside v-if="showRail" class="feed-rail" aria-label="From the feed">
                <section v-if="digest.pictures.length" class="feed-rail-block">
                    <h2>Recent pictures</h2>
                    <div class="feed-rail-pictures">
                        <button v-for="(item, index) in digest.pictures" :key="item.file.ref" type="button" :aria-label="`Open ${item.file.name}, posted by ${item.post.author.name}`" @click="openPictures(index)">
                            <FeedPicture :file="item.file" :slug="office.slug" />
                        </button>
                    </div>
                </section>
                <section v-if="digest.documents.length" class="feed-rail-block">
                    <h2>Documents</h2>
                    <ul class="feed-rail-list">
                        <li v-for="item in digest.documents" :key="item.file.ref">
                            <button type="button" class="feed-rail-row" :class="documentKind(item.file.extension).tone" @click="openDocument(item.file)">
                                <span class="feed-document-badge" aria-hidden="true"><i :class="documentKind(item.file.extension).icon" /></span>
                                <span class="feed-document-name"><strong>{{ item.file.name }}</strong><small>From {{ item.post.author.name }}</small></span>
                            </button>
                        </li>
                    </ul>
                </section>
                <section v-if="digest.people.length" class="feed-rail-block">
                    <h2>Posting lately</h2>
                    <ul class="feed-rail-list">
                        <li v-for="item in digest.people" :key="item.person.id" class="feed-rail-person">
                            <PersonAvatar :person="item.person" />
                            <span class="feed-document-name"><strong>{{ item.person.name }}</strong><small>{{ postsLabel(item.posts) }}</small></span>
                        </li>
                    </ul>
                </section>
            </aside>
        </div>

        <Popover ref="reactionPop">
            <EmojiPicker for-reactions @select="picked" />
        </Popover>
    </div>
</template>
