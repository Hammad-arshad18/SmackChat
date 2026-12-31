<script setup>
/** What waits for this person: the conversations with something unread, and a way to what waits to be decided. */
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import { timeAgo } from '@/time';

defineProps({
    unread: { type: Number, required: true },
    channels: { type: Array, required: true },
    waiting: { type: Number, default: 0 },
});

defineEmits(['open', 'read']);

function icon(channel) {
    if (channel.type === 'dm') return 'pi pi-user';
    return channel.type === 'private' ? 'pi pi-lock' : 'pi pi-hashtag';
}
</script>

<template>
    <section>
        <header class="card-head">
            <div>
                <p class="card-kicker">Needs you</p>
                <h2>{{ unread ? `${unread} unread message${unread === 1 ? '' : 's'}` : 'Inbox zero' }}</h2>
            </div>
            <Button v-if="unread" label="Mark all read" link size="small" @click="$emit('read')" />
        </header>

        <ApprovalsHint :count="waiting" class="inbox-hint" />

        <ul v-if="channels.length" class="inbox-list">
            <li v-for="channel in channels.slice(0, 4)" :key="channel.id">
                <button type="button" class="inbox-row" @click="$emit('open', channel.slug)">
                    <span class="conv-icon" :class="`type-${channel.type}`"><i :class="icon(channel)" aria-hidden="true" /></span>
                    <span class="inbox-copy">
                        <span>
                            <strong>{{ channel.label }}</strong>
                            <time>{{ timeAgo(channel.last_at) }}</time>
                        </span>
                        <small>{{ channel.excerpt || 'New messages' }}</small>
                    </span>
                    <span class="unread-count">{{ channel.unread }}</span>
                </button>
            </li>
        </ul>
        <UiEmpty v-else icon="pi pi-check-circle">Everything is read. Start a conversation or check in on a teammate.</UiEmpty>
    </section>
</template>

<style scoped>
.inbox-hint {
    margin-bottom: 10px;
}

.inbox-list {
    display: grid;
    gap: 2px;
    margin: 0 -8px;
    padding: 0;
    list-style: none;
}

.inbox-row {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    padding: 8px;
    border: 0;
    border-radius: 12px;
    background: transparent;
    color: var(--text);
    text-align: left;
    cursor: pointer;
    transition: background 0.16s ease;
}

.inbox-row:hover,
.inbox-row:focus-visible {
    background: color-mix(in srgb, var(--primary) 6%, var(--surface));
}

.inbox-copy {
    display: grid;
    flex: 1;
    gap: 1px;
    min-width: 0;
}

.inbox-copy > span {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px;
}

.inbox-copy strong {
    overflow: hidden;
    color: var(--ink);
    font-size: 0.84rem;
    font-weight: 650;
    white-space: nowrap;
    text-overflow: ellipsis;
}

.inbox-copy time {
    flex: none;
    color: var(--muted);
    font-size: 0.7rem;
}

.inbox-copy small {
    overflow: hidden;
    color: var(--muted);
    font-size: 0.76rem;
    white-space: nowrap;
    text-overflow: ellipsis;
}
</style>
