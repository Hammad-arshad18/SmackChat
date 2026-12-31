<script setup>
import { ref } from 'vue';
import PostCard from '@/components/feed/PostCard.vue';
import { postTitle } from '@/lib/feed';
import { timeAgo } from '@/time';

/** What was pinned, a line for each, so that the news of the day stays on the screen. A press opens the post under its line. */
defineProps({ posts: { type: Array, required: true } });
const emit = defineEmits(['pick']);
const open = ref(null);
const files = (count) => (count === 1 ? '1 file' : `${count} files`);
</script>

<template>
    <section class="pinned" aria-label="Pinned posts">
        <div v-for="post in posts" :key="post.id" class="one">
            <button type="button" :aria-expanded="open === post.id" @click="open = open === post.id ? null : post.id">
                <i class="pi pi-thumbtack" aria-hidden="true" />
                <strong>{{ postTitle(post) }}</strong>
                <small v-if="open !== post.id">{{ post.author.name }}, {{ timeAgo(post.created_at) }}<template v-if="post.files.length">, {{ files(post.files.length) }}</template></small>
                <i class="pi pi-chevron-down fold" :class="{ open: open === post.id }" aria-hidden="true" />
            </button>
            <PostCard v-if="open === post.id" :post="post" inside @pick="(event, one) => emit('pick', event, one)" />
        </div>
    </section>
</template>

<style scoped>
.pinned {
    overflow: hidden;
    border-radius: var(--radius-lg);
    background: var(--canvas);
    box-shadow: var(--sheet);
}

.one + .one { border-top: 1px solid var(--line-soft); }

button {
    display: grid;
    grid-template-columns: 16px minmax(0, 1fr) auto 16px;
    align-items: center;
    gap: 2px 12px;
    width: 100%;
    padding: 13px 18px;
    border: 0;
    background: none;
    color: var(--text);
    font: inherit;
    text-align: left;
    cursor: pointer;
}

button:hover { background: var(--hover); }
button:focus-visible { outline-offset: -3px; border-radius: var(--radius-lg); }
button > .pi { color: var(--primary); }

strong {
    overflow: hidden;
    color: var(--ink);
    font-weight: 550;
    text-overflow: ellipsis;
    white-space: nowrap;
}

small { color: var(--muted); font-size: var(--type-sm); }

button > .fold {
    grid-column: -2;
    grid-row: 1;
    color: var(--muted);
    transition: transform var(--motion-base) var(--curve-out);
}

.fold.open { transform: rotate(180deg); }

@container post (max-width: 560px) {
    button { grid-template-columns: 16px minmax(0, 1fr) 16px; }
    small { grid-column: 2; grid-row: 2; }
}
</style>
