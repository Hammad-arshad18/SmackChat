<script setup>
import MessageAttachments from '@/components/MessageAttachments.vue';
import MessageBody from '@/components/MessageBody.vue';
import PollCard from '@/components/PollCard.vue';
import { ballotOf } from '@/lib/ballot';
import { formatClock, timeAgo } from '@/time';

/** One message of a conversation. It is its own component so that a change to one does not draw all of them again. */
defineProps({
    message: { type: Object, required: true },
    mine: { type: Boolean, default: false },
    stacked: { type: Boolean, default: false },
    focused: { type: Boolean, default: false },
    arriving: { type: Boolean, default: false },
    emojiOnly: { type: Boolean, default: false },
    canPost: { type: Boolean, default: false },
    canDelete: { type: Boolean, default: false },
    /** "Sent", "Seen"… under the message. */
    receipt: { type: String, default: '' },
    /** Whether there are names behind it to open. */
    hasReaders: { type: Boolean, default: false },
});
defineEmits(['react', 'pick-reaction', 'thread', 'copy', 'edit', 'remove', 'readers']);
</script>

<template>
    <article
        :id="`msg-${message.id}`"
        class="msg-row"
        :class="{
            mine,
            stacked,
            focused,
            deleted: message.deleted,
            arriving,
        }"
    >
        <div class="msg-avatar">
            <PersonAvatar
                v-if="!stacked && !mine"
                :person="message.user"
                color="#928875"
            />
        </div>
        <div class="msg-main">
            <div v-if="!stacked" class="msg-meta">
                <strong>{{ mine ? 'You' : message.user?.name || 'Someone' }}</strong>
                <time>{{ formatClock(message.created_at) }}</time>
                <span v-if="message.edited_at" class="edited">edited</span>
            </div>

            <div class="msg-bubble" :class="{ 'is-emoji-only': emojiOnly, 'has-poll': ballotOf(message) }">
                <p v-if="message.deleted" class="deleted-copy">This message was deleted.</p>
                <template v-else>
                    <PollCard v-if="ballotOf(message)" :message="message" :can-post="canPost" />
                    <MessageBody v-else-if="message.document" :node="message.document" />
                    <p v-else-if="message.cipher === 'e2e'" class="locked-copy">Waiting for the conversation key on this device. Sign in again if you just opened a new browser.</p>
                    <MessageAttachments
                        v-if="message.attachments?.length"
                        :items="message.attachments"
                        :mine="mine"
                    />
                </template>

                <div v-if="!message.deleted" class="msg-tools">
                    <Button
                        icon="pi pi-face-smile"
                        text
                        rounded
                        size="small"
                        severity="secondary"
                        aria-label="React"
                        @click="$emit('pick-reaction', $event)"
                    />
                    <Button
                        v-if="!message.system_type && (canPost || message.reply_count)"
                        icon="pi pi-comments"
                        text
                        rounded
                        size="small"
                        severity="secondary"
                        :aria-label="message.reply_count ? `${message.reply_count} replies` : 'Reply in thread'"
                        @click="$emit('thread')"
                    />
                    <Button
                        icon="pi pi-copy"
                        text
                        rounded
                        size="small"
                        severity="secondary"
                        aria-label="Copy message"
                        @click="$emit('copy')"
                    />
                    <Button
                        v-if="canPost && mine && !message.system_type && !message.poll"
                        icon="pi pi-pencil"
                        text
                        rounded
                        size="small"
                        severity="secondary"
                        aria-label="Edit message"
                        @click="$emit('edit')"
                    />
                    <Button
                        v-if="hasReaders && !receipt"
                        icon="pi pi-eye"
                        text
                        rounded
                        size="small"
                        severity="secondary"
                        aria-label="Who has seen this"
                        aria-haspopup="dialog"
                        @click="$emit('readers', $event)"
                    />
                    <Button
                        v-if="canDelete"
                        icon="pi pi-trash"
                        text
                        rounded
                        size="small"
                        severity="danger"
                        aria-label="Delete message"
                        @click="$emit('remove')"
                    />
                </div>
            </div>

            <div v-if="message.reactions?.length || message.reply_count" class="msg-foot">
                <button
                    v-for="reaction in message.reactions"
                    :key="reaction.emoji"
                    type="button"
                    class="reaction"
                    :class="{ mine: reaction.mine }"
                    @click="$emit('react', reaction.emoji)"
                >
                    {{ reaction.emoji }} <span>{{ reaction.count }}</span>
                </button>
                <button
                    v-if="message.reply_count"
                    type="button"
                    class="thread-link"
                    @click="$emit('thread')"
                >
                    <i class="pi pi-comments" />
                    {{ message.reply_count }} {{ message.reply_count === 1 ? 'reply' : 'replies' }}
                    <span v-if="message.last_reply_at">· {{ timeAgo(message.last_reply_at) }}</span>
                </button>
            </div>

            <div v-if="receipt" class="msg-receipt">
                <button v-if="hasReaders" type="button" aria-haspopup="dialog" @click="$emit('readers', $event)">{{ receipt }}</button>
                <span v-else>{{ receipt }}</span>
            </div>
        </div>
    </article>
</template>
