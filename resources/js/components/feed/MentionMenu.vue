<script setup>
/**
 * The people that "@" can mean, under the words that ask for them, or above when the bottom of the
 * screen is too near. It is drawn on the page itself: a dialog or a card would cut it off.
 */
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    people: { type: Array, required: true },
    /** Which of them the arrow keys are on. */
    active: { type: Number, default: 0 },
    /** Where it belongs on the screen: a function that gives the rectangle it stands under. */
    at: { type: Function, required: true },
    /** What the ids of the list and its rows begin with, for the field that controls it. */
    name: { type: String, required: true },
});
const emit = defineEmits(['choose']);

const ROOM = 270;
const WIDTH = 288;
const spot = ref(null);

function place() {
    const box = props.at();
    if (!box) return;
    const below = window.innerHeight - box.bottom >= ROOM || box.top < ROOM;
    spot.value = {
        left: `${Math.max(8, Math.min(box.left, window.innerWidth - WIDTH - 8))}px`,
        width: `${Math.min(WIDTH, window.innerWidth - 16)}px`,
        ...(below ? { top: `${box.bottom + 4}px` } : { bottom: `${window.innerHeight - box.top + 4}px` }),
    };
}
watch(() => props.people, place);
onMounted(() => {
    place();
    ['scroll', 'resize'].forEach((name) => window.addEventListener(name, place, true));
});
onBeforeUnmount(() => ['scroll', 'resize'].forEach((name) => window.removeEventListener(name, place, true)));
</script>

<template>
    <Teleport to="body">
        <div v-if="spot" :id="`${name}-people`" class="people floats" :style="spot" role="listbox" aria-label="People to mention">
            <button
                v-for="(person, index) in people"
                :id="`${name}-person-${person.id}`"
                :key="person.id"
                type="button"
                role="option"
                :aria-selected="index === active"
                :class="{ active: index === active }"
                @mousedown.prevent="emit('choose', index)"
            >
                <PersonAvatar :person="person" />
                <span class="two-lines"><strong>{{ person.name }}</strong><small>{{ person.title || 'Teammate' }}</small></span>
            </button>
        </div>
    </Teleport>
</template>

<style scoped>
.people {
    position: fixed;
    /* Above a dialog, where a scheduled post is edited. */
    z-index: 1300;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    padding: 4px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
    box-shadow: var(--float);
}

button {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
    padding: 5px 8px;
    border: 0;
    border-radius: var(--radius-sm);
    background: none;
    color: var(--text);
    text-align: left;
    cursor: pointer;
}

button:hover,
button.active { background: var(--hover-strong); }
</style>
