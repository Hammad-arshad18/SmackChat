<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import api, { errorText } from '@/api';
import { acceptWithHeic, withoutHeicToast } from '@/lib/heic';
import FeedEditor from '@/components/feed/FeedEditor.vue';
import FileMark from '@/components/feed/FileMark.vue';
import ScheduleTime from '@/components/feed/ScheduleTime.vue';
import { documentText, postBlock, scheduleLabel } from '@/lib/feed';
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

const auth = useAuthStore();
const office = useOfficeStore();
const feed = useFeedStore();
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
            api, path: path(), files: path(), file: item.ready.file, direct: feed.uploads.direct || feed.uploads.sealed, job: item.job,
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

/** Under the name of a file: how far it is, what went wrong, or how large it is. */
function stateOf(item) {
    if (item.status === 'failed') return item.error;
    if (item.status === 'done') return sizeLabel(item.size);
    if (item.status === 'waiting') return 'Waiting';

    return item.progress < 100 ? `${item.progress}%` : 'Checking';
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
        class="make"
        aria-label="Make a post"
        @dragover.prevent="dragging = true"
        @dragleave.self="dragging = false"
        @drop="dropped"
        @paste="pasted"
    >
        <PersonAvatar :person="auth.user" class="me" />
        <FeedEditor v-model="words" class="box" :class="{ dragging }" label="Your post" placeholder="What should everyone know?" @files="add">
            <ul v-if="files.length" class="files">
                <li v-for="item in files" :key="item.key" :class="item.status">
                    <img v-if="item.preview" :src="item.preview" alt="">
                    <FileMark v-else :extension="item.extension" />
                    <span class="two-lines"><strong :title="item.name">{{ item.name }}</strong><small :role="item.status === 'failed' ? 'alert' : undefined" :title="item.error || undefined">{{ stateOf(item) }}</small></span>
                    <button v-if="item.status === 'failed'" type="button" class="icon-btn tiny" :aria-label="`Try ${item.name} again`" @click="retry(item)"><i class="pi pi-refresh" aria-hidden="true" /></button>
                    <button type="button" class="icon-btn tiny" :aria-label="`Remove ${item.name}`" :disabled="posting" @click="take(item)"><i class="pi pi-times" aria-hidden="true" /></button>
                    <span v-if="item.status === 'uploading'" class="progress" :style="{ width: `${item.progress}%` }" aria-hidden="true" />
                </li>
            </ul>
            <p v-if="dragging" class="line"><i class="pi pi-download" aria-hidden="true" /> Drop the files here</p>
            <div v-if="files.length || when" class="line">
                <span v-if="when" class="when">
                    <i class="pi pi-clock" aria-hidden="true" /> {{ scheduleLabel(when) }}
                    <button type="button" class="icon-btn tiny" aria-label="Post it now instead" title="Post it now instead" :disabled="posting" @click="when = null"><i class="pi pi-times" aria-hidden="true" /></button>
                </span>
                <span class="count" aria-live="polite">{{ files.length ? (block || `${files.length} of ${most} files`) : '' }}</span>
            </div>

            <template #start>
                <input ref="chooser" type="file" class="sr-only" multiple :accept="accept" tabindex="-1" aria-hidden="true" @change="chosen">
                <button type="button" class="icon-btn add" title="Pictures" aria-label="Add pictures" :disabled="files.length >= most" @click="choose(true)"><i class="pi pi-image" aria-hidden="true" /><span>Pictures</span></button>
                <button type="button" class="icon-btn add" title="Documents" aria-label="Add documents" :disabled="files.length >= most" @click="choose(false)"><i class="pi pi-paperclip" aria-hidden="true" /><span>Documents</span></button>
            </template>
            <template #end>
                <div class="send">
                    <Button :label="when ? 'Schedule' : 'Post'" :loading="posting" :disabled="Boolean(block) || posting" @click="submit" />
                    <Button icon="pi pi-chevron-down" :class="{ idle: Boolean(block) }" aria-label="Schedule for later" title="Schedule for later" aria-haspopup="dialog" :disabled="posting" @click="(event) => whenPop.toggle(event)" />
                </div>
            </template>
        </FeedEditor>

        <Popover ref="whenPop"><ScheduleTime :at="when" @pick="setTime" /></Popover>
    </section>
</template>

<style scoped>
.make { position: relative; }

.me.p-avatar.p-component {
    position: absolute;
    top: 16px;
    left: 20px;
    z-index: 1;
    width: 40px;
    height: 40px;
}

.box {
    border-color: transparent;
    border-radius: var(--radius-lg);
    background: var(--canvas);
    box-shadow: var(--sheet);
}

.box.dragging { border: 1px dashed var(--primary); }

.box :deep(.words .ProseMirror) {
    min-height: 68px;
    padding: 25px 20px 8px 72px;
    font-size: 15px;
}

.box.active :deep(.words .ProseMirror) { min-height: 112px; }
.box :deep(.row) { padding: 8px 12px 12px; }

/* With their names until someone writes. Then the tools need the room. */
.icon-btn.add { display: inline-flex; align-items: center; justify-content: center; width: auto; gap: 7px; padding: 0 11px; font-weight: 500; }
.box.active .icon-btn.add { width: 30px; padding: 0; }
.box.active .icon-btn.add span { display: none; }

.files {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 1fr));
    gap: 8px;
    margin: 0;
    padding: 6px 20px;
    list-style: none;
}

.files li {
    position: relative;
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    overflow: hidden;
    padding: 6px 8px 6px 6px;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
}

.files img {
    flex: none;
    width: 36px;
    height: 36px;
    border-radius: var(--radius-sm);
    object-fit: cover;
}

.files .failed { border-color: var(--danger-line); }
.files .failed small { color: var(--danger); }

.progress {
    position: absolute;
    bottom: 0;
    left: 0;
    height: 2px;
    background: var(--bar);
    transition: width var(--motion-base) ease;
}

.line {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 12px;
    padding: 4px 20px;
    color: var(--muted);
}

.when {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: var(--ink);
    font-weight: 500;
}

.when > .pi {
    color: var(--muted);
    font-size: 14px;
}

.count:empty { display: none; }

.send { display: flex; gap: 1px; }
.send > .p-button.p-component:first-child { border-top-right-radius: 0; border-bottom-right-radius: 0; }

.send > .p-button.p-component:last-child {
    width: 28px;
    border-top-left-radius: 0;
    border-bottom-left-radius: 0;
}

/* As quiet as the button beside it while there is nothing to post. It still opens. */
.send > .p-button.p-component.idle { opacity: 0.6; }

.icon-btn:disabled {
    opacity: 0.45;
    cursor: default;
}

@container post (max-width: 560px) {
    .me.p-avatar.p-component { left: 16px; }
    .box :deep(.words .ProseMirror) { padding: 24px 16px 8px 66px; font-size: 16px; }
}

@media (pointer: coarse) {
    .box.active .icon-btn.add { width: 38px; }
    .send > .p-button.p-component:last-child { width: 36px; }
}
</style>
