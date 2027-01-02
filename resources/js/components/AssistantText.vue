<script setup>
import { computed, h } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { parseMarkdown } from '@/lib/markdown';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({
    text: { type: String, default: '' },
});

const router = useRouter();
const office = useOfficeStore();
const blocks = computed(() => parseMarkdown(props.text));

/** A page of this workspace that the app has. Anything else a model called a page stays words. */
function isPage(path) {
    if (!path.startsWith(`/w/${office.slug}/`) && path !== `/w/${office.slug}`) return false;
    const route = router.resolve(path);

    return route.matched.length > 1 && !route.params.channel;
}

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
    if (node.type === 'page') return isPage(node.path) ? h(RouterLink, { to: node.path }, () => inline(node.children)) : inline(node.children);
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

<style scoped>
.assistant-text {
    min-width: 0;
    max-width: 100%;
    font-size: var(--type-md);
    line-height: 1.55;
    overflow-wrap: anywhere;
}

.assistant-text > :deep(*) { margin: 0 0 0.7em; }
.assistant-text > :deep(:last-child) { margin-bottom: 0; }

.assistant-text :deep(:is(h3, h4, h5, h6)) {
    margin-top: 1.1em;
    margin-bottom: 0.4em;
    color: var(--ink);
    font-size: var(--type-md);
    font-weight: 600;
}

.assistant-text > :deep(:first-child) { margin-top: 0; }
.assistant-text :deep(:is(ul, ol)) { padding-left: 1.4em; }
.assistant-text :deep(li + li) { margin-top: 0.25em; }
.assistant-text :deep(li > :is(ul, ol, p)) { margin: 0.25em 0 0; }

.assistant-text :deep(a) {
    color: var(--primary);
    text-decoration: underline;
    text-underline-offset: 2px;
}

.assistant-text :deep(a small) { color: var(--muted); }

.assistant-text :deep(code) {
    padding: 1px 5px;
    border-radius: var(--radius-xs);
    background: var(--surface-3);
    font-family: var(--mono);
    font-size: 0.9em;
}

.assistant-text :deep(pre) {
    overflow-x: auto;
    padding: 10px 12px;
    border-radius: var(--radius-sm);
    background: var(--surface-3);
    font-size: var(--type-base);
}

.assistant-text :deep(pre code) {
    padding: 0;
    background: none;
    font-size: inherit;
}

.assistant-text :deep(blockquote) {
    padding-left: 12px;
    border-left: 2px solid var(--line-strong);
    color: var(--muted-strong);
}

.assistant-text :deep(blockquote p) { margin: 0; }

.assistant-text :deep(hr) {
    border: 0;
    border-top: 1px solid var(--line);
}

/* A wide table scrolls by itself, not the conversation. */
.assistant-text :deep(.assistant-table) {
    width: fit-content;
    max-width: 100%;
    overflow-x: auto;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

.assistant-text :deep(table) {
    border-spacing: 0;
    font-size: var(--type-base);
}

.assistant-text :deep(:is(th, td)) {
    padding: 7px 14px;
    border-bottom: 1px solid var(--line-soft);
    text-align: left;
    vertical-align: top;
}

.assistant-text :deep(th) {
    border-bottom-color: var(--line);
    background: var(--surface-2);
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
    white-space: nowrap;
}

.assistant-text :deep(tr:last-child td) { border-bottom: 0; }
</style>
