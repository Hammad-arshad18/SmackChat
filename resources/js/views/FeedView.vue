<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { errorText } from '@/api';
import EmojiPicker from '@/components/EmojiPicker.vue';
import PostBox from '@/components/feed/PostBox.vue';
import PinnedPosts from '@/components/feed/PinnedPosts.vue';
import PostCard from '@/components/feed/PostCard.vue';
import FeedPicture from '@/components/feed/FeedPicture.vue';
import FileMark from '@/components/feed/FileMark.vue';
import PostGhost from '@/components/feed/PostGhost.vue';
import ScheduledPosts from '@/components/feed/ScheduledPosts.vue';
import UiDateLeaf from '@/components/ui/UiDateLeaf.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiFaces from '@/components/ui/UiFaces.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import { openFiles } from '@/feedFiles';
import { feedDigest, feedPollWait, inDays } from '@/lib/feed';
import { usePageName } from '@/page';
import { realtimeConnected } from '@/realtime';
import { useRefresh } from '@/refresh';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';
import { formatFullDay, isoDate } from '@/time';
import { useToast } from '@/toast';

/** The company feed: what people showed each other, day by day, with a line for each pinned post on top. */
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
/** As many pictures as fill their rows: the first takes four places of the three beside each other. */
const mosaic = computed(() => {
    const count = digest.value.pictures.length;

    return digest.value.pictures.slice(0, count > 4 ? Math.floor(count / 3) * 3 : count);
});
const showRail = computed(() => !single.value && feed.loaded && feed.posts.length > 0);
const openPictures = (index) => openFiles(office.slug, digest.value.pictures.map((item) => item.file), index);
const openDocument = (file) => openFiles(office.slug, [file], 0);
const pinned = computed(() => feed.posts.filter((post) => post.pinned_at));
const days = computed(() => inDays(feed.timeline, (post) => isoDate(new Date(post.created_at))));
/** "Today", "Yesterday", or the weekday with its date. */
function dayName(date) {
    const now = new Date();
    if (date === isoDate(now)) return 'Today';

    return date === isoDate(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1)) ? 'Yesterday' : formatFullDay(date);
}
/** "Tom, Omar and 3 more" */
const posters = computed(() => {
    const names = digest.value.people.map((item) => item.person.name.split(' ')[0]);

    return names.length > 3 ? `${names.slice(0, 2).join(', ')} and ${names.length - 2} more` : names.join(', ').replace(/, ([^,]+)$/, ' and $1');
});
const linkedPost = computed(() => feed.linked);
const single = computed(() => (typeof route.query.post === 'string' ? route.query.post : ''));
usePageName(() => (single.value ? { title: linkedPost.value ? `Post of ${linkedPost.value.author.name}` : 'Post', parent: 'Feed', to: `/w/${office.slug}/feed` } : null));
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
const linkFailed = computed(() => feed.linkFailed);
const whole = () => router.replace({ query: {} });
const mayDo = computed(() => ['read', ...(settings.value.comments ? ['comment'] : []), ...(settings.value.reactions ? ['react'] : [])].join(', ').replace(/, (\w+)$/, ' and $1'));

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
    <div ref="page" class="page loose feed-page" @scroll.passive="settle">
        <!-- It takes no room, so nothing moves when it comes. -->
        <div v-if="feed.fresh.length && !single" class="fresh">
            <Button :label="feed.fresh.length === 1 ? '1 new post' : `${feed.fresh.length} new posts`" icon="pi pi-arrow-up" severity="secondary" @click="showFresh" />
        </div>

        <div class="layout">
            <div class="column">
                <template v-if="single">
                    <div><button type="button" class="text-link" @click="whole"><i class="pi pi-arrow-left" aria-hidden="true" /> All posts</button></div>
                    <UiEmpty v-if="linkFailed" kind="state" icon="pi pi-file" :title="linkFailed">It may have been taken down by whoever posted it or by a moderator.</UiEmpty>
                    <PostGhost v-else-if="!linkedPost" />
                    <PostCard v-else :key="linkedPost.id" :post="linkedPost" open @pick="pick" />
                </template>

                <template v-else>
                    <PostBox v-if="settings.can_post && feed.loaded" />
                    <UiNotice v-else-if="feed.loaded">Only people the owner chose post here. You can {{ mayDo }}.</UiNotice>

                    <ScheduledPosts v-if="feed.loaded" />
                    <PinnedPosts v-if="feed.loaded && pinned.length" :posts="pinned" @pick="pick" />

                    <UiEmpty v-if="feed.failed" kind="state" icon="pi pi-wifi" title="The feed did not load">{{ feed.failed }}<template #action><Button label="Try again" severity="secondary" @click="sync" /></template></UiEmpty>
                    <template v-else-if="!feed.loaded"><PostGhost v-for="ghost in 3" :key="ghost" /></template>
                    <template v-else>
                        <section v-for="day in days" :key="day.date" class="day" :aria-label="dayName(day.date)">
                            <h2><UiDateLeaf :date="day.date" :now="day.date === isoDate()" /><span>{{ dayName(day.date) }}</span></h2>
                            <div class="posts"><PostCard v-for="post in day.posts" :key="post.id" :post="post" @pick="pick" /></div>
                        </section>
                        <UiEmpty v-if="!feed.posts.length" kind="state" icon="pi pi-file" title="No posts yet">{{ settings.can_post ? 'Post words, pictures or documents for everyone in the company.' : 'Posts show up here as soon as someone writes one.' }}</UiEmpty>
                        <div v-if="feed.hasMore" ref="sentinel" class="older">
                            <Button v-if="moreFailed" label="Show older posts" severity="secondary" @click="loadMore" />
                            <PostGhost v-else />
                        </div>
                        <p v-else-if="feed.posts.length > 5" class="end">No older posts</p>
                    </template>
                </template>
            </div>

            <aside v-if="showRail" aria-label="From the feed">
                <UiPanel v-if="digest.pictures.length" title="Pictures">
                    <div class="pictures" :class="{ few: mosaic.length < 3 || mosaic.length === 4 }">
                        <button v-for="(item, index) in mosaic" :key="item.file.ref" type="button" :aria-label="`Open ${item.file.name}, posted by ${item.post.author.name}`" @click="openPictures(index)">
                            <FeedPicture :file="item.file" :slug="office.slug" />
                        </button>
                    </div>
                </UiPanel>
                <UiPanel v-if="digest.documents.length" title="Documents">
                    <div class="papers">
                        <button v-for="item in digest.documents" :key="item.file.ref" type="button" class="row-link" @click="openDocument(item.file)">
                            <FileMark :extension="item.file.extension" />
                            <span class="two-lines"><strong>{{ item.file.name }}</strong><small>From {{ item.post.author.name }}</small></span>
                        </button>
                    </div>
                </UiPanel>
                <p v-if="digest.people.length > 1" class="posters"><UiFaces :people="digest.people.map((item) => item.person)" :most="5" />{{ posters }} posted lately</p>
            </aside>
        </div>

        <Popover ref="reactionPop">
            <EmojiPicker for-reactions @select="picked" />
        </Popover>
    </div>
