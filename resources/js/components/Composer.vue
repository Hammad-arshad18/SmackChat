<script setup>
/**
 * Where a message is written: the field, its files, how it looks, who it names, and the AI on this
 * device. The conversation, an open thread and an edit each have one.
 */
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useEditor, EditorContent } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import Placeholder from '@tiptap/extension-placeholder';
import Link from '@tiptap/extension-link';
import Underline from '@tiptap/extension-underline';
import Mention from '@tiptap/extension-mention';
import { useToast } from '@/toast';
import { takeAgentFollowup } from '@/agent';
import {
    ai,
    aiReadyBadge,
    initAiCapabilities,
    isDownloadRequired,
    prepareModel,
    rewriteDraftLocally,
} from '@/ai';
import AgentAsk from '@/components/AgentAsk.vue';
import AiDownloadDialog from '@/components/AiDownloadDialog.vue';
import FileMark from '@/components/chat/FileMark.vue';
import FormatBar from '@/components/composer/FormatBar.vue';
import UiRing from '@/components/ui/UiRing.vue';
import axios from 'axios';
import api, { errorText } from '@/api';
import { acceptWithHeic, withoutHeicToast } from '@/lib/heic';
import { sizeLabel } from '@/lib/files';
import { warmAttachmentCache } from '@/lib/attachments';
import { discardFile, discardFileLeaving, refusal, sendFile } from '@/lib/uploads';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import EmojiPicker from '@/components/EmojiPicker.vue';

const props = defineProps({
    placeholder: { type: String, default: 'Write a message' },
    members: { type: Array, default: () => [] },
    initial: { type: Object, default: null },
    submitLabel: { type: String, default: 'Send' },
    draftKey: { type: String, default: '' },
    channel: { type: String, default: '' },
    allowAttachments: { type: Boolean, default: true },
    contextMessages: { type: Array, default: () => [] },
    allowPoll: { type: Boolean, default: false },
    // Only the field until someone writes in it, as in the column of a thread.
    compact: { type: Boolean, default: false },
});

const emit = defineEmits(['send', 'typing', 'poll']);

const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
// A phone or tablet with only an on-screen keyboard. A tablet with a
// trackpad or mouse keeps desktop behaviour (Enter sends).
const touchKeyboard = typeof window !== 'undefined'
    && window.matchMedia?.('(pointer: coarse)').matches
    && !window.matchMedia?.('(any-pointer: fine)').matches;
const emojiPop = ref(null);
const linkPop = ref(null);
const aiPop = ref(null);
const writePop = ref(null);
const writeBtn = ref(null);
const agentAsk = ref(null);
const writing = ref(false);
const awake = ref(!props.compact);
const agentPhase = ref('');
const followupSteps = ref([]);
const linkUrl = ref('');
const mentionOpen = ref(false);
const mentionItems = ref([]);
const mentionIndex = ref(0);
const charCount = ref(0);
const fileInput = ref(null);
const attachments = ref([]);
const uploading = ref(false);
let gone = false;
const dragOver = ref(false);
const aiBusy = ref(false);
const aiMode = ref('');
const previousDraftBeforeAi = ref(null);
const downloadConfirm = ref(false);
const downloadBusy = ref(false);
const pendingAiAction = ref(null);
let mentionCommand = null;
let typingAt = 0;
let aiRun = 0;

const maxFiles = 10;
// What the server takes and how large (config/smackchat.php): extension => bytes.
const uploadTypes = computed(() => office.workspace?.uploads?.types || {});
const acceptTypes = computed(() => acceptWithHeic(Object.keys(uploadTypes.value).map((extension) => `.${extension}`).join(',')));

function draftContent() {
    if (props.initial) {
        return props.initial;
    }

    if (!props.draftKey) {
        return '';
    }

    try {
        const saved = localStorage.getItem(`smack.draft.${props.draftKey}`);

        return saved ? JSON.parse(saved) : '';
    } catch {
        return '';
    }
}

function saveDraft(json) {
    if (!props.draftKey || props.initial) {
        return;
    }

    try {
        const text = editor.value?.getText().trim();

        if (text) {
            localStorage.setItem(`smack.draft.${props.draftKey}`, JSON.stringify(json));
        } else {
            localStorage.removeItem(`smack.draft.${props.draftKey}`);
        }
    } catch {
        /* storage can be full or blocked */
    }
}

