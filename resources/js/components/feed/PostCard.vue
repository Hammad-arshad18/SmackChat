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
/** One tap gives this one, which always stands first. Anything else is behind "React". */
const LIKE = '👍';
const likes = computed(() => props.post.reactions.find((reaction) => reaction.emoji === LIKE));
const liked = computed(() => Boolean(likes.value?.mine));
const others = computed(() => props.post.reactions.filter((reaction) => reaction.emoji !== LIKE));
const role = computed(() => office.members.find((person) => person.id === props.post.author.id)?.title || '');
const countLabel = computed(() => (props.post.comments_count === 1 ? '1 comment' : `${props.post.comments_count} comments`));
/** Everyone who gave it, for a pointer that rests on it and for a screen reader. */
const names = (reaction) => {
    const known = reaction.user_ids.map((id) => office.members.find((person) => person.id === id)?.name).filter(Boolean);
    const others = reaction.count - known.length;

    return [...known, ...(others > 0 ? [`${others} more`] : [])].join(', ');
};
const actions = computed(() => [
    ...(props.post.can.pin ? [{ label: props.post.pinned_at ? 'Unpin' : 'Pin to the top', icon: 'pi pi-thumbtack', command: () => run(() => feed.pin(props.post, !props.post.pinned_at)) }] : []),
    ...(props.post.can.edit ? [{ label: props.post.document ? 'Edit' : 'Add words', icon: 'pi pi-pencil', command: startEdit }] : []),
    { label: 'Copy link', icon: 'pi pi-link', command: copyLink },
    ...(props.post.can.delete ? [{ separator: true }, { label: 'Delete post', icon: 'pi pi-trash', class: 'menu-danger', command: remove }] : []),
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
        rejectProps: { label: 'Cancel', severity: 'secondary' },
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
    <article class="post" :aria-label="`Post of ${post.author.name}`">
        <header>
            <PersonAvatar :person="post.author" class="face" />
            <div class="author">
                <p>
                    <strong>{{ post.author.name }}</strong>
                    <time :datetime="post.created_at" :title="formatFullDay(post.created_at)">{{ timeAgo(post.created_at) }}<template v-if="post.edited_at">, edited</template></time>
                </p>
                <small v-if="role">{{ role }}</small>
            </div>
            <span v-if="post.pinned_at" class="pin"><i class="pi pi-thumbtack" aria-hidden="true" /> Pinned</span>
            <button type="button" class="icon-btn" aria-label="More about this post" aria-haspopup="true" @click="(event) => menu.toggle(event)"><i class="pi pi-ellipsis-h" aria-hidden="true" /></button>
            <Menu ref="menu" :model="actions" popup />
        </header>

        <form v-if="editing" class="form-stack" @submit.prevent="saveEdit">
            <FeedEditor v-model="draft" open label="Your post" placeholder="Say something about it" />
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="editing = false" />
                <Button label="Save" type="submit" :loading="busy" />
            </div>
        </form>
        <div v-else-if="post.document" class="feed-body"><MessageBody :node="post.document" /></div>

        <PostFiles v-if="post.files.length" :files="post.files" :slug="office.slug" :post="post" />

        <footer v-if="settings.reactions || settings.comments || post.reactions.length || post.comments_count">
            <button
                v-if="settings.reactions || likes"
                type="button"
                class="chip"
                :class="{ on: liked }"
                :aria-pressed="liked"
                :aria-label="likes ? `Like, ${likes.count}: ${names(likes)}` : 'Like'"
                :title="likes ? names(likes) : undefined"
                :disabled="!settings.reactions && !liked"
                @click="react(LIKE, !liked)"
            >
                <i class="pi pi-thumbs-up" aria-hidden="true" /> {{ likes ? likes.count : 'Like' }}
            </button>
            <button
                v-for="reaction in others"
                :key="reaction.emoji"
                type="button"
                class="chip"
                :class="{ on: reaction.mine }"
                :aria-pressed="reaction.mine"
                :aria-label="`${reaction.emoji} ${reaction.count}: ${names(reaction)}`"
                :title="names(reaction)"
                :disabled="!settings.reactions && !reaction.mine"
                @click="react(reaction.emoji, !reaction.mine)"
            >
                <span aria-hidden="true">{{ reaction.emoji }}</span> {{ reaction.count }}
            </button>
            <button v-if="settings.reactions" type="button" class="chip" aria-label="React" title="React" aria-haspopup="dialog" @click="(event) => emit('pick', event, post)"><i class="pi pi-face-smile" aria-hidden="true" /></button>
            <button v-if="settings.comments || post.comments_count" type="button" class="text-link" :aria-expanded="showComments" @click="toggleComments">{{ post.comments_count ? countLabel : 'Comment' }}</button>
        </footer>

        <PostComments v-if="showComments" ref="comments" :post="post" />
    </article>
</template>

<style scoped>
.post {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    padding: 14px 16px 16px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
}

header {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}

.face.p-avatar.p-component {
    width: 34px;
    height: 34px;
}

.author {
    flex: 1;
    min-width: 0;
}

.author p {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0 8px;
}

.author strong {
    color: var(--ink);
    overflow-wrap: anywhere;
}

.author :is(time, small) { color: var(--muted); }

.pin {
    display: inline-flex;
    flex: none;
    align-items: center;
    gap: 5px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.pin .pi { font-size: 14px; }

footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}

.chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 28px;
    padding: 0 9px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--text);
    font-weight: 500;
    cursor: pointer;
    transition: background var(--motion-fast) ease, border-color var(--motion-fast) ease;
}

.chip .pi {
    color: var(--muted);
    font-size: 15px;
}

.chip:hover:not(:disabled) { background: var(--hover-strong); }
.chip:disabled { cursor: default; }

.chip.on {
    border-color: var(--primary);
    background: var(--primary-soft);
    color: var(--primary);
}

.chip.on .pi { color: inherit; }

footer > .text-link {
    height: 28px;
    margin-left: 8px;
}

@media (pointer: coarse) {
    .chip,
    footer > .text-link { height: 38px; padding: 0 12px; }
}
</style>
