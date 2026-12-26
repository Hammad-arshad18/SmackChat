<script setup>
import { computed, h } from 'vue';
import { parseMarkdown } from '@/lib/markdown';

const props = defineProps({
    text: { type: String, default: '' },
});

const blocks = computed(() => parseMarkdown(props.text));

const words = (nodes) => nodes.map((node) => node.text ?? words(node.children)).join('');

/** Where a link goes, unless its words say so. A model can give a link any words. */
function place(node) {
    let host = node.href.replace(/^mailto:/i, '').split('?')[0];
    try {
        host = new URL(node.href).hostname || host;
    } catch {
        // Not an address the browser knows. It is shown as it is.
    }

    return words(node.children).includes(host) ? null : h('small', ` (${host})`);
}

const inline = (nodes) => nodes.map((node) => {
    if (node.type === 'text') return node.text;
    if (node.type === 'code') return h('code', node.text);
    if (node.type === 'link') return h('a', { href: node.href, title: node.href, target: '_blank', rel: 'noopener noreferrer nofollow' }, [...inline(node.children), place(node)]);

    return h(node.type, inline(node.children));
});

function block(node) {
    switch (node.type) {
        case 'heading':
            // The page has its own title above these.
            return h(`h${Math.min(6, node.level + 2)}`, inline(node.children));
        case 'code':
            return h('pre', { tabindex: 0 }, h('code', node.text));
        case 'rule':
            return h('hr');
        case 'quote':
            return h('blockquote', node.children.map(block));
        case 'list':
            return h(node.ordered ? 'ol' : 'ul', node.ordered && node.start !== 1 ? { start: node.start } : null, node.items.map((item) => h('li', [...inline(item.children), ...item.blocks.map(block)])));
        case 'table':
            return h('div', { class: 'assistant-table', tabindex: 0 }, h('table', [
                h('thead', h('tr', node.head.map((cell) => h('th', { scope: 'col' }, inline(cell))))),
                h('tbody', node.rows.map((row) => h('tr', row.map((cell) => h('td', inline(cell)))))),
            ]));
        default:
            return h('p', node.lines.flatMap((line, index) => (index ? [h('br'), ...inline(line)] : inline(line))));
    }
}

const Blocks = () => blocks.value.map(block);
</script>

<template>
    <div class="assistant-text"><Blocks /></div>
</template>
