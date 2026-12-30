<script setup>
import { computed, nextTick, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { errorText } from '@/api';
import FeedEditor from '@/components/feed/FeedEditor.vue';
import MessageBody from '@/components/MessageBody.vue';
import PostComments from '@/components/feed/PostComments.vue';
import PostFiles from '@/components/feed/PostFiles.vue';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';
import { formatFullDay, timeAgo } from '@/time';
import { useToast } from '@/toast';

/** One post of the feed: who showed what, and what people made of it. */
const props = defineProps({
    post: { type: Object, required: true },
    /** Opened by a link to it: its comments are there from the start. */
    open: { type: Boolean, default: false },
});
/** `pick` asks the page for its emoji picker, which all cards share. */
const emit = defineEmits(['pick']);

const office = useOfficeStore();
const feed = useFeedStore();
const toast = useToast();
const confirm = useConfirm();
const route = useRoute();
const router = useRouter();
const menu = ref(null);
const comments = ref(null);
const showComments = ref(props.open);
const editing = ref(false);
const draft = ref(null);
const busy = ref(false);

const settings = computed(() => office.workspace.feed);
/** One tap gives this one. Anything else is behind "React". */
const LIKE = '👍';
const liked = computed(() => props.post.reactions.some((reaction) => reaction.emoji === LIKE && reaction.mine));
const role = computed(() => office.members.find((person) => person.id === props.post.author.id)?.title || '');
const countLabel = computed(() => (props.post.comments_count === 1 ? '1 comment' : `${props.post.comments_count} comments`));
const names = (reaction) => {
    const known = reaction.user_ids.map((id) => office.members.find((person) => person.id === id)?.name).filter(Boolean);
    const others = reaction.count - known.length;

    return [...known, ...(others > 0 ? [`${others} more`] : [])].join(', ');
};
const actions = computed(() => [
    ...(props.post.can.pin ? [{ label: props.post.pinned_at ? 'Unpin' : 'Pin to the top', icon: 'pi pi-thumbtack', command: () => run(() => feed.pin(props.post, !props.post.pinned_at)) }] : []),
    ...(props.post.can.edit ? [{ label: props.post.document ? 'Edit' : 'Add words', icon: 'pi pi-pencil', command: startEdit }] : []),
    { label: 'Copy link', icon: 'pi pi-link', command: copyLink },
    ...(props.post.can.delete ? [{ separator: true }, { label: 'Delete post', icon: 'pi pi-trash', class: 'danger-item', command: remove }] : []),
]);

async function run(work) {
    try {
        await work();
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Feed', detail: errorText(error), life: 5000 });
    }
}
function react(emoji, on) {
    run(() => feed.react(props.post, emoji, on));
}
function startEdit() {
    draft.value = props.post.document;
    editing.value = true;
}
async function saveEdit() {
    busy.value = true;
    await run(async () => {
        await feed.edit(props.post, { document: draft.value });
        editing.value = false;
    });
    busy.value = false;
}
async function copyLink() {
    await run(async () => {
        await navigator.clipboard.writeText(`${window.location.origin}/w/${office.slug}/feed?post=${props.post.ref}`);
        toast.add({ severity: 'success', summary: 'Link copied', life: 2000 });
    });
}
function remove() {
    confirm.require({
        header: 'Delete this post?',
        message: 'The post, its pictures and documents, and its comments are deleted for everyone. This cannot be undone.',
        icon: 'pi pi-trash',
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => run(async () => {
            await feed.remove(props.post);
            // It was open by itself: there is nothing left to show there.
            if (route.query.post) router.replace({ query: {} });
        }),
    });
}
async function toggleComments() {
    showComments.value = !showComments.value;
    if (showComments.value && settings.value.comments) {
        await nextTick();
        comments.value?.focus();
    }
}
</script>

<template>
    <article class="feed-post" :class="{ pinned: post.pinned_at, wordy: !post.files.length }" :aria-label="`Post of ${post.author.name}`">
        <header class="feed-post-head">
            <PersonAvatar :person="post.author" size="large" />
            <div class="feed-post-who">
                <strong>{{ post.author.name }}</strong>
                <small>
                    <template v-if="role">{{ role }}, </template>
                    <time :datetime="post.created_at" :title="formatFullDay(post.created_at)">{{ timeAgo(post.created_at) }}</time>
                    <template v-if="post.edited_at">, edited</template>
                </small>
            </div>
            <span v-if="post.pinned_at" class="feed-pin"><i class="pi pi-thumbtack" aria-hidden="true" /> Pinned</span>
            <Button icon="pi pi-ellipsis-h" text rounded severity="secondary" aria-label="More about this post" aria-haspopup="true" @click="(event) => menu.toggle(event)" />
            <Menu ref="menu" :model="actions" popup />
        </header>

        <form v-if="editing" class="feed-edit" @submit.prevent="saveEdit">
            <FeedEditor v-model="draft" open label="Your post" placeholder="Say something about it" />
            <div class="dialog-actions">
                <Button label="Cancel" type="button" size="small" text severity="secondary" @click="editing = false" />
                <Button label="Save" type="submit" size="small" :loading="busy" />
            </div>
        </form>
        <div v-else-if="post.document" class="feed-body"><MessageBody :node="post.document" /></div>

        <PostFiles v-if="post.files.length" :files="post.files" :slug="office.slug" :post="post" />

        <div v-if="post.reactions.length || post.comments_count" class="feed-post-tally">
            <div class="feed-reactions">
                <button
                    v-for="reaction in post.reactions"
                    :key="reaction.emoji"
                    type="button"
                    class="feed-reaction"
                    :class="{ mine: reaction.mine }"
                    :aria-pressed="reaction.mine"
                    :aria-label="`${reaction.emoji} ${reaction.count}: ${names(reaction)}`"
                    :title="names(reaction)"
                    :disabled="!settings.reactions && !reaction.mine"
                    @click="react(reaction.emoji, !reaction.mine)"
                >
                    <span aria-hidden="true">{{ reaction.emoji }}</span> {{ reaction.count }}
                </button>
            </div>
            <button v-if="post.comments_count" type="button" class="feed-count" :aria-expanded="showComments" @click="toggleComments">{{ countLabel }}</button>
        </div>

        <footer v-if="settings.reactions || settings.comments" class="feed-actions">
            <button v-if="settings.reactions" type="button" class="feed-action" :class="{ on: liked }" :aria-pressed="liked" @click="react(LIKE, !liked)">
                <span class="feed-action-emoji" aria-hidden="true">{{ LIKE }}</span> {{ liked ? 'Liked' : 'Like' }}
            </button>
            <button v-if="settings.reactions" type="button" class="feed-action" aria-haspopup="dialog" @click="(event) => emit('pick', event, post)">
                <i class="pi pi-face-smile" aria-hidden="true" /> React
            </button>
            <button v-if="settings.comments" type="button" class="feed-action" :aria-expanded="showComments" @click="toggleComments">
                <i class="pi pi-comment" aria-hidden="true" /> Comment
            </button>
        </footer>

        <PostComments v-if="showComments" ref="comments" :post="post" />
    </article>
</template>
