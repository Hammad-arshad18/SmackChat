<script setup>
/**
 * What every message stands in, sent or not: a face, the name and the time, the words, and what
 * hangs under them. The next message of the same person has only its words, and its time when the
 * pointer is on it.
 */
import { formatClock } from '@/time';

defineProps({
    person: { type: Object, default: null },
    at: { type: String, required: true },
    edited: { type: Boolean, default: false },
    // The one before is of the same person.
    stacked: { type: Boolean, default: false },
    emojiOnly: { type: Boolean, default: false },
    deleted: { type: Boolean, default: false },
    // In the narrow column of a thread.
    narrow: { type: Boolean, default: false },
});

/** Beside the words there is room for the figures. AM or PM is in the time above. */
const short = (iso) => formatClock(iso).replace(/\s*[ap]\.?m\.?$/i, '');
</script>

<template>
    <article class="msg-row" :class="{ stacked, deleted, narrow }">
        <div class="msg-face">
            <PersonAvatar v-if="!stacked" :person="person" />
            <time v-else :datetime="at">{{ short(at) }}</time>
        </div>
        <div class="msg-main">
            <header v-if="!stacked" class="msg-meta">
                <strong>{{ person?.name || 'Someone' }}</strong>
                <time :datetime="at">{{ formatClock(at) }}</time>
                <span v-if="edited">edited</span>
            </header>
            <div class="msg-content" :class="{ 'is-emoji-only': emojiOnly }"><slot /></div>
            <slot name="foot" />
        </div>
        <slot name="tools" />
    </article>
</template>

<style scoped>
.msg-row {
    --face: 36px;
    --side-room: var(--edge);
    position: relative;
    isolation: isolate;
    display: flex;
    gap: 13px;
    padding: 8px var(--side-room);
    scroll-margin: 60px 0;
}

.msg-row.narrow {
    --face: 28px;
    --side-room: 18px;
    gap: 10px;
}

.msg-row.stacked { padding-block: 2px; }
/* The last one before somebody else keeps the room under it. */
.msg-row:has(+ .stacked) { padding-bottom: 2px; }
.msg-row.stacked:not(:has(+ .stacked)) { padding-bottom: 8px; }

/* Messages that were not sent are also listed in a dialog, which has its own edges. */
.p-dialog .msg-row { --side-room: 0px; }

@media (hover: hover) {
    .msg-row::before {
        position: absolute;
        inset: 0 calc(var(--side-room) - 12px);
        z-index: -1;
        border-radius: 14px;
        background: var(--hover);
        opacity: 0;
        content: "";
    }

    .msg-row:hover::before { opacity: 1; }
}

.msg-face {
    flex: none;
    width: var(--face);
}

.msg-face :deep(.p-avatar) {
    width: var(--face);
    height: var(--face);
    font-size: var(--type-base);
}

.narrow .msg-face :deep(.p-avatar) { font-size: var(--type-xs); }

.msg-face time {
    display: block;
    color: var(--muted);
    font-size: var(--type-sm);
    line-height: 22px;
    text-align: right;
    white-space: nowrap;
    opacity: 0;
}

.msg-row:is(:hover, :focus-within) .msg-face time { opacity: 1; }

.msg-main {
    flex: 1;
    min-width: 0;
    max-width: 720px;
}

.msg-meta {
    display: flex;
    align-items: baseline;
    gap: 8px;
    min-width: 0;
    margin-bottom: 1px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.msg-meta strong {
    overflow: hidden;
    color: var(--ink);
    font-size: var(--type-md);
    letter-spacing: -0.014em;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.msg-meta time { white-space: nowrap; }

.msg-content {
    font-size: var(--type-md);
    line-height: 1.55;
    overflow-wrap: anywhere;
}

.narrow .msg-content { font-size: var(--type-base); }

/* An emoji on its own is as large as what it says. */
.is-emoji-only :deep(p) {
    font-size: 40px;
    line-height: 1.2;
}

.deleted .msg-content,
.msg-content :deep(.locked-copy) { color: var(--muted); }

.msg-content :deep(p + p) { margin-top: 6px; }

.msg-content > :deep(:is(ul, ol)) {
    margin: 4px 0;
    padding-left: 20px;
}

.msg-content > :deep(blockquote) {
    margin: 6px 0;
    padding-left: 10px;
    border-left: 2px solid var(--line-strong);
    color: var(--muted-strong);
}

.msg-content > :deep(pre) {
    margin: 6px 0;
    padding: 10px 12px;
    overflow: auto;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    font-family: var(--mono);
    font-size: var(--type-sm);
    line-height: 1.55;
}

.msg-content > :deep(p a) { text-underline-offset: 2px; }

:root[data-density="compact"] .msg-row:not(.stacked) { padding-top: 4px; }
:root[data-density="compact"] .msg-row:not(:has(+ .stacked)) { padding-bottom: 4px; }
:root[data-density="compact"] .msg-row.stacked { padding-top: 0; }

@media (max-width: 700px) {
    .msg-row { gap: 10px; }
}
</style>
