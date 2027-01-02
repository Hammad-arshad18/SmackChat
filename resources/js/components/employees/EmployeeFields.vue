<script setup>
/**
 * What is known of someone, a card for each part of it. What the viewer may change is a field, the rest is
 * read. The page saves; a field that a document filled in and nobody saved yet says so.
 */
import UiPanel from '@/components/ui/UiPanel.vue';
import UiState from '@/components/ui/UiState.vue';
import { EMPLOYEE_SECTIONS, expiryOf, partOf, shownValue } from '@/lib/employees';

const props = defineProps({
    employee: { type: Object, required: true },
    // { value, label } of whoever can be their manager.
    managers: { type: Array, required: true },
    editable: { type: Function, required: true },
    // On their own page, what a person cannot change has a lock.
    mine: { type: Boolean, default: false },
    filled: { type: Set, required: true },
    canScan: { type: Boolean, default: false },
});
defineEmits(['save', 'scan']);
const form = defineModel('form', { type: Object, required: true });
const locked = (field) => props.mine && !props.editable(field);
const expiry = (field) => (field.expires ? expiryOf(props.employee[field.key]) : null);
</script>

<template>
    <form class="fields" @submit.prevent="$emit('save')">
        <UiPanel v-for="section in EMPLOYEE_SECTIONS" :id="partOf(section.title)" :key="section.title" :title="section.title" :class="section.layout">
            <template v-if="canScan && section.scans" #actions><Button label="Fill in from a document" type="button" size="small" severity="secondary" v-tooltip.top="'A photo of a passport, ID or visa. It is read on this device.'" @click="$emit('scan')" /></template>
            <div class="grid">
                <div v-for="field in section.fields" :key="field.key" class="field" :class="{ wide: field.type === 'long', double: field.double, filled: filled.has(field.key) }">
                    <span class="name">
                        <component :is="editable(field) ? 'label' : 'span'" :for="editable(field) ? `employee-${field.key}` : undefined">{{ field.label }}</component>
                        <i v-if="locked(field)" class="pi pi-lock" role="img" aria-label="Locked" v-tooltip.top="'Only the people who look after employee details can change this'" />
                        <span v-if="filled.has(field.key)" class="from">From document</span>
                        <UiState v-else-if="expiry(field)" :tone="expiry(field).severity" class="soon">{{ expiry(field).label }}</UiState>
                    </span>
                    <span v-if="!editable(field)" class="value" :class="{ none: !shownValue(field, employee[field.key], managers) }">{{ shownValue(field, employee[field.key], managers) || 'Not set' }}</span>
                    <Select
                        v-else-if="field.options || field.type === 'person'"
                        v-model="form[field.key]"
                        :label-id="`employee-${field.key}`"
                        :aria-label="field.label"
                        :options="field.options || managers"
                        option-label="label"
                        option-value="value"
                        :filter="field.type === 'person'"
                        show-clear
                        placeholder="Not set"
                        fluid
                    />
                    <Textarea v-else-if="field.type === 'long'" :id="`employee-${field.key}`" v-model="form[field.key]" :maxlength="field.max" rows="2" auto-resize fluid />
                    <DateField v-else-if="field.type === 'date'" v-model="form[field.key]" :input-id="`employee-${field.key}`" />
                    <InputText v-else :id="`employee-${field.key}`" v-model="form[field.key]" :type="field.type || 'text'" :maxlength="field.max" autocomplete="off" fluid />
                </div>
            </div>
        </UiPanel>
    </form>
</template>

<style scoped>
.fields,
.grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
}

.fields { gap: 20px; }
.grid { align-items: start; gap: 14px 16px; }
.wide { grid-column: 1 / -1; }

.name {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    color: var(--muted);
}

.name > .pi { font-size: 14px; }
.from,
.soon { margin-left: auto; font-size: var(--type-sm); white-space: nowrap; }
.from { color: var(--primary); }

.value {
    min-height: 22px;
    color: var(--ink);
    white-space: pre-line;
    overflow-wrap: anywhere;
}

.value.none { color: var(--muted); }
.filled :deep(:is(.p-inputtext, .p-select, .p-textarea).p-component) { border-color: var(--primary); }

@container parts (min-width: 460px) {
    .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}

@container parts (min-width: 660px) {
    .grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .double { grid-column: span 2; }

    /* Two short parts share a row. */
    .fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    .fields > :not(.half) { grid-column: 1 / -1; }
    .half .grid { grid-template-columns: minmax(0, 1fr); }

    /* Each number stands above its own date. */
    .pairs .grid {
        grid-template-rows: repeat(2, auto);
        grid-auto-flow: column;
    }
}

@container parts (min-width: 880px) {
    .half .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>
