<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import Link from '@tiptap/extension-link';
import Mention from '@tiptap/extension-mention';
import Placeholder from '@tiptap/extension-placeholder';
import Underline from '@tiptap/extension-underline';
import StarterKit from '@tiptap/starter-kit';
import { EditorContent, useEditor } from '@tiptap/vue-3';
import EmojiPicker from '@/components/EmojiPicker.vue';
import FeedAi from '@/components/feed/FeedAi.vue';
import MentionMenu from '@/components/feed/MentionMenu.vue';
import { documentText, textToDocument } from '@/lib/feed';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

/**
 * Where the words of a post are written: headings, bold and the like, lists, quotes, code, links,
 * emoji, the people it names, and an AI that helps with the wording. What it gives is a document;
 * the server keeps of it only what a post may have. Everything that can be done is in one row under
 * the text: `start` is before the formatting, `end` after it, and the default slot is above the row.
 */
const props = defineProps({
    /** The document, or null while nothing is written. */
    modelValue: { type: Object, default: null },
    label: { type: String, required: true },
    placeholder: { type: String, default: '' },
    /** The tools are there from the start, and not only once the person writes. */
    open: { type: Boolean, default: false },
});
/** `files` are pictures or documents that were pasted or dropped into the text. */
const emit = defineEmits(['update:modelValue', 'files']);

const office = useOfficeStore();
const auth = useAuthStore();
const active = ref(props.open);
const aiOpen = ref(false);
const assistant = ref(null);
const emojiPop = ref(null);
const linkPop = ref(null);
const linkUrl = ref('');
const mentionItems = ref([]);
const mentionIndex = ref(0);
const mentionOpen = ref(false);
let mentionCommand = null;
let mentionAt = null;
/** What was there before the AI wrote, to give back. */
let beforeAi = null;

const people = computed(() => office.members.filter((person) => person.id !== auth.user?.id));

function openMention(suggestion) {
    mentionOpen.value = suggestion.items.length > 0;
    mentionItems.value = suggestion.items;
    mentionCommand = suggestion.command;
    mentionAt = suggestion.clientRect;
    mentionIndex.value = 0;
}
function choose(index) {
    const person = mentionItems.value[index];
    if (person && mentionCommand) mentionCommand({ id: String(person.id), label: person.name });
}

