<script setup>
/** Where files are chosen or dropped, a photo from the camera too. Once there are some it is a line above them, to add more. */
import { ref } from 'vue';

defineProps({
    // What the chooser offers, and what it is called for a screen reader.
    accept: { type: String, required: true },
    name: { type: String, required: true },
    label: { type: String, required: true },
    hint: { type: String, default: '' },
    icon: { type: String, default: 'pi pi-upload' },
    small: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
});
const emit = defineEmits(['files']);
const input = ref(null);
const over = ref(false);

function pick(event) {
    const files = [...(event.target.files || [])];
    event.target.value = '';
    emit('files', files);
}

function drop(event) {
    over.value = false;
    emit('files', [...(event.dataTransfer?.files || [])]);
}
</script>

<template>
    <input ref="input" type="file" multiple :accept="accept" :aria-label="name" hidden @change="pick">
    <button type="button" class="drop" :class="{ over, small }" :disabled="disabled" @click="input?.click()" @dragover.prevent="over = true" @dragleave="over = false" @drop.prevent="drop">
        <i :class="small ? 'pi pi-plus' : icon" aria-hidden="true" />
        <span><strong>{{ label }}</strong><small v-if="hint && !small">{{ hint }}</small></span>
    </button>
</template>

<style scoped>
.drop {
    display: grid;
    justify-items: center;
    gap: 8px;
    width: 100%;
    padding: 26px 16px;
    border: 1px dashed var(--line-field);
    border-radius: var(--radius-md);
    background: var(--surface-2);
    color: var(--text);
    font: inherit;
    text-align: center;
    cursor: pointer;
    transition: border-color var(--motion-fast) ease, background var(--motion-fast) ease;
}

.drop:is(:hover, .over):not(:disabled) {
    border-color: var(--primary);
    background: var(--primary-soft);
}

.drop:disabled { opacity: 0.55; cursor: default; }
.drop .pi { color: var(--muted); font-size: 20px; }
.drop span { display: grid; gap: 1px; }
.drop strong { font-weight: 500; }
.drop small { color: var(--muted); }

.drop.small {
    display: flex;
    align-items: center;
    justify-content: center;
    min-height: 38px;
    padding: 6px 16px;
}

.drop.small .pi { font-size: 14px; }
</style>
