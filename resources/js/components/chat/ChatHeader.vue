<script setup>
/**
 * The row under the top bar, which has the name of the conversation already: who is in it, and what
 * can be done with it. What is not needed often is in the menu at the end, by its name.
 */
import { computed, ref } from 'vue';
import UiFaces from '@/components/ui/UiFaces.vue';

const props = defineProps({
    channel: { type: Object, default: null },
    people: { type: Array, default: () => [] },
    call: { type: Object, default: null },
    canCall: { type: Boolean, default: false },
    callNoun: { type: String, default: 'call' },
    ai: { type: Boolean, default: false },
    aiNote: { type: String, default: '' },
    summing: { type: Boolean, default: false },
    threadOpen: { type: Boolean, default: false },
    // There is a thread to show: the one that was open, or the newest.
    hasThread: { type: Boolean, default: false },
});
const emit = defineEmits(['call', 'summarize', 'search', 'details', 'thread']);

const isDm = computed(() => props.channel?.type === 'dm');
// Whoever is here first, so the faces say who would read it now.
const faces = computed(() => [...props.people].sort((a, b) => Number(Boolean(b.online)) - Number(Boolean(a.online))).slice(0, 4));
const online = computed(() => props.people.filter((person) => person.online).length);
const threadLabel = computed(() => (props.threadOpen ? 'Hide the thread' : 'Show the thread'));

const menu = ref(null);
const items = computed(() => [
    { label: 'Details and files', icon: 'pi pi-file', command: () => emit('details') },
    { label: threadLabel.value, icon: 'pi pi-side-panel', disabled: !props.hasThread, command: () => emit('thread') },
    ...(props.ai ? [
        { separator: true },
        { label: 'Summarize what is new', icon: 'pi pi-sparkles', disabled: props.summing, command: () => emit('summarize') },
        { label: props.aiNote || 'Made on this device', disabled: true },
    ] : []),
]);
</script>

<template>
    <div class="chat-head">
        <button type="button" class="in-it" aria-label="Conversation details" @click="$emit('details')">
            <template v-if="isDm">
                <span class="presence-avatar" :class="{ online: channel.people?.[0]?.online }"><PersonAvatar :person="channel.people?.[0]" :name="channel.label" /></span>
                <span class="words">Only the two of you can read this conversation</span>
            </template>
            <span v-else-if="people.length" class="in-it-all" v-tooltip.bottom="`${online} of ${people.length} online`">
                <UiFaces :people="faces" />
                <span class="words">{{ people.length }} {{ people.length === 1 ? 'member' : 'members' }}<span v-if="channel?.topic || channel?.description" class="about">, {{ channel.topic || channel.description }}</span></span>
            </span>
        </button>

        <Button v-if="call" severity="secondary" size="small" class="live-call" @click="$emit('call', call.kind || 'audio')">
            <span class="live-dot pulsing" aria-hidden="true" />{{ isDm ? 'Call' : 'Huddle' }}, {{ call.participants.length }} in. Join
        </Button>
        <template v-else-if="canCall">
            <button type="button" class="icon-btn" :aria-label="`Start an audio ${callNoun}`" v-tooltip.bottom="`Start an audio ${callNoun}`" @click="$emit('call', 'audio')"><i class="pi pi-phone" aria-hidden="true" /></button>
            <button type="button" class="icon-btn" :aria-label="`Start a video ${callNoun}`" v-tooltip.bottom="`Start a video ${callNoun}`" @click="$emit('call', 'video')"><i class="pi pi-video" aria-hidden="true" /></button>
        </template>
        <button type="button" class="icon-btn" aria-label="Search this conversation" v-tooltip.bottom="'Search this conversation'" @click="$emit('search')"><i class="pi pi-search" aria-hidden="true" /></button>
        <button type="button" class="icon-btn roomy" aria-label="Details and files" v-tooltip.bottom="'Details and files'" @click="$emit('details')"><i class="pi pi-file" aria-hidden="true" /></button>
        <button type="button" class="icon-btn roomy" :aria-label="threadLabel" :aria-pressed="threadOpen" :disabled="!hasThread" v-tooltip.bottom="threadLabel" @click="$emit('thread')"><i class="pi pi-side-panel" aria-hidden="true" /></button>
        <button type="button" class="icon-btn" aria-label="More" aria-haspopup="menu" :aria-busy="summing || undefined" v-tooltip.bottom="'More'" @click="menu.toggle($event)"><i :class="summing ? 'pi pi-spin pi-spinner' : 'pi pi-ellipsis-h'" aria-hidden="true" /></button>
        <Menu ref="menu" :model="items" popup />
    </div>
</template>

<style scoped>
.chat-head {
    display: flex;
    flex: none;
    align-items: center;
    gap: 4px;
    min-width: 0;
    height: 52px;
    padding: 0 16px 0 calc(var(--edge) - 6px);
    border-bottom: 1px solid var(--line-soft);
}

.in-it {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    height: 32px;
    margin-right: auto;
    padding: 0 8px 0 6px;
    border: 0;
    border-radius: var(--radius-sm);
    background: transparent;
    color: var(--muted);
    cursor: pointer;
}

.in-it:hover { color: var(--ink); }

.in-it-all {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
}

.words {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.in-it .presence-avatar :deep(.p-avatar) {
    width: 22px;
    height: 22px;
    font-size: 9px;
}

.live-call { gap: 8px; }
.icon-btn:disabled { opacity: 0.4; cursor: default; }

/* The top bar says what the channel is about where it has the room. */
@media (min-width: 861px) {
    .about { display: none; }
}

@media (max-width: 700px) {
    .chat-head { gap: 0; padding-right: 6px; }
    .roomy { display: none; }
}
</style>