const editor = useEditor({
    content: draftContent(),
    extensions: [
        StarterKit.configure({ heading: false, link: false, underline: false }),
        Underline,
        Link.configure({ openOnClick: false, autolink: true }),
        Placeholder.configure({ placeholder: props.placeholder }),
        Mention.configure({
            HTMLAttributes: { class: 'mention' },
            suggestion: {
                items: ({ query }) => props.members
                    .filter((member) => member.name.toLowerCase().includes(query.toLowerCase()))
                    .slice(0, 6),
                render: () => ({
                    onStart: (suggestion) => openMention(suggestion),
                    onUpdate: (suggestion) => openMention(suggestion),
                    onKeyDown: ({ event }) => {
                        if (!mentionItems.value.length) {
                            return false;
                        }

                        if (event.key === 'ArrowDown') {
                            mentionIndex.value = (mentionIndex.value + 1) % mentionItems.value.length;
                            return true;
                        }

                        if (event.key === 'ArrowUp') {
                            mentionIndex.value = (mentionIndex.value + mentionItems.value.length - 1) % mentionItems.value.length;
                            return true;
                        }

                        if (event.key === 'Enter' || event.key === 'Tab') {
                            choose(mentionIndex.value);
                            return true;
                        }

                        if (event.key === 'Escape') {
                            mentionOpen.value = false;
                            return true;
                        }

                        return false;
                    },
                    onExit: () => {
                        mentionOpen.value = false;
                        mentionCommand = null;
                    },
                }),
            },
        }),
    ],
    editorProps: {
        handleKeyDown(view, event) {
            if (event.key === 'Enter' && !event.shiftKey) {
                if (mentionOpen.value) {
                    return false;
                }

                // Phone keyboards have no Shift key. There, Enter is a new line
                // and the Send button sends.
                if (touchKeyboard) {
                    return false;
                }

                event.preventDefault();
                submit();
                return true;
            }

            return false;
        },
        handlePaste(view, event) {
            const files = [...(event.clipboardData?.files || [])];
            if (!files.length || !canAttach.value) {
                return false;
            }

            event.preventDefault();
            queueFiles(files);
            return true;
        },
        handleDrop(view, event) {
            const files = [...(event.dataTransfer?.files || [])];
            if (!files.length || !canAttach.value) {
                return false;
            }

            event.preventDefault();
            queueFiles(files);
            return true;
        },
    },
    onFocus: () => {
        writing.value = true;
        awake.value = true;
    },
    onBlur: () => { writing.value = false; },
    onUpdate: ({ editor: current }) => {
        charCount.value = current.getText().length;
        saveDraft(current.getJSON());

        const now = Date.now();
        if (now - typingAt > 2000) {
            typingAt = now;
            emit('typing');
        }
    },
});

onMounted(async () => {
    charCount.value = editor.value?.getText().length || 0;
    if (editor.value?.isEmpty && props.initial) {
        charCount.value = 0;
    }

    try {
        await initAiCapabilities();
    } catch {
        /* the AI toolbar simply stays hidden */
    }

    const steps = takeAgentFollowup(props.channel);

    if (!steps.length) {
        return;
    }

    if (steps.some((step) => step.action === 'reply' || step.action === 'summarize')) {
        const start = Date.now();

        while (!props.contextMessages.length && Date.now() - start < 5000) {
            await new Promise((resolve) => setTimeout(resolve, 250));
        }
    }

    followupSteps.value = steps;
    await nextTick();
    const target = writeBtn.value?.$el || writeBtn.value;

    if (target) {
        writePop.value?.show?.({ currentTarget: target }, target);
    }
});

const canAttach = computed(() => props.allowAttachments && !!props.channel && !props.initial);
const isEmpty = computed(() => charCount.value === 0 && !attachments.value.length);
/** Shown only when it begins to matter. */
const left = computed(() => 8000 - charCount.value);
const canSend = computed(() => !isEmpty.value && !uploading.value && !aiBusy.value && charCount.value <= 8000);
const aiReady = computed(() => ai.engine !== 'unavailable');
const aiBadgeLabel = computed(() => aiReadyBadge());
const aiStatusLabel = computed(() => {
    if (ai.modelState === 'downloading') {
        return '';
    }

    if (!aiBusy.value) {
        return '';
    }

    if (agentPhase.value) {
        return agentPhase.value;
    }

    return 'Rewriting the draft';
});

