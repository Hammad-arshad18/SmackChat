<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { insertMention, mentionQuery } from '@/lib/feed';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

/** Plain text that can name people of the company with "@". What it names is kept beside the text, by id. */
const props = defineProps({
    modelValue: { type: String, default: '' },
    /** The people picked so far: `{ id, name }`. Whoever sends keeps the ones still in the text. */
    mentions: { type: Array, default: () => [] },
    inputId: { type: String, required: true },
    label: { type: String, required: true },
    placeholder: { type: String, default: '' },
    rows: { type: Number, default: 2 },
    maxlength: { type: Number, default: 3000 },
    /** Enter sends and Shift+Enter makes a line, as in chat. */
    enterSends: { type: Boolean, default: false },
});
const emit = defineEmits(['update:modelValue', 'update:mentions', 'send']);

const office = useOfficeStore();
const auth = useAuthStore();
const field = ref(null);
const asking = ref(null);
const active = ref(0);
const input = () => field.value?.$el;

const offered = computed(() => {
    if (!asking.value) return [];
    const words = asking.value.query.toLowerCase();

    return office.members
        .filter((person) => person.id !== auth.user?.id && person.name.toLowerCase().includes(words))
        .sort((a, b) => Number(b.name.toLowerCase().startsWith(words)) - Number(a.name.toLowerCase().startsWith(words)))
        .slice(0, 6);
});

/**
 * Where the list goes on the screen. It is drawn outside the post, whose rounded corners cut off everything
 * that reaches past them: under the field, or above it when the bottom of the screen is too near.
 */
const spot = ref(null);
const ROOM = 270;
function place() {
    const box = input()?.getBoundingClientRect();
    if (!box) return;
    const below = window.innerHeight - box.bottom >= ROOM || box.top < ROOM;
    spot.value = {
        left: `${Math.max(8, Math.min(box.left, window.innerWidth - 328))}px`,
        width: `${Math.min(box.width, 320, window.innerWidth - 16)}px`,
        ...(below ? { top: `${box.bottom + 4}px` } : { bottom: `${window.innerHeight - box.top + 4}px` }),
    };
}
const follow = (on) => ['scroll', 'resize'].forEach((name) => window[on ? 'addEventListener' : 'removeEventListener'](name, place, true));
watch(() => offered.value.length > 0, (open) => {
    follow(open);
    if (open) place();
});
onBeforeUnmount(() => follow(false));

function look() {
    const element = input();
    asking.value = element ? mentionQuery(element.value, element.selectionStart) : null;
    active.value = 0;
}
function typed(value) {
    emit('update:modelValue', value);
    nextTick(look);
}
async function choose(person) {
    const element = input();
    const next = insertMention(props.modelValue, element.selectionStart, asking.value.from, person.name);
    emit('update:modelValue', next.text);
    emit('update:mentions', [...props.mentions, { id: person.id, name: person.name }]);
    asking.value = null;
    await nextTick();
    element.focus();
    element.setSelectionRange(next.caret, next.caret);
}
function onKey(event) {
    if (offered.value.length) {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            active.value = (active.value + (event.key === 'ArrowDown' ? 1 : -1) + offered.value.length) % offered.value.length;

            return;
        }
        if (event.key === 'Enter' || event.key === 'Tab') {
            event.preventDefault();
            choose(offered.value[active.value]);

            return;
        }
        if (event.key === 'Escape') {
            event.stopPropagation();
            asking.value = null;

            return;
        }
    }
    if (props.enterSends && event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        emit('send');
    }
}

defineExpose({ focus: () => input()?.focus() });
</script>

<template>
    <div class="feed-field">
        <Textarea
            :id="inputId"
            ref="field"
            :model-value="modelValue"
            :rows="rows"
            :maxlength="maxlength"
            :placeholder="placeholder"
            :aria-label="label"
            auto-resize
            fluid
            role="combobox"
            aria-autocomplete="list"
            :aria-expanded="offered.length > 0"
            :aria-controls="`${inputId}-people`"
            :aria-activedescendant="offered.length ? `${inputId}-person-${offered[active].id}` : undefined"
            @update:model-value="typed"
            @keydown="onKey"
            @click="look"
            @blur="asking = null"
        />
        <Teleport to="body">
            <div v-if="offered.length && spot" :id="`${inputId}-people`" class="mention-menu feed-mention-menu" :style="spot" role="listbox" aria-label="People to mention">
                <button
                    v-for="(person, index) in offered"
                    :id="`${inputId}-person-${person.id}`"
                    :key="person.id"
                    type="button"
                    role="option"
                    :aria-selected="index === active"
                    :class="{ active: index === active }"
                    @mousedown.prevent="choose(person)"
                >
                    <PersonAvatar :person="person" />
                    <span>{{ person.name }}</span>
                    <small>{{ person.title || 'Teammate' }}</small>
                </button>
            </div>
        </Teleport>
    </div>
</template>
