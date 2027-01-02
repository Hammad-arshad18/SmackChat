<script setup>
import { onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AssistantChat from '@/components/AssistantChat.vue';
import AssistantHistory from '@/components/AssistantHistory.vue';
import { ASSISTANT } from '@/lib/assistant';
import { useAssistantStore } from '@/stores/assistant';
import { useOfficeStore } from '@/stores/office';

const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const assistant = useAssistantStore();
const chat = ref(null);
const history = ref(null);

const address = (conversation) => `/w/${office.slug}/assistant${conversation ? `/${conversation}` : ''}`;

onMounted(async () => {
    await chat.value.show(route.params.conversation);
    chat.value?.focus();
    // Back on this page while an answer is still on its way.
    if (!route.params.conversation && assistant.ref) router.replace(address(assistant.ref));
});

watch(() => route.params.conversation, (conversation) => {
    // Its address came with the answer: it is on the screen already.
    if (route.meta.assistant && route.params.slug === assistant.slug && (conversation || null) !== assistant.ref) chat.value?.show(conversation);
});

// A new conversation has an address once the server has saved it.
watch(() => assistant.ref, (conversation) => {
    if (conversation && route.meta.assistant && !route.params.conversation) router.replace(address(conversation));
});

function go(conversation) {
    history.value?.hide();
    if (!conversation) assistant.startNew();
    router.push(address(conversation));
    chat.value.focus();
}
</script>

<template>
    <div class="tock-page">
        <aside :aria-label="`Chats with ${ASSISTANT}`">
            <AssistantHistory @open="go" @new="go()" @removed="go()" />
        </aside>

        <section :aria-label="ASSISTANT">
            <div class="top">
                <Button icon="pi pi-history" label="Chats" severity="secondary" aria-haspopup="dialog" @click="history.toggle($event)" />
                <Button icon="pi pi-plus" label="New chat" severity="secondary" @click="go()" />
                <Popover ref="history"><AssistantHistory class="in-popover" @open="go" @new="go()" @removed="go()" /></Popover>
            </div>
            <AssistantChat ref="chat" @gone="router.replace(address())" />
        </section>
    </div>
</template>

<style scoped>
.tock-page {
    display: flex;
    flex: 1;
    min-width: 0;
    min-height: 0;
}

aside {
    display: flex;
    flex: none;
    width: 248px;
    min-height: 0;
    border-right: 1px solid var(--line);
}

aside > * {
    flex: 1;
    min-width: 0;
}

section {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
}

.top { display: none; }

@media (max-width: 1080px) {
    aside { display: none; }

    .top {
        display: flex;
        flex: none;
        gap: 8px;
        padding: 10px var(--edge);
        border-bottom: 1px solid var(--line);
    }
}
</style>
