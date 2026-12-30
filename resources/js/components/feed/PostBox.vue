<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import api, { errorText } from '@/api';
import { acceptWithHeic, withoutHeicToast } from '@/lib/heic';
import FeedEditor from '@/components/feed/FeedEditor.vue';
import ScheduleTime from '@/components/feed/ScheduleTime.vue';
import { documentKind, documentText, postBlock, scheduleLabel } from '@/lib/feed';
import { sizeLabel } from '@/lib/files';
import { discardFile, discardFileLeaving, refusal, sendFile } from '@/lib/uploads';
import { prepare } from '@/pictures';
import { useAuthStore } from '@/stores/auth';
import { useFeedStore } from '@/stores/feed';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/**
 * Where a post is made: words, pictures and documents, or any of them. Each file is uploaded as
 * it is added, so that posting is one short request and a failed file can be tried again alone.
 */
const SUPPORTED = 'The feed takes pictures, PDFs, Word, Excel and PowerPoint documents, and text and CSV files.';
const AT_ONCE = 2;

const office = useOfficeStore();
const feed = useFeedStore();
const auth = useAuthStore();
const toast = useToast();
/** What is written, as the editor makes it. Null while it is empty. */
const words = ref(null);
const files = ref([]);
const posting = ref(false);
const dragging = ref(false);
const chooser = ref(null);
/** Not now but then: the moment the post goes out. Null posts it at once. */
const when = ref(null);
const whenPop = ref(null);
let clientId = crypto.randomUUID();
let key = 0;
/** A post that failed and was changed since is another post: sent under the old name, the change would be lost. */
let failedAs = '';
const content = () => `${documentText(words.value)}|${files.value.map((item) => item.key).join(',')}|${when.value?.getTime() || ''}`;

const most = computed(() => office.workspace.feed.max_files);
const PICTURES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
/** The chooser offers pictures or documents, by the button that opened it. Dropping and pasting take both. */
const wantsPictures = ref(true);
const accept = computed(() => {
    const list = Object.keys(feed.uploads.types).filter((extension) => PICTURES.includes(extension) === wantsPictures.value).map((extension) => `.${extension}`).join(',');

    return wantsPictures.value ? acceptWithHeic(list) : list;
});
const firstName = computed(() => (auth.user?.name || '').split(' ')[0] || 'you');
async function choose(pictures) {
    wantsPictures.value = pictures;
    await nextTick();
    chooser.value.click();
}
const block = computed(() => postBlock(files.value, most.value, Boolean(words.value)));
const path = () => feed.path('/files');

/** An iPhone's HEIC photo becomes a JPEG first: the feed, and its preview here, can show that. */
async function add(chosen) {
    const list = await withoutHeicToast(chosen, toast);
    for (const file of list) {
        const why = files.value.length >= most.value ? `A post takes ${most.value} files at most.` : refusal(file, feed.uploads.types, SUPPORTED);
        if (why) {
            toast.add({ severity: 'warn', summary: file.name, detail: why, life: 5000 });
            continue;
        }

        files.value.push(reactive({
            key: ++key, file, name: file.name, size: file.size, extension: file.name.split('.').pop().toLowerCase(),
            preview: file.type.startsWith('image/') ? URL.createObjectURL(file) : '',
            status: 'waiting', progress: 0, error: '', ref: null, job: {}, controller: null, ready: null,
        }));
    }
    next();
}

/** Two at a time: a phone on a slow line sends ten pictures one after the other anyway. */
function next() {
    const running = files.value.filter((item) => item.status === 'uploading').length;
    files.value.filter((item) => item.status === 'waiting').slice(0, Math.max(0, AT_ONCE - running)).forEach(upload);
}

