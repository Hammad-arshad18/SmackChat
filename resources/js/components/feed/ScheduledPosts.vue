<script setup>
import { computed, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { errorText } from '@/api';
import FeedEditor from '@/components/feed/FeedEditor.vue';
import FeedPicture from '@/components/feed/FeedPicture.vue';
import ScheduleTime from '@/components/feed/ScheduleTime.vue';
import MessageBody from '@/components/MessageBody.vue';
import { openFiles } from '@/feedFiles';
import { scheduleLabel } from '@/lib/feed';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** The person's own posts that wait for their time. Nobody else sees them before that. */
const office = useOfficeStore();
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

const count = computed(() => feed.scheduledCount);
const next = computed(() => feed.scheduled?.find((post) => !post.late));
const canPost = computed(() => office.workspace.feed.can_post);
const pictures = (post) => post.files.filter((file) => file.kind === 'image');
const papers = (post) => post.files.filter((file) => file.kind !== 'image');

async function load() {
    failed.value = !await feed.loadScheduled();
}
function toggle() {
    open.value = !open.value;
    if (open.value) load();
}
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
        icon: 'pi pi-trash',
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => run(post, () => feed.unschedule(post)),
    });
}
</script>

<template>
    <section v-if="count" class="feed-scheduled" aria-label="Your scheduled posts">
        <button type="button" class="feed-scheduled-head" :aria-expanded="open" @click="toggle">
            <span class="feed-scheduled-mark" aria-hidden="true"><i class="pi pi-clock" /></span>
            <span class="feed-scheduled-title">
                <strong>{{ count === 1 ? '1 scheduled post' : `${count} scheduled posts` }}</strong>
                <small>{{ open && next ? `Next · ${scheduleLabel(next.scheduled_for)}` : 'Only you see them until they are posted' }}</small>
            </span>
            <i class="pi" :class="open ? 'pi-chevron-up' : 'pi-chevron-down'" aria-hidden="true" />
        </button>

        <template v-if="open">
            <p v-if="failed" class="feed-scheduled-empty">The list did not load. <button type="button" class="feed-scheduled-link" @click="load">Try again</button></p>
            <div v-else-if="!feed.scheduled" class="feed-ghost flat" aria-hidden="true"><span /><span /></div>
            <ul v-else class="feed-scheduled-list">
                <li v-for="post in feed.scheduled" :key="post.id" class="feed-scheduled-item" :class="{ late: post.late, busy: busy === post.id }">
                    <p class="feed-scheduled-when">
                        <i class="pi" :class="post.late ? 'pi-exclamation-circle' : 'pi-clock'" aria-hidden="true" />
                        <time :datetime="post.scheduled_for">{{ scheduleLabel(post.scheduled_for) }}</time>
                        <span v-if="post.late">It was not posted at its time. Post it now, or choose another time.</span>
                    </p>

                    <form v-if="editing === post.id" class="feed-scheduled-edit" @submit.prevent="saveEdit(post)">
                        <FeedEditor v-model="draft" open label="Your scheduled post" placeholder="Say something about it" />
                        <div class="dialog-actions">
                            <Button label="Cancel" type="button" size="small" text severity="secondary" @click="editing = 0" />
                            <Button label="Save" type="submit" size="small" :loading="busy === post.id" />
                        </div>
                    </form>
                    <div v-else-if="post.document" class="feed-body feed-scheduled-body"><MessageBody :node="post.document" /></div>

                    <div v-if="post.files.length" class="feed-scheduled-files">
                        <button v-for="(file, index) in pictures(post)" :key="file.ref" type="button" class="feed-scheduled-picture" :aria-label="`Open ${file.name}`" @click="openFiles(office.slug, pictures(post), index)">
                            <FeedPicture :file="file" :slug="office.slug" />
                        </button>
                        <button v-for="file in papers(post)" :key="file.ref" type="button" class="feed-scheduled-paper" @click="openFiles(office.slug, [file], 0)">
                            <i class="pi pi-file" aria-hidden="true" /> {{ file.name }}
                        </button>
                    </div>

                    <div v-if="editing !== post.id" class="feed-scheduled-actions">
                        <button v-if="canPost" type="button" :disabled="!!busy" @click="postNow(post)"><i class="pi pi-arrow-up" aria-hidden="true" /> Post now</button>
                        <button v-if="canPost" type="button" :disabled="!!busy" aria-haspopup="dialog" @click="(event) => askTime(event, post)"><i class="pi pi-calendar" aria-hidden="true" /> Change time</button>
                        <button v-if="canPost" type="button" :disabled="!!busy" @click="startEdit(post)"><i class="pi pi-pencil" aria-hidden="true" /> {{ post.document ? 'Edit' : 'Add words' }}</button>
                        <button type="button" class="danger" :disabled="!!busy" @click="remove(post)"><i class="pi pi-trash" aria-hidden="true" /> Delete</button>
                    </div>
                </li>
            </ul>
        </template>

        <Popover ref="timePop">
            <ScheduleTime :at="timeFor && !timeFor.late ? new Date(timeFor.scheduled_for) : null" @pick="setTime" />
        </Popover>
    </section>
</template>