const editor = useEditor({
    content: props.modelValue || '',
    extensions: [
        StarterKit.configure({ heading: { levels: [2] }, link: false, underline: false }),
        Underline,
        Link.configure({ openOnClick: false, autolink: true }),
        Placeholder.configure({ placeholder: props.placeholder }),
        Mention.configure({
            HTMLAttributes: { class: 'mention' },
            suggestion: {
                items: ({ query }) => people.value.filter((person) => person.name.toLowerCase().includes(query.toLowerCase())).slice(0, 6),
                render: () => ({
                    onStart: openMention,
                    onUpdate: openMention,
                    onKeyDown: ({ event }) => {
                        if (!mentionOpen.value) return false;
                        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                            mentionIndex.value = (mentionIndex.value + (event.key === 'ArrowDown' ? 1 : -1) + mentionItems.value.length) % mentionItems.value.length;

                            return true;
                        }
                        if (event.key === 'Enter' || event.key === 'Tab') {
                            choose(mentionIndex.value);

                            return true;
                        }
                        if (event.key === 'Escape') {
                            // A dialog around the editor stays open.
                            event.stopPropagation();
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
        attributes: { class: 'feed-body', role: 'textbox', 'aria-multiline': 'true', 'aria-label': props.label },
        handlePaste: (view, event) => takeFiles(event, event.clipboardData?.files),
        handleDrop: (view, event) => takeFiles(event, event.dataTransfer?.files),
    },
    onFocus: () => { active.value = true; },
    onUpdate: ({ editor: current }) => emit('update:modelValue', current.isEmpty ? null : current.getJSON()),
});
onBeforeUnmount(() => editor.value?.destroy());

/** Files in the text belong to the post, not to its words. */
function takeFiles(event, list) {
    const files = [...(list || [])];
    if (!files.length) return false;
    event.preventDefault();
    emit('files', files);

    return true;
}

// Emptied from outside, once the post is sent.
watch(() => props.modelValue, (document) => {
    if (document === null && editor.value && !editor.value.isEmpty) editor.value.commands.clearContent();
});

const is = (name, attrs) => Boolean(editor.value?.isActive(name, attrs));
const run = (command, ...args) => editor.value?.chain().focus()[command](...args).run();
const TOOLS = [
    { divider: true },
    { key: 'bold', icon: 'pi pi-bold', label: 'Bold', run: () => run('toggleBold') },
    { key: 'italic', icon: 'pi pi-italic', label: 'Italic', run: () => run('toggleItalic') },
    { key: 'underline', icon: 'pi pi-underline', label: 'Underline', run: () => run('toggleUnderline') },
    { key: 'strike', icon: 'pi pi-strike', label: 'Strikethrough', run: () => run('toggleStrike') },
    { divider: true },
    { key: 'heading', icon: 'pi pi-text-size', label: 'Heading', run: () => run('toggleHeading', { level: 2 }) },
    { key: 'bulletList', icon: 'pi pi-list', label: 'Bullet list', run: () => run('toggleBulletList') },
    { key: 'orderedList', icon: 'pi pi-sort-numeric-down', label: 'Numbered list', run: () => run('toggleOrderedList') },
    { key: 'blockquote', icon: 'pi pi-quote', label: 'Quote', run: () => run('toggleBlockquote') },
    { key: 'codeBlock', icon: 'pi pi-code', label: 'Code', run: () => run('toggleCodeBlock') },
];

function toggleLink(event) {
    linkUrl.value = editor.value?.getAttributes('link').href || '';
    linkPop.value.toggle(event);
}
function applyLink() {
    const href = linkUrl.value.trim();
    if (!href) {
        run('unsetLink');
    } else {
        editor.value.chain().focus().extendMarkRange('link').setLink({ href: /^(https?:|mailto:)/i.test(href) ? href : `https://${href}` }).run();
    }
    linkPop.value?.hide();
}
function insertEmoji(emoji) {
    editor.value?.chain().focus().insertContent(emoji).run();
    emojiPop.value?.hide();
}

const text = computed(() => (props.modelValue ? documentText(props.modelValue) : ''));
function written(words) {
    beforeAi = editor.value.getJSON();
    // With the mentions of people it names, as if the person had picked them.
    editor.value.commands.setContent(textToDocument(words, people.value), { emitUpdate: true });
}
async function toggleAi() {
    aiOpen.value = !aiOpen.value;
    await nextTick();
    if (aiOpen.value) assistant.value?.focus();
    else editor.value?.commands.focus();
}
function undoAi() {
    if (beforeAi) editor.value.commands.setContent(beforeAi, { emitUpdate: true });
    beforeAi = null;
}

defineExpose({
    focus: () => editor.value?.commands.focus('end'),
    clear: () => editor.value?.commands.clearContent(true),
});
</script>

<template>
    <div class="feed-editor" :class="{ active }">
        <EditorContent :editor="editor" class="words" />
        <MentionMenu v-if="mentionOpen" :people="mentionItems" :active="mentionIndex" :at="() => mentionAt?.()" name="feed-editor" @choose="choose" />

        <slot />

        <FeedAi v-show="aiOpen" ref="assistant" class="ai" :text="text" @write="written" @undo="undoAi" @close="toggleAi" />

        <div class="row">
            <slot name="start" />
            <div v-show="active" class="tools" role="toolbar" :aria-label="`Formatting of ${label.toLowerCase()}`">
                <button v-if="assistant?.available" type="button" class="tool ai-tool" :class="{ on: aiOpen }" :aria-expanded="aiOpen" aria-label="Write with AI" @click="toggleAi">
                    <i class="pi pi-sparkles" aria-hidden="true" /> AI
                </button>
                <button type="button" class="tool" aria-label="Mention someone" title="Mention someone" @mousedown.prevent @click="run('insertContent', '@')"><i class="pi pi-at" aria-hidden="true" /></button>
                <button type="button" class="tool" aria-label="Emoji" title="Emoji" aria-haspopup="dialog" @click="(event) => emojiPop.toggle(event)"><i class="pi pi-face-smile" aria-hidden="true" /></button>
                <button type="button" class="tool" :class="{ on: is('link') }" aria-label="Link" title="Link" aria-haspopup="dialog" @click="toggleLink"><i class="pi pi-link" aria-hidden="true" /></button>
                <template v-for="(tool, index) in TOOLS" :key="tool.key || index">
                    <span v-if="tool.divider" class="divider" aria-hidden="true" />
                    <button v-else type="button" class="tool" :class="{ on: is(tool.key) }" :aria-pressed="is(tool.key)" :aria-label="tool.label" :title="tool.label" @mousedown.prevent @click="tool.run">
                        <i :class="tool.icon" aria-hidden="true" />
                    </button>
                </template>
            </div>
            <div v-if="$slots.end" class="end"><slot name="end" /></div>
        </div>

        <Popover ref="emojiPop"><EmojiPicker @select="insertEmoji" /></Popover>
        <Popover ref="linkPop">
            <form class="link-form" @submit.prevent="applyLink">
                <InputText v-model="linkUrl" placeholder="https://" aria-label="Address of the link" autofocus />
                <Button label="Set link" type="submit" />
            </form>
        </Popover>
    </div>
</template>

<style scoped>
.feed-editor {
    min-width: 0;
    border: 1px solid var(--line-field);
    border-radius: var(--radius-md);
    background: var(--surface);
    transition: border-color var(--motion-fast) ease, box-shadow var(--motion-fast) ease;
}

.feed-editor:has(.words:focus-within) {
    border-color: var(--primary);
    box-shadow: 0 0 0 1px var(--primary);
}

.words :deep(.ProseMirror) {
    min-height: 44px;
    max-height: 60dvh;
    overflow: auto;
    padding: 12px 14px 6px;
    outline: none;
    transition: min-height var(--motion-base) var(--curve-out);
}

.active .words :deep(.ProseMirror) { min-height: 96px; }

.words :deep(.is-editor-empty:first-child::before) {
    float: left;
    height: 0;
    color: var(--muted);
    content: attr(data-placeholder);
    pointer-events: none;
}

/* Inside the field it is a part of it, with a line around neither. */
.feed-editor > .ai {
    border-width: 1px 0;
    border-radius: 0;
}

.row {
    display: flex;
    align-items: center;
    gap: 2px;
    padding: 6px 7px;
}

.row :slotted(.icon-btn),
.tool {
    flex: none;
    width: 30px;
    height: 30px;
}

/* On a phone the row is longer than the screen and moves under the finger. */
.tools {
    display: flex;
    flex: 1;
    align-items: center;
    min-width: 0;
    overflow-x: auto;
    scrollbar-width: none;
}

.tools::-webkit-scrollbar { display: none; }

.tool {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 0;
    border: 0;
    border-radius: var(--radius-sm);
    background: none;
    color: var(--muted);
    cursor: pointer;
    transition: background var(--motion-fast) ease, color var(--motion-fast) ease;
}

.tool:hover,
.tool.on {
    background: var(--hover-strong);
    color: var(--ink);
}

.tool:focus-visible { outline-offset: -2px; }

.ai-tool {
    width: auto;
    padding: 0 8px;
    font-weight: 500;
}

.divider {
    flex: none;
    width: 1px;
    height: 16px;
    margin: 0 5px;
    background: var(--line);
}

.end {
    display: flex;
    flex: none;
    align-items: center;
    gap: 8px;
    margin-left: auto;
    padding-left: 6px;
}

.link-form {
    display: flex;
    gap: 8px;
}

@media (max-width: 700px) {
    /* A phone zooms into smaller text and stays there. */
    .words :deep(.ProseMirror) { font-size: 16px; }

    /* Says that there is more of the row. */
    .tools {
        padding-right: 18px;
        mask-image: linear-gradient(90deg, black calc(100% - 22px), transparent);
    }
}

@media (pointer: coarse) {
    .row :slotted(.icon-btn),
    .tool {
        min-width: 38px;
        height: 38px;
    }
}

.reduce-motion .words :deep(.ProseMirror) { transition: none; }

@media (prefers-reduced-motion: reduce) {
    .words :deep(.ProseMirror) { transition: none; }
}
</style>