async function upload(item) {
    item.status = 'uploading';
    item.error = '';
    item.controller = new AbortController();
    try {
        // Made smaller and without the camera's notes, once: a second try sends the same file.
        item.ready ??= await prepare(item.file);
        const made = await sendFile({
            api, path: path(), files: path(), file: item.ready.file, direct: feed.uploads.direct, job: item.job,
            onProgress: (percent) => { item.progress = percent; }, signal: item.controller.signal,
        });
        item.ref = made.ref;
        if (item.ready.thumb) {
            const form = new FormData();
            form.append('file', item.ready.thumb);
            // Without its small copy the picture itself is shown: not a reason to fail.
            await api.post(`${path()}/${made.ref}/thumb`, form, { signal: item.controller.signal }).catch(() => {});
        }
        item.status = 'done';
    } catch (error) {
        // Taken away while it was on its way.
        if (!files.value.includes(item)) return;
        item.status = 'failed';
        item.error = errorText(error, 'The upload failed.');
    } finally {
        next();
    }
}

function retry(item) {
    item.status = 'waiting';
    item.progress = 0;
    next();
}

function take(item) {
    // It may be in the post that is on its way: taking it back now would take it out of that post.
    if (posting.value) return;
    files.value = files.value.filter((other) => other !== item);
    item.controller?.abort();
    if (item.preview) URL.revokeObjectURL(item.preview);
    // Whatever reached the server or the bucket is deleted there too.
    discardFile({ api, path: path(), job: item.job, ref: item.ref, files: path() });
    next();
}

async function submit() {
    if (block.value || posting.value) return;
    if (when.value && when.value <= new Date()) {
        toast.add({ severity: 'warn', summary: 'That time has passed', detail: 'Choose another time, or post it now.', life: 5000 });

        return;
    }

    posting.value = true;
    if (failedAs && failedAs !== content()) clientId = crypto.randomUUID();
    failedAs = '';
    try {
        const post = await feed.publish({ document: words.value, files: files.value.map((item) => item.ref), client_id: clientId, ...(when.value ? { publish_at: when.value.toISOString() } : {}) });
        if (post.scheduled_for) toast.add({ severity: 'success', summary: 'Scheduled', detail: `${scheduleLabel(post.scheduled_for)}. Only you see it until then.`, life: 4000 });
        when.value = null;
        files.value.forEach((item) => item.preview && URL.revokeObjectURL(item.preview));
        files.value = [];
        words.value = null;
        clientId = crypto.randomUUID();
    } catch (error) {
        // Everything stays as it is, to be posted again.
        failedAs = content();
        toast.add({ severity: 'error', summary: 'Your post was not sent', detail: errorText(error), life: 6000 });
    } finally {
        posting.value = false;
    }
}

function setTime(at) {
    when.value = at;
    whenPop.value?.hide();
}

function chosen(event) {
    add([...event.target.files]);
    event.target.value = '';
}
/**
 * Files that land in the text are taken by the editor, which hands them over with `files`. The
 * same paste or drop then arrives here as well, on its way up the page: taken once is enough.
 */
function dropped(event) {
    dragging.value = false;
    if (event.defaultPrevented) return;
    event.preventDefault();
    add([...(event.dataTransfer?.files || [])]);
}
function pasted(event) {
    const list = [...(event.clipboardData?.files || [])];
    if (!list.length || event.defaultPrevented) return;
    event.preventDefault();
    add(list);
}

// Leaving the page with files that were not posted: they are of no use to anyone. Not while a post
// is on its way with them: the server sweeps what that leaves behind.
onBeforeUnmount(() => {
    window.removeEventListener('pagehide', leave);
    if (!posting.value) [...files.value].forEach(take);
});

// The same when the tab is closed or reloaded. The list is emptied too: a page that the browser
// brings back as it was must not offer files that are gone.
function leave() {
    if (posting.value) return;
    files.value.forEach((item) => {
        item.controller?.abort();
        if (item.preview) URL.revokeObjectURL(item.preview);
        discardFileLeaving({ path: path(), job: item.job, ref: item.ref, files: path() });
    });
    files.value = [];
}
onMounted(() => window.addEventListener('pagehide', leave));
</script>

