<script setup>
import { onBeforeUnmount, watch } from 'vue';
import { mergeAttributes, Node } from '@tiptap/core';
import { EditorContent, useEditor } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import { PLACES } from '@/lib/hr';
import { piecesOf } from '@/lib/letters';

/**
 * The text of a letter or a template. A gap is a small label in the text, never brackets: the model has it as
 * `{start_date}` or `[What happened]`, and `answers` says what stands there meanwhile.
 */
const text = defineModel({ type: String, required: true });
const props = defineProps({
    answers: { type: Object, default: () => ({}) },
    disabled: { type: Boolean, default: false },
    label: { type: String, default: 'Text' },
    /** In a template a gap is as it should be. In a letter it still has to be filled in. */
    template: { type: Boolean, default: false },
});
const emit = defineEmits(['gap']);

const Gap = Node.create({
    name: 'gap',
    group: 'inline',
    inline: true,
    atom: true,
    selectable: true,
    addAttributes: () => ({ key: { default: '' }, label: { default: '' }, answer: { default: '' } }),
    parseHTML: () => [{ tag: 'span[data-gap]', getAttrs: (node) => ({ key: node.dataset.gap, label: node.dataset.label, answer: '' }) }],
    renderHTML: ({ node }) => ['span', mergeAttributes({ class: node.attrs.answer ? 'letter-gap filled' : 'letter-gap', 'data-gap': node.attrs.key, 'data-label': node.attrs.label }), node.attrs.answer || node.attrs.label],
    renderText: ({ node }) => node.attrs.key,
});

/* ---- between the text and the page ---- */

function toDoc(value) {
    const paragraphs = String(value || '').replace(/\r/g, '').split(/\n\s*\n/);

    return {
        type: 'doc',
        content: paragraphs.map((paragraph) => ({
            type: 'paragraph',
            content: paragraph.trim().split('\n').flatMap((line, index) => [
                ...(index ? [{ type: 'hardBreak' }] : []),
                ...piecesOf(line, PLACES).map((piece) => (piece.key ? { type: 'gap', attrs: { key: piece.key, label: piece.label, answer: props.answers[piece.key] || '' } } : { type: 'text', text: piece.text })),
            ]),
        })),
    };
}
const toText = (doc) => (doc.content || []).map((paragraph) => (paragraph.content || []).map((node) => (node.type === 'gap' ? node.attrs.key : node.type === 'hardBreak' ? '\n' : node.text || '')).join('')).join('\n\n').replace(/\n{3,}/g, '\n\n').trim();

const editor = useEditor({
    // Letters are plain: what can be printed is paragraphs and line breaks.
    extensions: [StarterKit.configure({ heading: false, bulletList: false, orderedList: false, listItem: false, listKeymap: false, blockquote: false, codeBlock: false, code: false, horizontalRule: false, bold: false, italic: false, strike: false, underline: false, link: false }), Gap],
    content: toDoc(text.value),
    editable: !props.disabled,
    editorProps: {
        attributes: { class: 'letter-editor', role: 'textbox', 'aria-multiline': 'true', 'aria-label': props.label },
        handleClickOn: (view, position, node) => {
            if (node.type.name === 'gap') emit('gap', node.attrs.key);

            return false;
        },
    },
    onUpdate: ({ editor: instance }) => { text.value = toText(instance.getJSON()); },
});

watch(text, (value) => {
    if (editor.value && value !== toText(editor.value.getJSON())) editor.value.commands.setContent(toDoc(value), { emitUpdate: false });
});
watch(() => props.answers, (answers) => {
    if (!editor.value) return;
    const { state, view } = editor.value;
    const change = state.tr;
    state.doc.descendants((node, position) => {
        const answer = node.type.name === 'gap' ? answers[node.attrs.key] || '' : '';
        if (node.type.name === 'gap' && answer !== node.attrs.answer) change.setNodeMarkup(position, undefined, { ...node.attrs, answer });
    });
    if (change.docChanged) view.dispatch(change.setMeta('addToHistory', false));
}, { deep: true });
watch(() => props.disabled, (off) => editor.value?.setEditable(!off));
onBeforeUnmount(() => editor.value?.destroy());

defineExpose({
    /** Where the cursor is, or at the end. */
    add: (key) => {
        const [piece] = piecesOf(key, PLACES);
        editor.value.chain().focus().insertContent([{ type: 'gap', attrs: { key: piece.key, label: piece.label, answer: '' } }, { type: 'text', text: ' ' }]).run();
    },
});
</script>

<template>
    <EditorContent :editor="editor" class="letter-box" :class="{ disabled, template }" />
</template>

<style scoped>
/* What the editor writes has no mark of this component, so it is reached from the box around it. */
.letter-box :deep(.letter-editor) {
    position: relative;
    min-height: 13rem;
    max-height: 26rem;
    padding: 12px 14px;
    border: 1px solid var(--line-field);
    border-radius: var(--radius-sm);
    outline: none;
    background: var(--surface);
    color: var(--text);
    font-size: var(--type-md);
    line-height: 1.6;
    overflow-y: auto;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
}

.letter-box :deep(.letter-editor:focus) {
    border-color: var(--primary);
    box-shadow: 0 0 0 1px var(--primary);
}

.letter-box.disabled :deep(.letter-editor) { opacity: 0.6; }
.letter-box :deep(p) { margin: 0 0 0.85em; }
.letter-box :deep(p:last-child) { margin-bottom: 0; }

/* What still has to be said, by its name. Once it is said it reads like the rest. */
.letter-box :deep(.letter-gap) {
    padding: 1px 6px 2px;
    border-radius: var(--radius-xs);
    background: var(--warn-soft);
    box-shadow: inset 0 0 0 1px var(--warn-line);
    color: var(--warn-ink);
    font-size: var(--type-base);
    cursor: pointer;
}

.letter-box :deep(.letter-gap.filled) {
    padding: 0;
    border-bottom: 1px dotted var(--line-strong);
    border-radius: 0;
    background: none;
    box-shadow: none;
    color: inherit;
    font-size: inherit;
}

.letter-box.template :deep(.letter-gap) {
    background: var(--primary-soft);
    box-shadow: none;
    color: var(--primary);
    cursor: default;
}

.letter-box :deep(.letter-gap.ProseMirror-selectednode) { outline: 2px solid var(--primary); }
</style>
