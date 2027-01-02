<script setup>
import { computed, nextTick, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { errorText } from '@/api';
import FeedEditor from '@/components/feed/FeedEditor.vue';
import MessageBody from '@/components/MessageBody.vue';
import PostComments from '@/components/feed/PostComments.vue';
import PostFiles from '@/components/feed/PostFiles.vue';
import UiFaces from '@/components/ui/UiFaces.vue';
import { isLong, isShort, reactedBy } from '@/lib/feed';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';
import { formatFullDay, timeAgo } from '@/time';
import { useToast } from '@/toast';

/** One post of the feed: who showed what, and what people made of it. */
const props = defineProps({
    post: { type: Object, required: true },
    /** Opened by a link to it: its comments are there from the start. */
    open: { type: Boolean, default: false },
    /** Under its line among the pinned posts: a part of that sheet, not one of its own. */
    inside: { type: Boolean, default: false },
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
/** A long text is folded in the feed. Opened by itself, or while it is edited, it is whole. */
const unfolded = ref(false);
const folded = computed(() => !props.open && !unfolded.value && isLong(props.post));
const short = computed(() => isShort(props.post));
/** The people behind the reactions, as far as they are still here. */
const fans = computed(() => reactedBy(props.post.reactions).map((id) => office.members.find((person) => person.id === id)).filter(Boolean));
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
    <article class="post" :class="{ inside }" :aria-label="`Post of ${post.author.name}`">
        <header>
            <PersonAvatar :person="post.author" class="face" />
            <div class="author">
                <strong>{{ post.author.name }}</strong>
                <small><template v-if="role">{{ role }}, </template><time :datetime="post.created_at" :title="formatFullDay(post.created_at)">{{ timeAgo(post.created_at) }}</time><template v-if="post.edited_at">, edited</template></small>
            </div>
            <span v-if="post.pinned_at && !inside" class="pin"><i class="pi pi-thumbtack" aria-hidden="true" /> Pinned</span>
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
        <div v-else-if="post.document" class="words">
            <div class="feed-body" :class="{ short, folded }"><MessageBody :node="post.document" /></div>
            <button v-if="folded" type="button" class="text-link" @click="unfolded = true">Show all of it</button>
        </div>

        <PostFiles v-if="post.files.length" :files="post.files" :slug="office.slug" :post="post" wide />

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
            <button v-if="settings.reactions" type="button" class="chip add" aria-label="React with another emoji" title="React with another emoji" aria-haspopup="dialog" @click="(event) => emit('pick', event, post)"><i class="pi pi-face-smile" aria-hidden="true" /></button>
            <span class="end">
                <UiFaces v-if="fans.length > 1" :people="fans" :most="3" />
                <button v-if="settings.comments || post.comments_count" type="button" class="chip" :class="{ on: showComments }" :aria-expanded="showComments" @click="toggleComments"><i class="pi pi-comment" aria-hidden="true" /> {{ post.comments_count ? countLabel : 'Comment' }}</button>
            </span>
        </footer>

        <PostComments v-if="showComments" ref="comments" :post="post" />
    </article>
</template>

<style scoped>
.post {
    --pad: 20px;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 14px;
    overflow: hidden;
    padding: 18px var(--pad) 14px;
    border-radius: var(--radius-lg);
    background: var(--canvas);
    box-shadow: var(--sheet);
}

.post.inside {
    padding-top: 4px;
    border-radius: 0;
    box-shadow: none;
}

header {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}

.face.p-avatar.p-component {
    width: 40px;
    height: 40px;
}

.author {
    display: grid;
    flex: 1;
    gap: 1px;
    min-width: 0;
}

.author strong {
    color: var(--ink);
    font-size: var(--type-md);
    font-weight: 600;
    letter-spacing: -0.01em;
    overflow-wrap: anywhere;
}

.author small { color: var(--muted); font-size: var(--type-sm); }

.pin {
    display: inline-flex;
    flex: none;
    align-items: center;
    gap: 5px;
    color: var(--primary);
    font-size: var(--type-sm);
    font-weight: 500;
}

.pin .pi { font-size: 14px; }

.words {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    justify-items: start;
    gap: 8px;
}

.words > .feed-body { width: 100%; font-size: 15px; line-height: 1.55; }

/* Only said: the words are the post. */
.words > .short {
    padding-block: 2px;
    color: var(--ink);
    font-size: 20px;
    font-weight: 450;
    letter-spacing: -0.02em;
    line-height: 1.38;
    text-wrap: pretty;
}

.folded {
    max-height: 15.5em;
    overflow: hidden;
    mask-image: linear-gradient(#000 70%, transparent);
}

footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    margin-inline: -4px;
}

.end {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-left: auto;
}

.chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    height: 32px;
    padding: 0 11px;
    border: 0;
    border-radius: 16px;
    background: var(--surface-2);
    color: var(--muted-strong);
    font: inherit;
    font-weight: 500;
    font-variant-numeric: tabular-nums;
    cursor: pointer;
    transition: background var(--motion-fast) ease, color var(--motion-fast) ease, scale var(--motion-base) var(--curve-spring);
}

.chip .pi { color: inherit; font-size: 15px; }
.chip:hover:not(:disabled) { background: var(--hover-strong); }
.chip:active:not(:disabled) { scale: 0.95; }
.chip:disabled { cursor: default; }
.chip.add { padding: 0 9px; }

.chip.on {
    background: var(--primary-soft);
    color: var(--primary);
}

@container post (max-width: 560px) {
    .post { --pad: 16px; padding-top: 16px; }
    .words > .short { font-size: 18px; }
    .end :deep(.faces) { display: none; }
}

@media (pointer: coarse) {
    .chip { height: 38px; border-radius: 19px; }
}

.reduce-motion .chip { transition: none; }
</style>