<template>
    <section
        class="feed-compose"
        :class="{ dragging, filled: files.length }"
        aria-label="Make a post"
        @dragover.prevent="dragging = true"
        @dragleave.self="dragging = false"
        @drop="dropped"
        @paste="pasted"
    >
        <div class="feed-compose-top">
            <PersonAvatar :person="auth.user" size="large" />
            <FeedEditor v-model="words" dark label="Your post" :placeholder="`What's new, ${firstName}?`" @files="add" />
        </div>

        <ul v-if="files.length" class="feed-compose-files">
            <li v-for="item in files" :key="item.key" class="feed-compose-file" :class="[item.status, { paper: !item.preview }]">
                <img v-if="item.preview" :src="item.preview" alt="">
                <template v-else>
                    <i :class="documentKind(item.extension).icon" aria-hidden="true" />
                    <strong>{{ item.name }}</strong>
                </template>
                <span v-if="item.status === 'failed'" class="feed-compose-state" role="alert">{{ item.error }}</span>
                <span v-else-if="item.status !== 'done'" class="feed-compose-state">{{ item.status !== 'uploading' ? 'Waiting' : item.progress < 100 ? `${item.progress}%` : 'Checking' }}</span>
                <span v-else-if="!item.preview" class="feed-compose-state quiet">{{ sizeLabel(item.size) }}</span>
                <span v-if="item.status === 'uploading'" class="feed-compose-bar" :style="{ width: `${item.progress}%` }" aria-hidden="true" />
                <button v-if="item.status === 'failed'" type="button" class="feed-compose-retry" :aria-label="`Try ${item.name} again`" @click="retry(item)"><i class="pi pi-refresh" aria-hidden="true" /></button>
                <button type="button" class="feed-compose-remove" :aria-label="`Remove ${item.name}`" :disabled="posting" @click="take(item)"><i class="pi pi-times" aria-hidden="true" /></button>
            </li>
        </ul>
        <p v-if="dragging" class="feed-compose-drop"><i class="pi pi-download" aria-hidden="true" /> Drop them here</p>

        <div class="feed-compose-foot">
            <input ref="chooser" type="file" class="sr-only" multiple :accept="accept" tabindex="-1" aria-hidden="true" @change="chosen">
            <button type="button" class="feed-compose-add pictures" :disabled="files.length >= most" @click="choose(true)"><i class="pi pi-images" aria-hidden="true" /> Pictures</button>
            <button type="button" class="feed-compose-add papers" :disabled="files.length >= most" @click="choose(false)"><i class="pi pi-file" aria-hidden="true" /> Documents</button>
            <span class="feed-compose-hint" aria-live="polite">{{ files.length ? (block || `${files.length} of ${most}`) : '' }}</span>
            <span v-if="when" class="feed-compose-when">
                <i class="pi pi-clock" aria-hidden="true" /> {{ scheduleLabel(when) }}
                <button type="button" aria-label="Post it now instead" title="Post it now instead" :disabled="posting" @click="when = null"><i class="pi pi-times" aria-hidden="true" /></button>
            </span>
            <div class="feed-compose-send">
                <button type="button" class="feed-compose-post" :disabled="Boolean(block) || posting" @click="submit">
                    <i :class="posting ? 'pi pi-spin pi-spinner' : when ? 'pi pi-clock' : 'pi pi-arrow-up'" aria-hidden="true" /> {{ when ? 'Schedule' : 'Post' }}
                </button>
                <button type="button" class="feed-compose-later" :class="{ idle: Boolean(block) }" aria-label="Schedule for later" title="Schedule for later" aria-haspopup="dialog" :disabled="posting" @click="(event) => whenPop.toggle(event)">
                    <i class="pi pi-chevron-down" aria-hidden="true" />
                </button>
            </div>
        </div>

        <Popover ref="whenPop"><ScheduleTime :at="when" @pick="setTime" /></Popover>
    </section>
</template>
