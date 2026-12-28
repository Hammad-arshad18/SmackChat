<script setup>
import { computed } from 'vue';
import MessageAttachments from '@/components/MessageAttachments.vue';
import MessageBody from '@/components/MessageBody.vue';
import PollCard from '@/components/PollCard.vue';
import { unsentPoll } from '@/lib/ballot';
import { formatClock } from '@/time';

/** A message the server does not have yet. It stands where it will be once it is sent. */
const props = defineProps({
    item: { type: Object, required: true },
    stacked: { type: Boolean, default: false },
    emojiOnly: { type: Boolean, default: false },
});
defineEmits(['retry', 'discard']);

const poll = computed(() => (props.item.poll ? { channel_id: props.item.channelId, document: props.item.document, poll: unsentPoll(props.item.poll) } : null));
</script>

<template>
    <article class="msg-row mine pending" :class="{ stacked, failed: item.error }">
        <div class="msg-avatar" />
        <div class="msg-main">
            <div v-if="!stacked" class="msg-meta">
                <strong>You</strong>
                <time>{{ formatClock(item.createdAt) }}</time>
            </div>
            <div class="msg-bubble" :class="{ 'is-emoji-only': emojiOnly, 'has-poll': poll }">
                <PollCard v-if="poll" :message="poll" preview />
                <MessageBody v-else :node="item.document" />
                <MessageAttachments v-if="item.attachments.length" :items="item.attachments" mine />
            </div>
            <div class="send-state" role="status">
                <template v-if="item.error">
                    <i class="pi pi-exclamation-circle" />
                    <span>Not sent. {{ item.error }}</span>
                    <Button label="Retry" link size="small" @click="$emit('retry')" />
                    <Button label="Delete" link size="small" @click="$emit('discard')" />
                </template>
                <template v-else-if="item.sending">
                    <i class="pi pi-clock" />
                    <span>Sending…</span>
                </template>
                <template v-else>
                    <i class="pi pi-clock" />
                    <span>Waiting to send</span>
                    <Button label="Cancel" link size="small" @click="$emit('discard')" />
                </template>
            </div>
        </div>
    </article>
</template>
