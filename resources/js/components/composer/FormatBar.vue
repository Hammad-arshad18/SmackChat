<script setup>
/** How the words look. It unfolds under them when it is asked for, and stays that way on this device. */
const props = defineProps({
    editor: { type: Object, default: null },
});
defineEmits(['link']);

const TOOLS = [
    [
        { icon: 'pi-bold', name: 'Bold', key: '⌘B', run: 'toggleBold', is: 'bold' },
        { icon: 'pi-italic', name: 'Italic', key: '⌘I', run: 'toggleItalic', is: 'italic' },
        { icon: 'pi-underline', name: 'Underline', key: '⌘U', run: 'toggleUnderline', is: 'underline' },
        { icon: 'pi-strike', name: 'Strikethrough', run: 'toggleStrike', is: 'strike' },
    ],
    [
        { icon: 'pi-list', name: 'Bullet list', run: 'toggleBulletList', is: 'bulletList' },
        { icon: 'pi-sort-numeric-down', name: 'Numbered list', run: 'toggleOrderedList', is: 'orderedList' },
        { icon: 'pi-quote', name: 'Quote', run: 'toggleBlockquote', is: 'blockquote' },
        { icon: 'pi-code', name: 'Code', run: 'toggleCode', is: 'code' },
    ],
];

const run = (tool) => props.editor?.chain().focus()[tool.run]().run();
</script>

<template>
    <div class="format" role="toolbar" aria-label="Formatting">
        <span v-for="(group, index) in TOOLS" :key="index" class="format-group">
            <button
                v-for="tool in group"
                :key="tool.name"
                type="button"
                class="icon-btn"
                :aria-pressed="Boolean(editor?.isActive(tool.is))"
                :aria-label="tool.name"
                v-tooltip.top="tool.key ? `${tool.name} ${tool.key}` : tool.name"
                @mousedown.prevent
                @click="run(tool)"
            >
                <i class="pi" :class="tool.icon" aria-hidden="true" />
            </button>
            <button v-if="index" type="button" class="icon-btn" :aria-pressed="Boolean(editor?.isActive('link'))" aria-label="Link" v-tooltip.top="'Link'" @mousedown.prevent @click="$emit('link', $event)"><i class="pi pi-link" aria-hidden="true" /></button>
        </span>
    </div>
</template>

<style scoped>
.format {
    display: flex;
    gap: 6px;
    padding: 0 6px 2px;
    overflow-x: auto;
    scrollbar-width: none;
}

.format-group {
    display: flex;
    flex: none;
    gap: 2px;
}

.format-group + .format-group {
    padding-left: 6px;
    border-left: 1px solid var(--line);
}

.icon-btn { height: 28px; }
.icon-btn:focus-visible { outline-offset: -2px; }
.icon-btn[aria-pressed="true"] { background: var(--primary-soft); color: var(--primary); }
</style>
