<script setup>
import { computed, ref } from 'vue';
import ForwardCard from '@/components/chat/ForwardCard.vue';
import MessageFrame from '@/components/chat/MessageFrame.vue';
import MessageReactions from '@/components/chat/MessageReactions.vue';
import MessageTools from '@/components/chat/MessageTools.vue';
import MessageAttachments from '@/components/MessageAttachments.vue';
import MessageBody from '@/components/MessageBody.vue';
import PollCard from '@/components/PollCard.vue';
import { ballotOf } from '@/lib/ballot';
import { forwardOf } from '@/lib/forward';
import { isSideways, pullOf } from '@/lib/pull';
import { timeAgo } from '@/time';

/** One message of a conversation or a thread. It is its own component so that a change to one does not draw all of them again. */
const props = defineProps({
    message: { type: Object, required: true },
    stacked: { type: Boolean, default: false },
    focused: { type: Boolean, default: false },
    arriving: { type: Boolean, default: false },
    emojiOnly: { type: Boolean, default: false },
    canPost: { type: Boolean, default: false },
    /** Its tools were brought with a tap. */
    open: { type: Boolean, default: false },
    /** A reply, in the column of a thread: it has no thread of its own. */
    reply: { type: Boolean, default: false },
    /** "Sent", "Seen"… under the message. */
    receipt: { type: String, default: '' },
    /** Whether there are names behind it to open. */
    hasReaders: { type: Boolean, default: false },
});
const emit = defineEmits(['react', 'pick-reaction', 'thread', 'more', 'readers', 'tap']);

const forward = computed(() => (props.message.deleted ? null : forwardOf(props.message.document)));
const QUICK = ['👍', '❤️', '🎉'];
const opensThread = computed(() => !props.reply && !props.message.system_type && (props.canPost || Boolean(props.message.reply_count)));

// A finger that pulls a message to the right answers it, as phones have taught everyone.
const PULLED = 46;
const pulled = ref(0);
let start = null;
let pulling = false;

function touchStart(event) {
    if (!opensThread.value || props.message.deleted || event.touches.length !== 1) return;
    start = { x: event.touches[0].clientX, y: event.touches[0].clientY };
}

function touchMove(event) {
    if (!start) return;
    const x = event.touches[0].clientX - start.x;
    const y = event.touches[0].clientY - start.y;
    if (!pulling) {
        if (Math.abs(y) > 12) start = null;
        if (!start || x < 0 || !isSideways(x, y)) return;
        pulling = true;
    }
    pulled.value = Math.max(0, pullOf(x, 92));
}

function touchEnd() {
    if (pulling && pulled.value >= PULLED) emit('thread');
    start = null;
    pulling = false;
    pulled.value = 0;
}

/** On a touch screen there is nothing to point with: a tap on the message itself brings its tools. */
function tapped(event) {
    if (!window.matchMedia('(hover: none)').matches || event.target.closest('a, button, input, video, .msg-attachments, .tools')) return;
    emit('tap');
}
</script>

<template>
    <MessageFrame
        :id="`msg-${message.id}`"
        :person="message.user"
        :at="message.created_at"
        :edited="Boolean(message.edited_at)"
        :stacked="stacked"
        :emoji-only="emojiOnly"
        :deleted="Boolean(message.deleted)"
        :narrow="reply"
        :class="{ focused, arriving, 'tools-out': open, pulling: pulled > 0, ready: pulled >= PULLED }"
        :style="pulled ? { '--pulled': `${pulled}px` } : undefined"
        @click="tapped"
        @touchstart.passive="touchStart"
        @touchmove.passive="touchMove"
        @touchend.passive="touchEnd"
        @touchcancel.passive="touchEnd"
    >
        <p v-if="message.deleted">This {{ reply ? 'reply' : 'message' }} was deleted.</p>
        <template v-else>
            <PollCard v-if="ballotOf(message)" :message="message" :can-post="canPost" />
            <ForwardCard v-else-if="forward" :forward="forward" :attachments="message.attachments || []" />
            <MessageBody v-else-if="message.document" :node="message.document" />
            <p v-else-if="message.cipher === 'e2e'" class="locked-copy">Waiting for the conversation key on this device. Sign in again if you just opened a new browser.</p>
            <MessageAttachments v-if="!forward && message.attachments?.length" :items="message.attachments" />
        </template>

        <template #foot>
            <div v-if="message.reactions?.length || (message.reply_count && !reply)" class="msg-foot">
                <MessageReactions :reactions="message.reactions || []" @react="$emit('react', $event)" />
                <button v-if="message.reply_count && !reply" type="button" class="thread-link" v-tooltip.top="message.last_reply_at ? `Last reply ${timeAgo(message.last_reply_at)}` : undefined" @click="$emit('thread')">{{ message.reply_count }} {{ message.reply_count === 1 ? 'reply' : 'replies' }}</button>
            </div>
            <div v-if="receipt" class="msg-receipt">
                <button v-if="hasReaders" type="button" aria-haspopup="dialog" @click="$emit('readers', $event)">{{ receipt }}</button>
                <span v-else>{{ receipt }}</span>
            </div>
        </template>

        <template #tools>
            <span v-if="pulled" class="pull-mark" aria-hidden="true"><i class="pi pi-reply" /></span>
            <MessageTools
                v-if="!message.deleted"
                :quick="QUICK"
                :can-reply="opensThread"
                :replies="message.reply_count || 0"
                :shown="open"
                @react="$emit('react', $event)"
                @pick="$emit('pick-reaction', $event)"
                @reply="$emit('thread')"
                @more="$emit('more', $event)"
            />
        </template>
    </MessageFrame>
</template>

<style scoped>
.msg-row { transition: transform var(--motion-base) var(--curve-out), background var(--motion-fast) ease; }
.msg-row.tools-out { background: var(--hover); }

/* Where a search or a link led. */
.msg-row.focused { background: var(--primary-soft); }

.msg-row.pulling {
    transform: translateX(var(--pulled));
    transition: none;
}

.pull-mark {
    position: absolute;
    top: 50%;
    left: -42px;
    display: grid;
    place-items: center;
    width: 32px;
    height: 32px;
    margin-top: -16px;
    border-radius: 50%;
    background: var(--surface-3);
    color: var(--muted);
}

.ready .pull-mark {
    background: var(--primary);
    color: var(--on-primary);
}

.arriving { animation: arrive var(--motion-base) var(--curve-out) backwards; }

@keyframes arrive {
    from { opacity: 0; transform: translateY(8px); }
}

.msg-foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    margin: 8px 0 4px;
}

.thread-link {
    height: 26px;
    padding: 0 8px;
    border: 0;
    border-radius: var(--radius-sm);
    background: transparent;
    color: var(--primary);
    font-weight: 500;
    cursor: pointer;
}

.thread-link:first-child { margin-left: -8px; }
.thread-link:hover { background: var(--hover-strong); }

.msg-receipt {
    margin-top: 2px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.msg-receipt button {
    padding: 0;
    border: 0;
    background: transparent;
    color: inherit;
    cursor: pointer;
}

.msg-receipt button:hover { color: var(--ink); }

@media (pointer: coarse) {
    .thread-link { height: 34px; }
    .msg-receipt button { min-height: 32px; }
}

.reduce-motion .arriving { animation: none; }
@media (prefers-reduced-motion: reduce) { .arriving { animation: none; } }
</style>
