<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AssistantChat from '@/components/AssistantChat.vue';
import AssistantHistory from '@/components/AssistantHistory.vue';
import TockMark from '@/components/TockMark.vue';
import { ASSISTANT, clampSpot } from '@/lib/assistant';
import { useAssistantStore } from '@/stores/assistant';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

/** Tock on every page: a button that opens the same chat as its page. It can be dragged out of the way. */
const DRAG = 6;
const STEP = 48;

const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const assistant = useAssistantStore();
const ui = useUiStore();

const open = ref(false);
/** An answer came while the panel was closed. */
const unseen = ref(false);
const chat = ref(null);
const button = ref(null);
const history = ref(null);
const height = ref(window.innerHeight);
const dragged = ref(null);

const small = () => window.matchMedia('(max-width: 640px)').matches;
const spot = computed(() => clampSpot(dragged.value || ui.preferences.assistantSpot, height.value));

const onResize = () => { height.value = window.innerHeight; };
onMounted(() => window.addEventListener('resize', onResize));
onUnmounted(() => {
    window.removeEventListener('resize', onResize);
    stopDragging();
});

// Whatever was opened from the panel would be under it on a phone.
watch(() => route.fullPath, () => { if (open.value && small()) open.value = false; });

watch(() => assistant.writing, (writing) => { if (!writing && !open.value && assistant.messages.length) unseen.value = true; });

async function show() {
    open.value = true;
    unseen.value = false;
    await nextTick();
    // The chat goes on where it was, on whichever page that happened.
    if (assistant.ref) await chat.value?.show(assistant.ref);
    chat.value?.focus();
}

function close() {
    open.value = false;
    nextTick(() => button.value?.focus());
}

function pick(conversation) {
    history.value?.hide();
    chat.value.show(conversation);
    chat.value.focus();
}

function openPage() {
    router.push(`/w/${office.slug}/assistant${assistant.ref ? `/${assistant.ref}` : ''}`);
}

function onEscape(event) {
    // A dialog or menu over the panel closes first.
    if (event.defaultPrevented || document.querySelector('.p-dialog-mask, .p-popover')) return;
    close();
}

// ---- moving the button

let start = null;
let moved = false;

function onDown(event) {
    if (event.button !== 0) return;
    start = { x: event.clientX, y: event.clientY, bottom: spot.value.bottom };
    moved = false;
    window.addEventListener('pointermove', onMove);
    window.addEventListener('pointerup', onUp);
    window.addEventListener('pointercancel', onUp);
}

function onMove(event) {
    if (!moved && Math.hypot(event.clientX - start.x, event.clientY - start.y) < DRAG) return;
    moved = true;
    dragged.value = { side: event.clientX < window.innerWidth / 2 ? 'left' : 'right', bottom: start.bottom + start.y - event.clientY };
}

function onUp() {
    stopDragging();
    if (dragged.value) ui.setPreference('assistantSpot', spot.value);
    dragged.value = null;
    // After the click that belongs to this drag. There is none when it ended beside the button.
    setTimeout(() => { moved = false; });
}

function stopDragging() {
    window.removeEventListener('pointermove', onMove);
    window.removeEventListener('pointerup', onUp);
    window.removeEventListener('pointercancel', onUp);
}

function onClick() {
    // The click that ends a drag opens nothing.
    if (!moved) show();
}

function onKey(event) {
    const change = {
        ArrowUp: { bottom: spot.value.bottom + STEP },
        ArrowDown: { bottom: spot.value.bottom - STEP },
        ArrowLeft: { side: 'left' },
        ArrowRight: { side: 'right' },
    }[event.key];
    if (!change) return;
    event.preventDefault();
    ui.setPreference('assistantSpot', clampSpot({ ...spot.value, ...change }, height.value));
}
</script>

<template>
    <button
        v-if="!open"
        ref="button"
        type="button"
        class="tock-button"
        :class="[spot.side, { dragging: dragged }]"
        :style="{ '--tock-bottom': `${spot.bottom}px` }"
        :aria-label="unseen ? `Open ${ASSISTANT}. There is a new answer.` : `Open ${ASSISTANT}`"
        aria-description="Arrow keys move this button."
        aria-haspopup="dialog"
        @pointerdown="onDown"
        @click="onClick"
        @keydown="onKey"
    >
        <TockMark :size="52" :thinking="Boolean(assistant.writing)" />
        <span v-if="unseen" class="tock-unseen" aria-hidden="true" />
    </button>

    <section v-else class="tock-panel" :class="spot.side" role="dialog" :aria-label="ASSISTANT" @keydown.esc="onEscape">
        <header>
            <TockMark :size="30" :thinking="Boolean(assistant.writing)" />
            <strong>{{ ASSISTANT }}</strong>
            <Button icon="pi pi-plus" text rounded size="small" severity="secondary" aria-label="New chat" v-tooltip.bottom="'New chat'" @click="pick(null)" />
            <Button icon="pi pi-history" text rounded size="small" severity="secondary" aria-label="Your chats" aria-haspopup="dialog" v-tooltip.bottom="'Your chats'" @click="history.toggle($event)" />
            <Button icon="pi pi-expand" text rounded size="small" severity="secondary" aria-label="Open the full page" v-tooltip.bottom="'Full page'" @click="openPage" />
            <Button icon="pi pi-times" text rounded size="small" severity="secondary" :aria-label="`Close ${ASSISTANT}`" @click="close" />
            <Popover ref="history"><AssistantHistory class="in-popover" @open="pick" @new="pick(null)" /></Popover>
        </header>
        <AssistantChat ref="chat" compact />
    </section>
</template>
