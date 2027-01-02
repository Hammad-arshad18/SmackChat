<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AssistantChat from '@/components/AssistantChat.vue';
import AssistantHistory from '@/components/AssistantHistory.vue';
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
        class="tock-button floats"
        :class="[spot.side, { dragging: dragged }]"
        :style="{ '--tock-bottom': `${spot.bottom}px` }"
        :aria-label="unseen ? `Open ${ASSISTANT}. There is a new answer.` : `Open ${ASSISTANT}`"
        aria-description="Arrow keys move this button."
        aria-haspopup="dialog"
        @pointerdown="onDown"
        @click="onClick"
        @keydown="onKey"
    >
        <i :class="assistant.writing ? 'pi pi-spin pi-spinner' : 'tock-icon'" aria-hidden="true" />
        <span v-if="unseen" class="unseen" aria-hidden="true" />
    </button>

    <section v-else class="tock-panel floats" :class="spot.side" role="dialog" :aria-label="ASSISTANT" @keydown.esc="onEscape">
        <header>
            <h2>{{ ASSISTANT }}</h2>
            <button type="button" class="icon-btn" aria-label="New chat" v-tooltip.bottom="'New chat'" @click="pick(null)"><i class="pi pi-plus" aria-hidden="true" /></button>
            <button type="button" class="icon-btn" aria-label="Your chats" aria-haspopup="dialog" v-tooltip.bottom="'Your chats'" @click="history.toggle($event)"><i class="pi pi-history" aria-hidden="true" /></button>
            <button type="button" class="icon-btn" aria-label="Open the full page" v-tooltip.bottom="'Full page'" @click="openPage"><i class="pi pi-expand" aria-hidden="true" /></button>
            <button type="button" class="icon-btn" :aria-label="`Close ${ASSISTANT}`" @click="close"><i class="pi pi-times" aria-hidden="true" /></button>
            <Popover ref="history"><AssistantHistory class="in-popover" @open="pick" @new="pick(null)" /></Popover>
        </header>
        <AssistantChat ref="chat" compact />
    </section>
</template>

<style scoped>
.tock-button {
    --tock-edge: 20px;
    position: fixed;
    bottom: calc(var(--tock-bottom) + env(safe-area-inset-bottom));
    z-index: 60;
    display: grid;
    place-items: center;
    width: 40px;
    height: 40px;
    padding: 0;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-md);
    background: var(--surface);
    color: var(--primary);
    font-size: 18px;
    box-shadow: var(--float);
    cursor: pointer;
    touch-action: none;
    user-select: none;
    transition: background var(--motion-fast) ease;
}

.tock-button.right { right: calc(var(--tock-edge) + env(safe-area-inset-right)); }
.tock-button.left { left: calc(var(--tock-edge) + env(safe-area-inset-left)); }
.tock-button:hover { background: var(--hover-strong); }
.tock-button.dragging { cursor: grabbing; }

.unseen {
    position: absolute;
    top: -4px;
    right: -4px;
    width: 11px;
    height: 11px;
    border: 2px solid var(--canvas);
    border-radius: 50%;
    background: var(--danger);
}

.tock-panel {
    position: fixed;
    bottom: 20px;
    z-index: 60;
    display: flex;
    flex-direction: column;
    width: 400px;
    height: min(640px, calc(100dvh - 40px));
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
    box-shadow: var(--float-high);
}

.tock-panel.right { right: 20px; }
.tock-panel.left { left: 20px; }

header {
    display: flex;
    flex: none;
    align-items: center;
    gap: 2px;
    min-height: 48px;
    padding: 0 8px 0 16px;
    border-bottom: 1px solid var(--line);
}

h2 { flex: 1; }

/* On the left it stands beside the menu, not on it. */
@media (min-width: 1081px) {
    .tock-button.left,
    .tock-panel.left { left: calc(var(--side-width) + 20px); }
}

/* A call has the lower right corner. */
body:has(.call-dock) .tock-button.right {
    bottom: max(calc(var(--tock-bottom) + env(safe-area-inset-bottom)), calc(var(--call-dock-h, 0px) + 36px));
}

@media (max-width: 640px) {
    .tock-button { --tock-edge: 12px; }

    .tock-panel,
    .tock-panel.left,
    .tock-panel.right {
        inset: 0;
        z-index: 80;
        width: 100%;
        height: 100dvh;
        border: 0;
        border-radius: 0;
    }

    header { padding-top: env(safe-area-inset-top); }
}
</style>
