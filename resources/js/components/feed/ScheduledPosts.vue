<script setup>
import { computed, ref, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { errorText } from '@/api';
import FeedEditor from '@/components/feed/FeedEditor.vue';
import PostFiles from '@/components/feed/PostFiles.vue';
import ScheduleTime from '@/components/feed/ScheduleTime.vue';
import MessageBody from '@/components/MessageBody.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import { scheduleLabel } from '@/lib/feed';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

/** The person's own posts that wait for their time: a line above the feed, and a dialog with all of them. Nobody else sees them before that. */
const office = useOfficeStore();
const ui = useUiStore();
const feed = useFeedStore();
const toast = useToast();
const confirm = useConfirm();
const open = ref(false);
const failed = ref(false);
const busy = ref(0);
const editing = ref(0);
const draft = ref(null);
const timePop = ref(null);
const timeFor = ref(null);
/** Escape closes the times first, and not the dialog under them. */
const timeOpen = ref(false);

const count = computed(() => feed.scheduledCount);
const canPost = computed(() => office.workspace.feed.can_post);

async function load() {
    failed.value = !await feed.loadScheduled();
}
function show() {
    open.value = true;
    load();
}
// The last one was posted or deleted.
watch(count, (left) => { if (!left) open.value = false; });
async function run(post, work) {
    if (busy.value) return;
    busy.value = post.id;
    try {
        await work();
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Scheduled post', detail: errorText(error), life: 6000 });
        // Posted meanwhile, by the clock or in another tab.
        if (error?.response?.status === 404) load();
    } finally {
        busy.value = 0;
    }
}
function postNow(post) {
    run(post, async () => {
        await feed.postNow(post);
        toast.add({ severity: 'success', summary: 'Posted', life: 2500 });
    });
}
function askTime(event, post) {
    timeFor.value = post;
    timePop.value.toggle(event);
}
function setTime(at) {
    timePop.value?.hide();
    const post = timeFor.value;
    run(post, async () => {
        await feed.reschedule(post, { publish_at: at.toISOString() });
        toast.add({ severity: 'success', summary: 'Time changed', detail: scheduleLabel(at), life: 3000 });
    });
}
function startEdit(post) {
    draft.value = post.document;
    editing.value = post.id;
}
function saveEdit(post) {
    run(post, async () => {
        await feed.reschedule(post, { document: draft.value });
        editing.value = 0;
    });
}
function remove(post) {
    confirm.require({
        header: 'Delete this scheduled post?',
        message: 'It will not be posted, and its pictures and documents are deleted. This cannot be undone.',
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => run(post, () => feed.unschedule(post)),
    });
}
</script>

<template>
    <UiNotice v-if="count" icon="pi pi-clock">
        <strong>{{ count === 1 ? '1 scheduled post' : `${count} scheduled posts` }}</strong>, which only you see until {{ count === 1 ? 'it is' : 'they are' }} posted.
        <template #end><Button label="View" size="small" severity="secondary" aria-haspopup="dialog" @click="show" /></template>
    </UiNotice>

    <Dialog v-model:visible="open" modal header="Scheduled posts" :close-on-escape="!timeOpen && !editing && !ui.mediaPreview" :style="{ width: '600px' }">
        <UiNotice v-if="failed" tone="danger" role="alert">The list did not load.<template #end><Button label="Try again" size="small" severity="secondary" @click="load" /></template></UiNotice>
        <Skeleton v-else-if="!feed.scheduled" height="120px" />
        <ul v-else>
            <li v-for="post in feed.scheduled" :key="post.id" :class="{ busy: busy === post.id }">
                <p class="when">
                    <i class="pi" :class="post.late ? 'pi-exclamation-circle' : 'pi-clock'" aria-hidden="true" />
                    <time :datetime="post.scheduled_for">{{ scheduleLabel(post.scheduled_for) }}</time>
                </p>
                <UiNotice v-if="post.late" tone="warn">It was not posted at its time. Post it now, or choose another time.</UiNotice>

                <form v-if="editing === post.id" class="form-stack" @submit.prevent="saveEdit(post)">
                    <FeedEditor v-model="draft" open label="Your scheduled post" placeholder="Say something about it" />
                    <div class="dialog-actions">
                        <Button label="Cancel" type="button" severity="secondary" @click="editing = 0" />
                        <Button label="Save" type="submit" :loading="busy === post.id" />
                    </div>
                </form>
                <div v-else-if="post.document" class="feed-body"><MessageBody :node="post.document" /></div>

                <PostFiles v-if="post.files.length" :files="post.files" :slug="office.slug" />

                <div v-if="editing !== post.id" class="does">
                    <template v-if="canPost">
                        <Button label="Post now" size="small" severity="secondary" :disabled="!!busy" @click="postNow(post)" />
                        <Button label="Change time" size="small" severity="secondary" :disabled="!!busy" aria-haspopup="dialog" @click="(event) => askTime(event, post)" />
                        <Button :label="post.document ? 'Edit' : 'Add words'" size="small" severity="secondary" :disabled="!!busy" @click="startEdit(post)" />
                    </template>
                    <Button icon="pi pi-trash" text size="small" severity="secondary" aria-label="Delete" title="Delete" :disabled="!!busy" @click="remove(post)" />
                </div>
            </li>
        </ul>
        <Popover ref="timePop" @show="timeOpen = true" @hide="timeOpen = false">
            <ScheduleTime :at="timeFor && !timeFor.late ? new Date(timeFor.scheduled_for) : null" @pick="setTime" />
        </Popover>
    </Dialog>
</template>

<style scoped>
ul {
    margin: 0;
    padding: 0;
    list-style: none;
}

li {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 10px;
    padding: 16px 0;
    border-top: 1px solid var(--line);
    transition: opacity var(--motion-fast) ease;
}

li:first-child {
    padding-top: 0;
    border-top: 0;
}

li:last-child { padding-bottom: 0; }
li.busy { opacity: 0.55; }

.when {
    display: flex;
    align-items: center;
    gap: 7px;
    color: var(--ink);
    font-weight: 600;
}

.when .pi {
    color: var(--muted);
    font-size: 14px;
}

.does {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}
</style>
