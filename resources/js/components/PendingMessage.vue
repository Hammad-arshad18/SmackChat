<script setup>
import { computed } from 'vue';
import ForwardCard from '@/components/chat/ForwardCard.vue';
import MessageFrame from '@/components/chat/MessageFrame.vue';
import UiRing from '@/components/ui/UiRing.vue';
import MessageAttachments from '@/components/MessageAttachments.vue';
import MessageBody from '@/components/MessageBody.vue';
import PollCard from '@/components/PollCard.vue';
import { unsentPoll } from '@/lib/ballot';
import { forwardOf } from '@/lib/forward';
import { useAuthStore } from '@/stores/auth';

/** A message the server does not have yet. It stands where it will be once it is sent. */
const props = defineProps({
    item: { type: Object, required: true },
    stacked: { type: Boolean, default: false },
    narrow: { type: Boolean, default: false },
    emojiOnly: { type: Boolean, default: false },
});
defineEmits(['retry', 'discard']);
const auth = useAuthStore();

const forward = computed(() => forwardOf(props.item.document));
const poll = computed(() => (props.item.poll ? { channel_id: props.item.channelId, document: props.item.document, poll: unsentPoll(props.item.poll) } : null));
</script>

<template>
    <MessageFrame class="pending" :class="{ failed: item.error }" :person="auth.user" :at="item.createdAt" :stacked="stacked" :narrow="narrow" :emoji-only="emojiOnly">
        <PollCard v-if="poll" :message="poll" preview />
        <ForwardCard v-else-if="forward" :forward="forward" :attachments="item.attachments" />
        <MessageBody v-else :node="item.document" />
        <MessageAttachments v-if="!forward && item.attachments.length" :items="item.attachments" />

        <template #foot>
            <div class="send-state" role="status">
                <template v-if="item.error">
                    <i class="pi pi-exclamation-circle" aria-hidden="true" />
                    <span>Not sent. {{ item.error }}</span>
                    <button type="button" class="text-link" @click="$emit('retry')">Retry</button>
                    <button type="button" class="text-link" @click="$emit('discard')">Delete</button>
                </template>
                <template v-else-if="item.sending">
                    <UiRing :size="14" />
                    <span>Sending</span>
                </template>
                <template v-else>
                    <i class="pi pi-clock" aria-hidden="true" />
                    <span>Waiting to send</span>
                    <button type="button" class="text-link" @click="$emit('discard')">Cancel</button>
                </template>
            </div>
        </template>
    </MessageFrame>
</template>

<style scoped>
.pending { animation: written var(--motion-base) var(--curve-out) backwards; }
.pending:not(.failed) :deep(.msg-content) { opacity: 0.65; }

@keyframes written {
    from { opacity: 0; transform: translateY(8px); }
}

.send-state {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 2px 8px;
    margin-top: 3px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.send-state > .pi { font-size: 14px; }
.failed .send-state { color: var(--danger-ink); }

@media (pointer: coarse) {
    .send-state button { min-height: 36px; padding: 0 6px; }
}

.reduce-motion .pending { animation: none; }
@media (prefers-reduced-motion: reduce) { .pending { animation: none; } }
</style>