const aiActions = computed(() => {
    const items = [];

    if (aiBadgeLabel.value) {
        items.push({ label: aiBadgeLabel.value, disabled: true });
        items.push({ separator: true });
    }

    items.push(
        {
            label: 'Make professional',
            icon: 'pi pi-briefcase',
            command: () => runAiRewrite({ tone: 'more-formal', length: 'as-is', action: 'rewrite' }),
        },
        {
            label: 'Make shorter',
            icon: 'pi pi-minus',
            command: () => runAiRewrite({ tone: 'as-is', length: 'shorter', action: 'rewrite' }),
        },
        {
            label: 'More casual',
            icon: 'pi pi-sun',
            command: () => runAiRewrite({ tone: 'more-casual', length: 'as-is', action: 'rewrite' }),
        },
        {
            label: 'Fix grammar',
            icon: 'pi pi-check-circle',
            command: () => runAiRewrite({ tone: 'as-is', length: 'as-is', action: 'fix-grammar' }),
        },
        { separator: true },
        {
            label: 'Ask AI…',
            icon: 'pi pi-sparkles',
            command: () => openWritePop(),
        },
    );

    return items;
});

function openMention(suggestion) {
    mentionOpen.value = true;
    mentionItems.value = suggestion.items;
    mentionCommand = suggestion.command;
    mentionIndex.value = 0;
}

function choose(index) {
    const item = mentionItems.value[index];
    if (!item || !mentionCommand) {
        return;
    }

    mentionCommand({ id: String(item.id), label: item.name });
}

function toggleFormat() {
    ui.setPreference('formatBar', !ui.preferences.formatBar);
    // On a phone this would bring up the keyboard.
    if (!touchKeyboard) editor.value?.commands.focus();
}

function toggleEmoji(event) {
    emojiPop.value.toggle(event);
}

function toggleLink(event) {
    linkUrl.value = editor.value?.getAttributes('link').href || '';
    linkPop.value.toggle(event);
}

function applyLink() {
    const href = linkUrl.value.trim();
    if (!href) {
        editor.value?.chain().focus().unsetLink().run();
    } else {
        const safe = /^(https?:|mailto:)/i.test(href) ? href : `https://${href}`;
        editor.value?.chain().focus().extendMarkRange('link').setLink({ href: safe }).run();
    }
    linkPop.value?.hide?.();
}

function insertEmoji(emoji) {
    editor.value?.chain().focus().insertContent(emoji).run();
    emojiPop.value?.hide?.();
}

/** The same as typing an @: the names come up. It has to stand apart from the word before it. */
function startMention() {
    const { state } = editor.value;
    const before = state.doc.textBetween(Math.max(0, state.selection.from - 1), state.selection.from, '\n');
    editor.value.chain().focus().insertContent(/\S/.test(before) ? ' @' : '@').run();
}

/** With nothing to send, the button leads to the field. */
function pressSend() {
    if (isEmpty.value) focus();
    else submit();
}

function insertText(text) {
    editor.value?.chain().focus().insertContent(text).run();
}

function explainAiUnavailable(action = 'use on-device AI') {
    toast.add({
        severity: 'info',
        summary: 'On-device AI',
        detail: `This browser cannot ${action} on this device. Nothing is sent to the server.`,
        life: 4200,
    });
}

/** One button for all of it: with nothing written yet it asks what to write, otherwise it offers to change what is there. */
function toggleAi(event) {
    if (aiBusy.value) {
        return;
    }

    if (!aiReady.value) {
        explainAiUnavailable('polish drafts');
        return;
    }

    if (isEmpty.value) {
        openWritePop(event);
        return;
    }

    aiPop.value?.toggle(event);
}

async function openWritePop(event) {
    if (aiBusy.value) {
        return;
    }

    if (!aiReady.value) {
        explainAiUnavailable('write drafts');
        return;
    }

    aiPop.value?.hide?.();

    const target = writeBtn.value?.$el || writeBtn.value || event?.currentTarget;

    if (!target) {
        return;
    }

    if (event?.currentTarget) {
        writePop.value?.toggle(event);
    } else {
        writePop.value?.show({ currentTarget: target }, target);
    }

    await nextTick();
    agentAsk.value?.focus?.();
}

/**
 * Make sure the chosen engine has its model before an action runs.
 * Gemini Nano is prepared straight from the click; the Transformers.js model
 * needs an explicit one-time opt-in because it downloads hundreds of MB.
 */
async function ensureAiReady(action) {
    try {
        await initAiCapabilities();
    } catch {
        explainAiUnavailable('run on-device AI');
        return false;
    }

    if (ai.engine === 'unavailable') {
        explainAiUnavailable('run on-device AI');
        return false;
    }

    if (ai.modelState === 'ready') {
        return true;
    }

    if (ai.engine === 'gemini-nano') {
        try {
            await prepareModel();
            return ai.modelState === 'ready';
        } catch (error) {
            if (!isDownloadRequired(error)) {
                toast.add({
                    severity: 'warn',
                    summary: 'On-device AI',
                    detail: errorText(error, 'Could not set up on-device AI.'),
                    life: 3800,
                });
                return false;
            }
        }
    }

    pendingAiAction.value = action;
    downloadConfirm.value = true;
    return false;
}

