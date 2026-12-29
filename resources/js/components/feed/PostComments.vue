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

const office = useOfficeStore();
const feed = useFeedStore();
const auth = useAuthStore();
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
        icon: 'pi pi-trash',
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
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
    <section class="feed-comments" :aria-label="`Comments on the post of ${post.author.name}`">
        <template v-if="failed"><p class="fine">{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
        <Skeleton v-else-if="!comments" height="2.4rem" border-radius="12px" />
        <template v-else>
            <button v-if="hasMore" type="button" class="feed-earlier" @click="earlier">Show earlier comments</button>
            <ul v-if="comments.length" class="feed-comment-list">
                <li v-for="comment in comments" :key="comment.id" class="feed-comment">
                    <PersonAvatar :person="comment.author" />
                    <div class="feed-comment-body">
                        <div class="feed-comment-bubble">
                            <strong>{{ comment.author.name }}</strong>
                            <FeedText :text="comment.text" :mentions="comment.mentions" />
                        </div>
                        <div class="feed-comment-foot">
                            <time :datetime="comment.created_at" :title="formatFullDay(comment.created_at)">{{ timeAgo(comment.created_at) }}</time>
                            <button v-if="comment.can.delete" type="button" :aria-label="`Delete the comment of ${comment.author.name}`" @click="remove(comment)">Delete</button>
                        </div>
                    </div>
                </li>
            </ul>
            <p v-else-if="!office.workspace.feed.comments" class="fine">Nobody commented.</p>
        </template>
        <form v-if="office.workspace.feed.comments" class="feed-comment-form" @submit.prevent="send">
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
            <button type="submit" class="feed-comment-send" aria-label="Send comment" :disabled="!text.trim() || sending"><i :class="sending ? 'pi pi-spin pi-spinner' : 'pi pi-arrow-up'" aria-hidden="true" /></button>
        </form>
        <p v-else class="fine">Comments are turned off.</p>
    </section>
</template>
