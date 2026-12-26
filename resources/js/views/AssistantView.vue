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
    <div class="assistant">
        <aside class="assistant-rail" :aria-label="`Chats with ${ASSISTANT}`">
            <AssistantHistory @open="go" @new="go()" @removed="go()" />
        </aside>

        <section class="assistant-main" :aria-label="ASSISTANT">
            <div class="assistant-bar">
                <Button icon="pi pi-history" label="Chats" text size="small" severity="secondary" aria-haspopup="dialog" @click="history.toggle($event)" />
                <Button icon="pi pi-plus" label="New chat" text size="small" severity="secondary" @click="go()" />
                <Popover ref="history"><AssistantHistory class="in-popover" @open="go" @new="go()" @removed="go()" /></Popover>
            </div>
            <AssistantChat ref="chat" @gone="router.replace(address())" />
        </section>
    </div>
</template>
