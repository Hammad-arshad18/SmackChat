<script setup>
import { onMounted, ref, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import FeedText from '@/components/feed/FeedText.vue';
import MentionField from '@/components/feed/MentionField.vue';
import { mentionsIn } from '@/lib/feed';
import { useAuthStore } from '@/stores/auth';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';
import { formatFullDay, timeAgo } from '@/time';
import { useToast } from '@/toast';

/** What people wrote under a post. Loaded when it is opened, and again when the post says there are more or fewer. */
const props = defineProps({
    post: { type: Object, required: true },
});

const auth = useAuthStore();
const office = useOfficeStore();
const feed = useFeedStore();
const toast = useToast();
const confirm = useConfirm();
const comments = ref(null);
const hasMore = ref(false);
const failed = ref('');
const text = ref('');
const picked = ref([]);
const sending = ref(false);
const field = ref(null);
/** One for each comment that is written, so that sending it twice makes it once. */
let clientId = crypto.randomUUID();
/** What failed to send. Changed since, it is another comment. */
let failedAs = '';
let asked = 0;
const url = (rest = '') => feed.path(`/posts/${props.post.ref}/comments${rest}`);

async function load() {
    const mine = ++asked;
    try {
        // As many as are on the screen, so that what was read stays where it is.
        const { data } = await api.get(url(), { params: { limit: Math.min(100, Math.max(20, comments.value?.length || 0)) } });
        if (mine !== asked) return;
        comments.value = data.comments;
        hasMore.value = data.has_more;
        failed.value = '';
    } catch (error) {
        if (mine === asked && !comments.value) failed.value = errorText(error);
    }
}
async function earlier() {
    const mine = asked;
    try {
        const { data } = await api.get(url(), { params: { before: comments.value[0].id } });
        if (mine !== asked) return;
        comments.value = [...data.comments, ...comments.value];
        hasMore.value = data.has_more;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Comments', detail: errorText(error), life: 5000 });
    }
}
async function send() {
    const words = text.value.trim();
    if (!words || sending.value) return;

    sending.value = true;
    if (failedAs && failedAs !== words) clientId = crypto.randomUUID();
    failedAs = '';
    try {
        const { data } = await api.post(url(), { text: words, mentions: mentionsIn(words, picked.value).map((person) => person.id), client_id: clientId });
        asked += 1;
        comments.value = [...(comments.value || []).filter((comment) => comment.id !== data.comment.id), data.comment];
        feed.patch(props.post.id, { comments_count: data.comments_count });
        text.value = '';
        picked.value = [];
        clientId = crypto.randomUUID();
    } catch (error) {
        // What was written stays in the field to be sent again.
        failedAs = words;
        toast.add({ severity: 'error', summary: 'Your comment was not sent', detail: errorText(error), life: 6000 });
    } finally {
        sending.value = false;
    }
}
function remove(comment) {
    confirm.require({
        header: 'Delete this comment?',
        message: 'It is deleted for everyone.',
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            try {
                const { data } = await api.delete(feed.path(`/comments/${comment.ref}`));
                asked += 1;
                comments.value = comments.value.filter((item) => item.id !== comment.id);
                feed.patch(props.post.id, { comments_count: data.comments_count });
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Comments', detail: errorText(error), life: 5000 });
            }
        },
    });
}

onMounted(load);
// Someone else wrote or deleted one: the post said so when the feed looked.
watch(() => props.post.comments_count, (count) => {
    if (!sending.value && comments.value && (hasMore.value || count !== comments.value.length)) load();
});

defineExpose({ focus: () => field.value?.focus() });
</script>

<template>
    <section class="comments" :aria-label="`Comments on the post of ${post.author.name}`">
        <div v-if="failed" class="line"><span class="muted">{{ failed }}</span><Button label="Try again" size="small" severity="secondary" @click="load" /></div>
        <div v-else-if="!comments" class="line"><Skeleton width="60%" height="13px" /></div>
        <template v-else>
            <div v-if="hasMore" class="line"><button type="button" class="text-link" @click="earlier">Show earlier comments</button></div>
            <ul v-if="comments.length">
                <li v-for="comment in comments" :key="comment.id">
                    <PersonAvatar :person="comment.author" />
                    <div>
                        <p class="by">
                            <strong>{{ comment.author.name }}</strong>
                            <time :datetime="comment.created_at" :title="formatFullDay(comment.created_at)">{{ timeAgo(comment.created_at) }}</time>
                        </p>
                        <FeedText :text="comment.text" :mentions="comment.mentions" />
                    </div>
                    <button v-if="comment.can.delete" type="button" class="icon-btn tiny" :aria-label="`Delete the comment of ${comment.author.name}`" title="Delete" @click="remove(comment)"><i class="pi pi-trash" aria-hidden="true" /></button>
                </li>
            </ul>
            <p v-else-if="!office.workspace.feed.comments" class="line muted">Nobody commented.</p>
        </template>
        <form v-if="office.workspace.feed.comments" @submit.prevent="send">
            <PersonAvatar :person="auth.user" />
            <MentionField
                ref="field"
                v-model="text"
                v-model:mentions="picked"
                :input-id="`feed-comment-${post.id}`"
                label="Write a comment"
                placeholder="Write a comment"
                :rows="1"
                :maxlength="1000"
                enter-sends
                @send="send"
            />
            <Button type="submit" icon="pi pi-send" severity="secondary" aria-label="Send comment" :loading="sending" :disabled="!text.trim() || sending" />
        </form>
        <p v-else class="line muted">Comments are turned off.</p>
    </section>
</template>

<style scoped>
.comments {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    padding-top: 6px;
    border-top: 1px solid var(--line-soft);
}

.line {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 10px 0;
}

ul {
    margin: 0;
    padding: 0;
    list-style: none;
}

li {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 5px 0;
}

/* As wide as what was written. */
li > div {
    min-width: 0;
    padding: 8px 13px 9px;
    border-radius: 4px 16px 16px 16px;
    background: var(--surface-2);
}

li .p-avatar.p-component { margin-top: 2px; }

.by {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0 8px;
}

.by time { color: var(--muted); font-size: var(--type-sm); }

/* There when the comment is looked at. A finger cannot hover, so on a touch screen it always is. */
@media (hover: hover) {
    li .icon-btn { opacity: 0; }
    li:is(:hover, :focus-within) .icon-btn { opacity: 1; }
}

form {
    display: flex;
    align-items: flex-end;
    gap: 8px;
    padding: 10px 0 4px;
}

form > .p-avatar.p-component { margin-bottom: 3px; }
form .p-button { flex: none; }
</style>
