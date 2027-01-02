<script setup>
/**
 * Comes up at the bottom of a page as soon as something on it was changed, and goes again when it is
 * saved or put back. So the button to save is where one is, not at the head of a long page.
 */
defineProps({
    shown: { type: Boolean, default: false },
    // How many things were changed, when it is known.
    count: { type: Number, default: 0 },
    label: { type: String, default: 'Save' },
    busy: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
});
defineEmits(['save', 'discard']);
</script>

<template>
    <div class="save-dock">
        <Transition name="save">
            <div v-if="shown" class="save-bar floats" role="status">
                <span><template v-if="count">{{ count }} {{ count === 1 ? 'change' : 'changes' }}</template><template v-else>Changes</template> not saved</span>
                <Button label="Discard" severity="secondary" size="small" type="button" :disabled="busy" @click="$emit('discard')" />
                <Button :label="label" size="small" type="button" :loading="busy" :disabled="disabled" @click="$emit('save')" />
            </div>
        </Transition>
    </div>
</template>

<style scoped>
.save-dock {
    position: sticky;
    bottom: 12px;
    z-index: 20;
    display: flex;
    justify-content: center;
    height: 0;
    pointer-events: none;
}

.save-bar {
    position: absolute;
    bottom: 0;
    display: flex;
    align-items: center;
    gap: 8px;
    max-width: 100%;
    padding: 8px 8px 8px 16px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
    box-shadow: var(--float);
    font-weight: 500;
    white-space: nowrap;
    pointer-events: auto;
}

.save-bar > span { margin-right: 12px; }

.save-enter-active,
.save-leave-active { transition: opacity var(--motion-base) ease, transform var(--motion-base) var(--curve-out); }
.save-enter-from,
.save-leave-to { opacity: 0; transform: translateY(12px); }
.reduce-motion :is(.save-enter-active, .save-leave-active) { transition: none; }
</style>
