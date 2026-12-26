<script setup>
import { useConfirm } from 'primevue/useconfirm';
import { errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { useToast } from '@/toast';
import { useAssistantStore } from '@/stores/assistant';
import { timeAgo } from '@/time';

const emit = defineEmits(['open', 'new', 'removed']);
const assistant = useAssistantStore();
const confirm = useConfirm();
const toast = useToast();

function remove(item) {
    confirm.require({
        message: `Delete "${item.title}"? It cannot be brought back.`,
        header: 'Delete conversation',
        icon: 'pi pi-trash',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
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
    <div class="assistant-history">
        <Button label="New chat" icon="pi pi-plus" size="small" severity="secondary" outlined fluid @click="emit('new')" />
        <p v-if="assistant.listed && !assistant.conversations.length" class="fine">Your chats with {{ ASSISTANT }} are kept here. Only you can see them.</p>
        <ul v-else aria-label="Your chats">
            <li v-for="item in assistant.conversations" :key="item.ref" :class="{ 'is-active': item.ref === assistant.ref }">
                <button type="button" class="assistant-past" :aria-current="item.ref === assistant.ref ? 'page' : undefined" @click="emit('open', item.ref)">
                    <span>{{ item.title }}</span>
                    <small>{{ assistant.writing?.ref === item.ref ? 'Writing…' : timeAgo(item.updated_at) }}</small>
                </button>
                <button type="button" class="icon-btn ghost tiny" :aria-label="`Delete ${item.title}`" @click="remove(item)"><i class="pi pi-trash" /></button>
            </li>
        </ul>
    </div>
</template>
