<script setup>
/**
 * One setting: its name and what it does, with the control at the right. `for` is the id of a field,
 * `labelId` names a control that is a group. A `wide` control is a field or a list: on a phone it goes
 * under the words, where a switch stays beside them.
 */
defineProps({
    label: { type: String, required: true },
    help: { type: String, default: '' },
    for: { type: String, default: undefined },
    labelId: { type: String, default: undefined },
    helpId: { type: String, default: undefined },
    wide: { type: Boolean, default: false },
    stacked: { type: Boolean, default: false },
});
</script>

<template>
    <div class="setting" :class="{ stacked, 'has-wide': wide }">
        <div class="setting-copy">
            <label v-if="$props.for" :id="labelId" :for="$props.for">{{ label }}</label>
            <strong v-else :id="labelId">{{ label }}</strong>
            <small v-if="help || $slots.help" :id="helpId"><slot name="help">{{ help }}</slot></small>
        </div>
        <slot v-if="stacked" />
        <div v-else-if="$slots.default" class="setting-control" :class="{ wide }"><slot /></div>
    </div>
</template>

<style scoped>
.setting-control > :deep(.state:not(:last-child)) { margin-right: 6px; }
.setting-control.wide { flex: 0 0 280px; }
.setting-control.wide > :deep(*) { flex: 1; min-width: 0; }
.setting-control.wide > :deep(.p-button) { flex: none; }

@container settings (max-width: 520px) {
    .setting.has-wide {
        display: grid;
        justify-content: stretch;
        gap: 8px;
    }

    /* Buttons and a row of choices go under the words when they do not fit beside them. */
    .setting:not(.has-wide, .stacked, :has(.p-toggleswitch)) { flex-wrap: wrap; }
    .setting:not(.has-wide, .stacked, :has(.p-toggleswitch)) > .setting-copy { flex-basis: 12rem; }
    .setting-control { max-width: 100%; }
}
</style>
