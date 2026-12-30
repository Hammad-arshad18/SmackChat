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
import { documentText, textToDocument } from '@/lib/feed';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

/**
 * Where the words of a post are written: headings, bold and the like, lists, quotes, code, links,
 * emoji, the people it names, and an AI that helps with the wording. What it gives is a document;
 * the server keeps of it only what a post may have.
 */
const props = defineProps({
    /** The document, or null while nothing is written. */
    modelValue: { type: Object, default: null },
    label: { type: String, required: true },
    placeholder: { type: String, default: '' },
    /** On the dark box where a post is made. */
    dark: { type: Boolean, default: false },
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
/** What was there before the AI wrote, to give back. */
let beforeAi = null;

const people = computed(() => office.members.filter((person) => person.id !== auth.user?.id));

function openMention(suggestion) {
    mentionOpen.value = suggestion.items.length > 0;
    mentionItems.value = suggestion.items;
    mentionCommand = suggestion.command;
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
        attributes: { role: 'textbox', 'aria-multiline': 'true', 'aria-label': props.label },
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
    { key: 'bold', icon: 'pi pi-bold', label: 'Bold', run: () => run('toggleBold') },
    { key: 'italic', icon: 'pi pi-italic', label: 'Italic', run: () => run('toggleItalic') },
    { key: 'underline', icon: 'pi pi-underline', label: 'Underline', run: () => run('toggleUnderline') },
    { key: 'strike', icon: 'pi pi-minus', label: 'Strikethrough', run: () => run('toggleStrike') },
    { divider: true },
    { key: 'heading', icon: 'pi pi-hashtag', label: 'Heading', run: () => run('toggleHeading', { level: 2 }) },
    { key: 'bulletList', icon: 'pi pi-list', label: 'Bullet list', run: () => run('toggleBulletList') },
    { key: 'orderedList', icon: 'pi pi-sort-numeric-down', label: 'Numbered list', run: () => run('toggleOrderedList') },
    { key: 'blockquote', icon: 'pi pi-angle-double-right', label: 'Quote', run: () => run('toggleBlockquote') },
    { key: 'codeBlock', icon: 'pi pi-code', label: 'Code', run: () => run('toggleCodeBlock') },
    { divider: true },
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
    <div class="feed-editor" :class="{ dark, active }">
        <EditorContent :editor="editor" class="feed-editor-text" />

        <div v-if="mentionOpen" class="mention-menu feed-mention-menu" role="listbox" aria-label="People to mention">
            <button v-for="(person, index) in mentionItems" :key="person.id" type="button" role="option" :aria-selected="index === mentionIndex" :class="{ active: index === mentionIndex }" @mousedown.prevent="choose(index)">
                <PersonAvatar :person="person" />
                <span>{{ person.name }}</span>
                <small>{{ person.title || 'Teammate' }}</small>
            </button>
        </div>

        <div v-show="active" class="feed-editor-tools" role="toolbar" :aria-label="`Formatting of ${label.toLowerCase()}`">
            <template v-for="(tool, index) in TOOLS" :key="tool.key || index">
                <span v-if="tool.divider" class="feed-editor-divider" aria-hidden="true" />
                <button v-else type="button" :class="{ on: is(tool.key) }" :aria-pressed="is(tool.key)" :aria-label="tool.label" :title="tool.label" @mousedown.prevent @click="tool.run">
                    <i :class="tool.icon" aria-hidden="true" />
                </button>
            </template>
            <button type="button" :class="{ on: is('link') }" aria-label="Link" title="Link" aria-haspopup="dialog" @click="toggleLink"><i class="pi pi-link" aria-hidden="true" /></button>
            <button type="button" aria-label="Emoji" title="Emoji" aria-haspopup="dialog" @click="(event) => emojiPop.toggle(event)"><i class="pi pi-face-smile" aria-hidden="true" /></button>
            <button type="button" aria-label="Mention someone" title="Mention someone" @mousedown.prevent @click="run('insertContent', '@')"><i class="pi pi-at" aria-hidden="true" /></button>
            <button v-if="assistant?.available" type="button" class="feed-editor-ai" :class="{ on: aiOpen }" :aria-expanded="aiOpen" @click="toggleAi">
                <i class="pi pi-sparkles" aria-hidden="true" /> AI
            </button>
        </div>

        <FeedAi v-show="aiOpen" ref="assistant" :text="text" @write="written" @undo="undoAi" @close="toggleAi" />

        <Popover ref="emojiPop"><EmojiPicker @select="insertEmoji" /></Popover>
        <Popover ref="linkPop">
            <form class="feed-editor-link" @submit.prevent="applyLink">
                <InputText v-model="linkUrl" placeholder="https://" aria-label="Address of the link" autofocus />
                <Button label="Set" type="submit" size="small" />
            </form>
        </Popover>
    </div>
</template>