async function confirmDownload() {
    if (downloadBusy.value) {
        return;
    }

    downloadBusy.value = true;
    const stop = toast.followPercent('ai-model', 'Downloading model', () => ai.downloadPercent);

    try {
        await prepareModel();
        stop();
        toast.finish('ai-model', {
            summary: 'Offline AI ready',
            detail: 'The model is cached on this device.',
            life: 2800,
        });
        downloadConfirm.value = false;
        const action = pendingAiAction.value;
        pendingAiAction.value = null;

        if (ai.modelState === 'ready' && action) {
            await action();
        }
    } catch (error) {
        stop();
        toast.finish('ai-model', {
            severity: 'warn',
            summary: 'Offline AI',
            detail: errorText(error, 'Could not start the offline AI model on this device.'),
            life: 4600,
        });
    } finally {
        downloadBusy.value = false;
    }
}

function cancelDownload() {
    pendingAiAction.value = null;
    downloadConfirm.value = false;
}

function inlineNodesFromLine(line) {
    const nodes = [];
    const people = [...props.members].sort((left, right) => right.name.length - left.name.length);
    let cursor = 0;
    let index = 0;

    while (index < line.length) {
        if (line[index] === '@') {
            const rest = line.slice(index + 1);
            const person = people.find((member) => {
                const name = member.name;
                if (!rest.toLowerCase().startsWith(name.toLowerCase())) {
                    return false;
                }

                const edge = rest[name.length];
                return edge == null || /[\s.,!?;:)\]}]/.test(edge);
            });

            if (person) {
                if (index > cursor) {
                    nodes.push({ type: 'text', text: line.slice(cursor, index) });
                }

                nodes.push({
                    type: 'mention',
                    attrs: { id: String(person.id), label: person.name },
                });

                index += 1 + person.name.length;
                cursor = index;
                continue;
            }
        }

        index += 1;
    }

    if (cursor < line.length) {
        nodes.push({ type: 'text', text: line.slice(cursor) });
    }

    return nodes.length ? nodes : undefined;
}

function documentFromPlainText(text) {
    const lines = String(text || '').replace(/\r\n/g, '\n').split('\n');
    const content = lines.map((line) => {
        const trimmed = line.trimEnd();
        if (!trimmed) {
            return { type: 'paragraph' };
        }

        return {
            type: 'paragraph',
            content: inlineNodesFromLine(trimmed),
        };
    });

    return {
        type: 'doc',
        content: content.length ? content : [{ type: 'paragraph' }],
    };
}

function applyAiText(text) {
    if (!editor.value) {
        return;
    }

    const document = documentFromPlainText(text);
    editor.value.commands.setContent(document, true);
    charCount.value = editor.value.getText().length;
    saveDraft(editor.value.getJSON());
}

function beginAiRun() {
    const snapshot = editor.value?.getJSON() || { type: 'doc', content: [{ type: 'paragraph' }] };
    previousDraftBeforeAi.value = JSON.stringify(snapshot);
    aiBusy.value = true;

    return ++aiRun;
}

function restorePreviousDraft() {
    if (!previousDraftBeforeAi.value || !editor.value) {
        return;
    }

    try {
        editor.value.commands.setContent(JSON.parse(previousDraftBeforeAi.value), true);
        charCount.value = editor.value.getText().length;
        saveDraft(editor.value.getJSON());
    } catch {
        /* keep streamed text if restore fails */
    }
}

async function runAiRewrite(options) {
    const current = editor.value?.getText() || '';
    if (!current.trim() || aiBusy.value) {
        return;
    }

    aiPop.value?.hide?.();
    if (!(await ensureAiReady(() => performRewrite(options)))) {
        return;
    }

    await performRewrite(options);
}

async function performRewrite(options) {
    const current = editor.value?.getText() || '';
    if (!current.trim() || aiBusy.value) {
        return;
    }

    aiMode.value = 'polish';
    const token = beginAiRun();
    toast.loading('ai-draft', 'Polishing', 'On this device');

    try {
        const result = await rewriteDraftLocally(current, options, {
            onChunk: (chunk) => {
                if (token !== aiRun) {
                    return;
                }

                applyAiText(chunk);
            },
        });

        if (token !== aiRun) {
            toast.dismiss('ai-draft');
            return;
        }

        applyAiText(result || current);
        toast.finish('ai-draft', { summary: 'Polished', life: 1600 });
    } catch (error) {
        if (token !== aiRun) {
            toast.dismiss('ai-draft');
            return;
        }

        restorePreviousDraft();
        previousDraftBeforeAi.value = null;
        toast.finish('ai-draft', {
            severity: 'warn',
            summary: 'On-device AI',
            detail: errorText(error, 'Could not polish this draft locally.'),
            life: 3500,
        });
    } finally {
        if (token === aiRun) {
            aiBusy.value = false;
            aiMode.value = '';
        }
    }
}

