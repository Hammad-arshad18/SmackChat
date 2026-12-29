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
