<script setup>
import { useConfirm } from 'primevue/useconfirm';
import { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { useToast } from '@/toast';
import { useAssistantStore } from '@/stores/assistant';
import { timeAgo } from '@/time';

/** The person's own chats with the assistant. `removed` says that the one on the screen was deleted. */
const emit = defineEmits(['open', 'new', 'removed']);
const assistant = useAssistantStore();
const confirm = useConfirm();
const toast = useToast();

function remove(item) {
    confirm.require({
        message: `Delete "${item.title}"? It cannot be brought back.`,
        header: 'Delete this chat?',
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            const shown = assistant.ref === item.ref;
            try {
                await assistant.remove(item.ref);
                if (shown) emit('removed');
            } catch (error) {
                toast.add({ severity: 'error', summary: ASSISTANT, detail: errorText(error), life: 4200 });
            }
        },
    });
}
</script>

<template>
    <div class="history">
        <Button label="New chat" icon="pi pi-plus" severity="secondary" fluid @click="emit('new')" />
        <p v-if="assistant.listed && !assistant.conversations.length" class="fine">Your chats with {{ ASSISTANT }} are kept here. Only you can see them.</p>
        <ul v-else aria-label="Your chats">
            <li v-for="item in assistant.conversations" :key="item.ref" :class="{ 'is-open': item.ref === assistant.ref }">
                <button type="button" class="two-lines" :aria-current="item.ref === assistant.ref ? 'page' : undefined" @click="emit('open', item.ref)">
                    <span>{{ item.title }}</span>
                    <small>{{ assistant.writing?.ref === item.ref ? 'Writing' : timeAgo(item.updated_at) }}</small>
                </button>
                <button type="button" class="icon-btn tiny" :aria-label="`Delete ${item.title}`" title="Delete" @click="remove(item)"><i class="pi pi-trash" aria-hidden="true" /></button>
            </li>
        </ul>
    </div>
</template>

<style scoped>
.history {
    display: flex;
    flex-direction: column;
    gap: 10px;
    min-height: 0;
    padding: 14px 10px;
}

.history > .p-button { flex: none; }
.fine { padding: 0 8px; }

ul {
    position: relative;
    display: grid;
    align-content: start;
    grid-template-columns: minmax(0, 1fr);
    gap: 1px;
    min-height: 0;
    margin: 0;
    padding: 0;
    overflow: auto;
    list-style: none;
    scrollbar-width: thin;
    scrollbar-color: var(--line-strong) transparent;
}

li {
    display: flex;
    align-items: center;
    padding-right: 6px;
    border-radius: var(--radius-sm);
}

li:hover { background: var(--hover-strong); }
li.is-open { background: var(--selected); }

li > .two-lines {
    padding: 7px 4px 7px 10px;
    border: 0;
    border-radius: var(--radius-sm);
    background: none;
    color: var(--text);
    text-align: left;
    cursor: pointer;
}

li > .two-lines:focus-visible { outline-offset: -2px; }

/* A finger cannot hover, so on a touch screen it is always there. */
@media (hover: hover) {
    li .icon-btn { opacity: 0; }
    li:is(:hover, :focus-within) .icon-btn { opacity: 1; }
}

/* In a popover it has a width and an end of its own. */
.history.in-popover {
    width: min(300px, calc(100vw - 48px));
    max-height: min(460px, 70dvh);
    padding: 0;
}
</style>
