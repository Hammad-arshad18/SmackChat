<script setup>
/**
 * What the AI on this device made of a conversation or a thread, or in the slot something that was added up
 * without it. It stays at the top while one scrolls.
 */
import { ai } from '@/ai';

defineProps({
    title: { type: String, required: true },
    note: { type: String, default: '' },
    icon: { type: String, default: 'pi pi-sparkles' },
    // Made by the page out of escaped text.
    html: { type: String, default: '' },
    busy: { type: Boolean, default: false },
    waiting: { type: String, default: '' },
    canRefresh: { type: Boolean, default: false },
    // Another period can be chosen.
    canPick: { type: Boolean, default: false },
});
const open = defineModel('open', { type: Boolean, default: true });
defineEmits(['refresh', 'pick', 'close']);
</script>

<template>
    <section class="summary">
        <header>
            <i :class="busy ? 'pi pi-spin pi-spinner' : icon" aria-hidden="true" />
            <div class="two-lines">
                <strong>{{ title }}</strong>
                <small>{{ note || 'Made on this device. It is not sent anywhere.' }}</small>
            </div>
            <button v-if="canRefresh" type="button" class="icon-btn" aria-label="Summarize again" v-tooltip.top="'Summarize again'" @click="$emit('refresh')"><i class="pi pi-refresh" aria-hidden="true" /></button>
            <button v-if="canPick" type="button" class="icon-btn" aria-label="Choose another period" v-tooltip.top="'Choose another period'" @click="$emit('pick')"><i class="pi pi-calendar" aria-hidden="true" /></button>
            <button v-if="html || $slots.default" type="button" class="icon-btn" :aria-label="open ? 'Fold the summary' : 'Show the summary'" :aria-expanded="open" @click="open = !open"><i :class="open ? 'pi pi-chevron-up' : 'pi pi-chevron-down'" aria-hidden="true" /></button>
            <button type="button" class="icon-btn" aria-label="Hide the summary" @click="$emit('close')"><i class="pi pi-times" aria-hidden="true" /></button>
        </header>
        <p v-if="ai.modelState === 'downloading'" class="summary-wait">{{ ai.downloadLabel }}</p>
        <p v-else-if="busy && !html" class="summary-wait">{{ waiting }}</p>
        <div v-if="$slots.default && open" class="summary-body"><slot /></div>
        <div v-else-if="html && open" class="summary-body" v-html="html" />
    </section>
</template>

<style scoped>
.summary {
    position: sticky;
    top: 8px;
    z-index: 6;
    flex: none;
    margin: 0 var(--edge) 12px;
    padding: 8px 8px 8px 14px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-md);
    background: var(--surface);
    box-shadow: var(--lift);
}

header {
    display: flex;
    align-items: center;
    gap: 2px;
}

header > i {
    margin-right: 10px;
    color: var(--primary);
}

.two-lines > small { white-space: normal; }

.summary-wait {
    padding: 4px 0;
    color: var(--muted);
}

.summary-body {
    max-height: 38vh;
    overflow: auto;
    padding: 8px 6px 6px 0;
    line-height: 1.55;
}

.summary-body :deep(p) { margin: 0 0 6px; }
.summary-body :deep(ul) { margin: 0; padding-left: 18px; }
.summary-body :deep(li + li) { margin-top: 3px; }
</style>