</template>

<style scoped>
.feed-page {
    container: feed / inline-size;
    padding: 1px 1px 32px;
}

.layout {
    --leaf: 0px;
    display: grid;
    grid-template-columns: minmax(0, 640px);
    align-items: start;
    justify-content: center;
    gap: 20px;
}

.column,
.posts,
aside {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 14px;
    min-width: 0;
}

/* The cards measure themselves against their column, not against the page. */
.column { container: post / inline-size; }

.day {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 10px;
}

.day h2 {
    padding: 10px 4px 0;
    color: var(--muted-strong);
    font-size: var(--type-base);
    font-weight: 550;
}

.day h2 .leaf { display: none; }

/* Beside the posts where there is room for it. */
aside { display: none; }

@container feed (min-width: 900px) {
    .layout:has(aside) { grid-template-columns: minmax(0, 640px) minmax(240px, 300px); }

    /* It scrolls along until its end is on the screen, and stays there. */
    aside {
        position: sticky;
        bottom: 0;
        display: grid;
        align-content: start;
        align-self: end;
        min-height: calc(100dvh - var(--bar-height) - 60px);
    }
}

/* The day stands beside its posts, and stays while they go by. */
@container feed (min-width: 1040px) {
    .layout { --leaf: 58px; grid-template-columns: minmax(0, 698px); }
    .layout:has(aside) { grid-template-columns: minmax(0, 698px) minmax(240px, 300px); }
    .column { padding-left: var(--leaf); }

    .day {
        grid-template-columns: 40px minmax(0, 1fr);
        gap: 18px;
        margin-left: calc(var(--leaf) * -1);
    }

    .day h2 {
        position: sticky;
        top: 6px;
        align-self: start;
        padding: 12px 0 0;
    }

    .day h2 .leaf { display: block; background: var(--surface-4); font-weight: 450; }
    .day h2 .leaf.now { background: var(--primary); }
    .day h2 .leaf.now,
    .day h2 .leaf.now :deep(strong) { color: var(--on-primary); }

    /* Said by the leaf. Still there for whoever listens. */
    .day h2 > span:last-child {
        position: absolute;
        width: 1px;
        height: 1px;
        overflow: hidden;
        clip-path: inset(50%);
    }
}

.fresh {
    position: sticky;
    top: 8px;
    z-index: 3;
    display: flex;
    justify-content: center;
    height: 0;
}

.fresh .p-button.p-component {
    flex: none;
    border-radius: 17px;
    box-shadow: var(--float);
}

/* The newest one large, the others around it. */
.pictures {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 4px;
    overflow: hidden;
    border-radius: var(--radius-md);
}

.pictures.few { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.pictures:not(.few) > :first-child { grid-area: span 2 / span 2; }

.pictures button {
    aspect-ratio: 1;
    overflow: hidden;
    padding: 0;
    border: 0;
    background: none;
    cursor: zoom-in;
}

.pictures button:focus-visible { outline-offset: -3px; }

.papers { display: grid; grid-template-columns: minmax(0, 1fr); margin: -4px -10px -8px; }
.papers .row-link { padding: 7px 10px; border-radius: var(--radius-sm); }

.posters {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 2px 6px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.older {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
}

.older > .p-button { justify-self: center; }

.end {
    padding: 8px 0;
    color: var(--muted);
    text-align: center;
}

@media (max-width: 1080px) {
    .feed-page { padding: 1px 12px 28px; }
}
</style>