function composerDraft() {
    return editor.value?.getText() || '';
}

function onAgentDraft(text) {
    if (!previousDraftBeforeAi.value) {
        previousDraftBeforeAi.value = JSON.stringify(editor.value?.getJSON() || { type: 'doc', content: [{ type: 'paragraph' }] });
    }

    applyAiText(text);
}

function onAgentRevert() {
    restorePreviousDraft();
    previousDraftBeforeAi.value = null;
}

function onAgentClose() {
    writePop.value?.hide?.();
}

function onAgentDeliver() {
    aiBusy.value = false;
    agentPhase.value = '';
    submit();
}

function onAgentStarted() {
    followupSteps.value = [];
}

function undoAi() {
    if (!previousDraftBeforeAi.value || !editor.value) {
        return;
    }

    try {
        editor.value.commands.setContent(JSON.parse(previousDraftBeforeAi.value), true);
        charCount.value = editor.value.getText().length;
        saveDraft(editor.value.getJSON());
    } catch {
        /* ignore */
    }

    previousDraftBeforeAi.value = null;
}

function focus() {
    editor.value?.commands.focus();
}

function clear() {
    editor.value?.commands.clearContent(true);
    charCount.value = 0;
    previousDraftBeforeAi.value = null;
    aiBusy.value = false;
    aiMode.value = '';
    agentPhase.value = '';
    writePop.value?.hide?.();
    aiRun += 1;
    attachments.value.forEach((item) => {
        if (item.previewUrl) URL.revokeObjectURL(item.previewUrl);
    });
    attachments.value = [];
    if (props.draftKey) {
        localStorage.removeItem(`smack.draft.${props.draftKey}`);
    }
}

function pickFiles() {
    fileInput.value?.click();
}

function onFilesSelected(event) {
    const files = [...(event.target.files || [])];
    event.target.value = '';
    queueFiles(files);
}

function onDropZone(event) {
    dragOver.value = false;
    // Dropped onto the text, the editor has taken the files already, and the same drop arrives here too.
    if (event.defaultPrevented) return;
    event.preventDefault();
    if (!canAttach.value) return;
    const files = [...(event.dataTransfer?.files || [])];
    queueFiles(files);
}

async function queueFiles(chosen) {
    if (!canAttach.value || !chosen.length) {
        return;
    }

    // An iPhone's HEIC photo is sent as a JPEG.
    const files = await withoutHeicToast(chosen, toast);
    if (gone || !files.length) return;

    const remaining = maxFiles - attachments.value.length;
    if (remaining <= 0) {
        toast.add({ severity: 'warn', summary: 'Attachments', detail: `You can attach up to ${maxFiles} files.`, life: 2800 });
        return;
    }

    const batch = files.slice(0, remaining);
    for (const file of batch) {
        // The person left while an earlier file was uploading.
        if (gone) return;

        const problem = refusal(file, uploadTypes.value);
        if (problem) {
            toast.add({ severity: 'warn', summary: file.name, detail: problem, life: 3200 });
            continue;
        }

        await addFile(file);
    }
}

