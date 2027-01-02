<script setup>
/** Every emoji by its group, with a field to find one. For a reaction the usual ones stand first. */
import { computed, ref } from 'vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import { emojiCategories, quickReactions } from '@/lib/emojis';

defineProps({
    forReactions: { type: Boolean, default: false },
});

const emit = defineEmits(['select']);

const activeCategory = ref('all');
const query = ref('');

const filteredCategories = computed(() => {
    const q = query.value.trim().toLowerCase();
    if (!q) {
        if (activeCategory.value === 'all') return emojiCategories;
        return emojiCategories.filter((cat) => cat.id === activeCategory.value);
    }
    return emojiCategories
        .map((cat) => ({
            ...cat,
            emojis: cat.emojis.filter((emoji) => emoji.includes(q) || cat.label.toLowerCase().includes(q)),
        }))
        .filter((cat) => cat.emojis.length > 0);
});

function selectEmoji(emoji) {
    emit('select', emoji);
}
</script>

<template>
    <div class="emoji-picker">
        <div v-if="forReactions" class="grid usual">
            <button v-for="emoji in quickReactions" :key="emoji" type="button" @click="selectEmoji(emoji)">{{ emoji }}</button>
        </div>
        <UiSearch v-model="query" placeholder="Search emoji" />
        <div class="groups">
            <button type="button" :aria-pressed="activeCategory === 'all'" @click="activeCategory = 'all'">All</button>
            <button v-for="cat in emojiCategories" :key="cat.id" type="button" :aria-pressed="activeCategory === cat.id" @click="activeCategory = cat.id">{{ cat.label }}</button>
        </div>

        <div class="list">
            <section v-for="cat in filteredCategories" :key="cat.id">
                <h3>{{ cat.label }}</h3>
                <div class="grid">
                    <button v-for="emoji in cat.emojis" :key="emoji" type="button" @click="selectEmoji(emoji)">{{ emoji }}</button>
                </div>
            </section>
            <p v-if="!filteredCategories.length" class="fine">No emoji matches.</p>
        </div>
    </div>
</template>

<style scoped>
.emoji-picker {
    display: flex;
    flex-direction: column;
    gap: 8px;
    width: 19rem;
    max-width: calc(100vw - 48px);
}

.emoji-picker > .find { flex: none; }

.grid {
    display: grid;
    grid-template-columns: repeat(8, minmax(0, 1fr));
}

.grid button {
    display: grid;
    place-items: center;
    height: 34px;
    padding: 0;
    border: 0;
    border-radius: var(--radius-sm);
    background: transparent;
    font-size: var(--type-xl);
    line-height: 1;
    cursor: pointer;
}

.grid button:hover { background: var(--hover-strong); }

.usual {
    padding-bottom: 8px;
    border-bottom: 1px solid var(--line);
}

.groups {
    display: flex;
    flex: none;
    gap: 2px;
    overflow-x: auto;
    scrollbar-width: none;
}

.groups button {
    flex: none;
    height: 26px;
    padding: 0 8px;
    border: 0;
    border-radius: var(--radius-xs);
    background: transparent;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
    cursor: pointer;
}

.groups button:hover { color: var(--ink); }

.groups button[aria-pressed="true"] {
    background: var(--surface-3);
    color: var(--ink);
}

.list {
    position: relative;
    display: grid;
    gap: 10px;
    max-height: 14rem;
    overflow-y: auto;
}

.list h3 {
    padding: 2px 0;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
}

@media (pointer: coarse) {
    .grid { grid-template-columns: repeat(7, minmax(0, 1fr)); }
    .grid button { height: 40px; }
    .groups button { height: 36px; }
}
</style>