async function addFile(file) {
    const image = file.type.startsWith('image/');
    const localId = `local-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    attachments.value.push({
        localId,
        id: null,
        file,
        job: {},
        path: `/workspaces/${office.slug}/channels/${props.channel}/attachments`,
        name: file.name,
        size: file.size,
        kind: image ? 'image' : (file.type.startsWith('video/') ? 'video' : 'file'),
        previewUrl: image ? URL.createObjectURL(file) : null,
    });

    await uploadFile(attachments.value.find((item) => item.localId === localId));
}

async function uploadFile(item) {
    const stop = new AbortController();
    Object.assign(item, { uploading: true, progress: 0, error: '', stop });
    uploading.value = true;

    try {
        const attachment = await sendFile({
            api,
            path: item.path,
            file: item.file,
            direct: office.workspace?.uploads?.direct,
            job: item.job,
            signal: stop.signal,
            onProgress: (value) => { item.progress = value; },
        });

        warmAttachmentCache(attachment.id, item.file);
        Object.assign(item, attachment, { file: null });
    } catch (error) {
        if (!axios.isCancel(error)) {
            item.error = errorText(error, 'Could not upload that file.');
        }
    } finally {
        item.uploading = false;
        uploading.value = attachments.value.some((entry) => entry.uploading);
    }
}

function removeAttachment(item) {
    attachments.value = attachments.value.filter((entry) => entry.localId !== item.localId);
    takeBack(item);
}

/** Not part of a message yet, so nobody else has seen it. */
function takeBack(item) {
    item.stop?.abort();
    if (item.previewUrl) URL.revokeObjectURL(item.previewUrl);
    discardFile({ api, path: item.path, job: item.job, ref: item.ref });
}

function uploadLabel(item) {
    if (item.error) return item.error;
    if (!item.uploading) return sizeLabel(item.size);

    return item.progress < 100 ? `Uploading ${item.progress}%` : 'Checking…';
}

function emptyDocument() {
    return { type: 'doc', content: [{ type: 'paragraph' }] };
}

function submit() {
    if (!editor.value || !canSend.value) {
        return;
    }

    if (attachments.value.some((item) => item.error)) {
        toast.add({ severity: 'warn', summary: 'A file did not upload', detail: 'Retry it or remove it, then send.', life: 3200 });
        return;
    }

    if (attachments.value.some((item) => item.uploading || !item.id)) {
        toast.add({ severity: 'warn', summary: 'Still uploading', detail: 'Wait for attachments to finish.', life: 2500 });
        return;
    }

    const text = editor.value.getText().trim();
    const document = text ? editor.value.getJSON() : emptyDocument();
    const files = attachments.value.map(({ id, ref, name, mime, extension, size, width, height, kind, url, direct }) => (
        { id, ref, name, mime, extension, size, width, height, kind, url, direct }
    ));

    emit('send', { document, attachments: files });
    clear();
}

defineExpose({ insertText, focus, clear });

// Closing or reloading the tab leaves the chat too. The list is emptied: a page that the browser
// brings back as it was must not offer files that are gone.
function leavePage() {
    attachments.value.forEach((item) => {
        item.stop?.abort();
        if (item.previewUrl) URL.revokeObjectURL(item.previewUrl);
        discardFileLeaving({ path: item.path, job: item.job, ref: item.ref });
    });
    attachments.value = [];
    uploading.value = false;
}
onMounted(() => window.addEventListener('pagehide', leavePage));

onBeforeUnmount(() => {
    gone = true;
    window.removeEventListener('pagehide', leavePage);
    // Files are not part of a draft. What was sent has already left this list.
    attachments.value.forEach(takeBack);
    editor.value?.destroy();
});
</script>

<template>
    <div
        class="composer"
        :class="{ 'is-dragover': dragOver, asleep: !awake && isEmpty }"
        @dragenter.prevent="canAttach && (dragOver = true)"
        @dragover.prevent="canAttach && (dragOver = true)"
        @dragleave.prevent="dragOver = false"
        @drop="onDropZone"
    >
        <input
            ref="fileInput"
            type="file"
            class="sr-only"
            multiple
            tabindex="-1"
            aria-hidden="true"
            :accept="acceptTypes"
            @change="onFilesSelected"
        />

        <div v-if="mentionOpen && mentionItems.length" class="mention-menu">
            <button
                v-for="(item, index) in mentionItems"
                :key="item.id"
                type="button"
                :class="{ active: index === mentionIndex }"
                @pointermove="mentionIndex = index"
                @mousedown.prevent="choose(index)"
            >
                <PersonAvatar :person="item" />
                <span>{{ item.name }}</span>
                <small>{{ item.title || 'Teammate' }}</small>
            </button>
        </div>

        <Popover ref="emojiPop">
            <EmojiPicker @select="insertEmoji" />
        </Popover>

        <Popover ref="linkPop">
            <form class="link-form" @submit.prevent="applyLink">
                <div class="field">
                    <label for="composer-link">Link to</label>
                    <InputText id="composer-link" v-model="linkUrl" placeholder="https://example.com" fluid autofocus />
                </div>
                <div class="dialog-actions">
                    <Button label="Remove" severity="secondary" type="button" @click="linkUrl = ''; applyLink()" />
                    <Button label="Apply" type="submit" />
                </div>
            </form>
        </Popover>

        <Menu ref="aiPop" :model="aiActions" popup />

        <Popover ref="writePop">
            <div class="ask-here">
                <AgentAsk
                    ref="agentAsk"
                    v-model:busy="aiBusy"
                    v-model:phase="agentPhase"
                    :messages="contextMessages"
                    :channel-slug="channel"
                    :get-draft="composerDraft"
                    :set-draft="onAgentDraft"
                    :initial-steps="followupSteps"
                    @revert="onAgentRevert"
                    @deliver="onAgentDeliver"
                    @started="onAgentStarted"
                    @close="onAgentClose"
                />
            </div>
        </Popover>

        <div v-if="attachments.length" class="files">
            <div v-for="item in attachments" :key="item.localId || item.id" class="file" :class="{ failed: item.error }">
                <img v-if="item.previewUrl || item.kind === 'image'" :src="item.previewUrl || item.url" :alt="item.name" />
                <FileMark v-else :file="item" />
                <span class="two-lines">
                    <strong>{{ item.name }}</strong>
                    <small :role="item.error ? 'alert' : undefined">{{ uploadLabel(item) }}</small>
                </span>
                <button v-if="item.error" type="button" class="icon-btn" aria-label="Retry upload" :disabled="uploading" @click="uploadFile(item)"><i class="pi pi-refresh" aria-hidden="true" /></button>
                <button type="button" class="icon-btn" aria-label="Remove attachment" @click="removeAttachment(item)"><i class="pi pi-times" aria-hidden="true" /></button>
                <span v-if="item.uploading" class="file-done" :style="{ width: `${item.progress}%` }" />
            </div>
        </div>

        <div v-if="ai.modelState === 'downloading'" class="ai-download-row model">
            <span>{{ ai.downloadLabel }}</span>
            <ProgressBar :value="ai.downloadPercent" :show-value="false" class="ai-download-bar" />
        </div>

        <EditorContent :editor="editor" class="composer-input" :class="{ 'is-ai-streaming': aiBusy }" />

        <FormatBar v-if="ui.preferences.formatBar" class="when-awake" :editor="editor" @link="toggleLink" />

        <div class="composer-row when-awake">
            <button v-if="canAttach" type="button" class="icon-btn" aria-label="Attach files" v-tooltip.top="'Attach files'" :disabled="attachments.length >= maxFiles || uploading" @click="pickFiles"><i class="pi pi-paperclip" aria-hidden="true" /></button>
            <button type="button" class="icon-btn" aria-label="Formatting" :aria-expanded="ui.preferences.formatBar" :aria-pressed="ui.preferences.formatBar" v-tooltip.top="ui.preferences.formatBar ? 'Hide formatting' : 'Formatting'" @mousedown.prevent @click="toggleFormat"><i class="pi pi-text-size" aria-hidden="true" /></button>
            <button v-if="members.length" type="button" class="icon-btn" aria-label="Mention someone" v-tooltip.top="'Mention someone'" @mousedown.prevent @click="startMention"><i class="pi pi-at" aria-hidden="true" /></button>
            <button type="button" class="icon-btn" aria-label="Emoji" v-tooltip.top="'Emoji'" @click="toggleEmoji"><i class="pi pi-face-smile" aria-hidden="true" /></button>
            <button v-if="allowPoll" type="button" class="icon-btn" aria-label="Create a poll" v-tooltip.top="'Create a poll'" @click="emit('poll')"><i class="pi pi-chart-bar" aria-hidden="true" /></button>
            <button v-if="aiReady" ref="writeBtn" type="button" class="icon-btn" aria-label="Write with AI" v-tooltip.top="aiBadgeLabel ? `Write with AI. ${aiBadgeLabel}` : 'Write with AI, on this device'" :disabled="aiBusy" @click="toggleAi">
                <i :class="aiBusy ? 'pi pi-spin pi-spinner' : 'pi pi-sparkles'" aria-hidden="true" />
            </button>
            <button v-if="previousDraftBeforeAi && !aiBusy" type="button" class="icon-btn" aria-label="Undo AI" v-tooltip.top="'Undo what the AI wrote'" @click="undoAi"><i class="pi pi-undo" aria-hidden="true" /></button>

            <span class="composer-says">
                <span v-if="aiStatusLabel" role="status">{{ aiStatusLabel }}</span>
                <span v-else-if="left < 1000" :class="{ over: left < 0 }" role="status">{{ left < 0 ? `${-left} too many` : `${left} left` }}</span>
                <span v-else-if="writing && !isEmpty && !touchKeyboard && !compact" class="hint">Shift + Enter for a new line</span>
            </span>

            <Button type="button" :label="submitLabel" :icon="initial ? undefined : 'pi pi-send'" class="send" :disabled="!isEmpty && !canSend" :loading="uploading" @click="pressSend" />
        </div>

        <div v-if="dragOver" class="drop-here"><i class="pi pi-paperclip" aria-hidden="true" />Drop files to attach</div>

        <AiDownloadDialog v-model:visible="downloadConfirm" :busy="downloadBusy" @confirm="confirmDownload" @cancel="cancelDownload" />
    </div>
</template>

<style scoped>
.composer {
    position: relative;
    display: flex;
    flex-direction: column;
    min-width: 0;
    border: 1px solid var(--line-strong);
    border-radius: 20px;
    background: var(--surface);
    box-shadow: 0 10px 30px -18px rgba(6, 38, 28, 0.35);
    transition: border-color var(--motion-fast) ease, box-shadow var(--motion-base) ease;
}

/* While someone writes, it is lit from its own edge. */
.composer:focus-within {
    border-color: color-mix(in srgb, var(--primary) 70%, transparent);
    box-shadow: 0 0 0 4px var(--primary-soft), 0 16px 40px -20px color-mix(in srgb, var(--bar) 60%, transparent);
}

.asleep .when-awake { display: none; }

.composer-input :deep(.ProseMirror) {
    min-height: 44px;
    max-height: 220px;
    overflow: auto;
    padding: 14px 18px 8px;
    outline: none;
    color: var(--text);
    font-size: var(--type-md);
    line-height: 1.55;
}

.asleep .composer-input :deep(.ProseMirror) {
    min-height: 38px;
    padding: 11px 16px;
    font-size: var(--type-base);
}

.composer-input :deep(.ProseMirror p.is-editor-empty:first-child::before) {
    float: left;
    height: 0;
    color: var(--muted);
    content: attr(data-placeholder);
    pointer-events: none;
}

.composer-input :deep(.ProseMirror pre) {
    margin: 4px 0;
    padding: 8px 12px;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    font-family: var(--mono);
    font-size: var(--type-sm);
}

.composer-input :deep(.ProseMirror :not(pre) > code) {
    padding: 1px 5px;
    border-radius: var(--radius-xs);
    background: var(--surface-3);
    font-family: var(--mono);
    font-size: 0.88em;
}

.composer-input :deep(.ProseMirror blockquote) {
    margin: 4px 0;
    padding-left: 10px;
    border-left: 2px solid var(--line-strong);
    color: var(--muted-strong);
}

.composer-input :deep(.ProseMirror :is(ul, ol)) { margin: 2px 0; padding-left: 20px; }
.composer-input :deep(.ProseMirror a) { color: var(--primary); }
.composer-input.is-ai-streaming :deep(.ProseMirror) { color: var(--muted-strong); }

.composer-row {
    display: flex;
    align-items: center;
    gap: 2px;
    padding: 0 8px 8px 10px;
}

.composer-row .icon-btn:disabled { opacity: 0.45; cursor: default; }
.composer-row .icon-btn[aria-expanded="true"] { background: var(--hover-strong); color: var(--ink); }

.composer-says {
    flex: 1;
    min-width: 0;
    padding: 0 10px;
    overflow: hidden;
    color: var(--muted);
    font-size: var(--type-sm);
    text-align: right;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.over { color: var(--danger); font-weight: 600; }
.send.p-button.p-component { flex: none; border-radius: 17px; padding-inline: 16px; }

.files {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding: 10px 10px 0;
}

.file {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    max-width: min(100%, 260px);
    padding: 6px;
    overflow: hidden;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
}

.file.failed {
    max-width: 100%;
    border-color: var(--danger-line);
}

.file.failed small { color: var(--danger-ink); white-space: normal; }
.file .icon-btn { width: 28px; height: 28px; }

.file img {
    flex: none;
    width: 36px;
    height: 36px;
    border-radius: var(--radius-xs);
    object-fit: cover;
}

/* How much of it has arrived. */
.file-done {
    position: absolute;
    bottom: 0;
    left: 0;
    height: 2px;
    background: var(--primary);
    transition: width var(--motion-base) var(--curve-out);
}

.model { margin: 10px 10px 0; }

.link-form {
    display: grid;
    gap: 12px;
    width: 18rem;
}

.ask-here { width: min(92vw - 24px, 25rem); }

.drop-here {
    position: absolute;
    inset: 0;
    z-index: 13;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    border-radius: inherit;
    background: var(--primary-soft);
    color: var(--primary);
    font-weight: 500;
    pointer-events: none;
}

@media (max-width: 700px) {
    /* An iPhone zooms the page into a field with smaller letters. */
    .composer-input :deep(.ProseMirror),
    .asleep .composer-input :deep(.ProseMirror) { font-size: 16px; }
    .composer-input :deep(.ProseMirror) { max-height: 150px; }
    .hint { display: none; }
}

@media (pointer: coarse) {
    .composer-row { gap: 0; }
    .composer-row .icon-btn { min-width: 37px; width: 37px; }
}
</style>
