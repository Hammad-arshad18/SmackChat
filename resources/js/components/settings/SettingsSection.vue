<script setup>
/** A part of a settings page: a small title with a line under it, and settings, facts or a table below. */
defineProps({
    title: { type: String, required: true },
    about: { type: String, default: '' },
    titleId: { type: String, default: undefined },
});
</script>

<template>
    <section class="part">
        <header>
            <div>
                <h2 :id="titleId">{{ title }}</h2>
                <p v-if="about || $slots.about"><slot name="about">{{ about }}</slot></p>
            </div>
            <div v-if="$slots.end" class="part-end"><slot name="end" /></div>
        </header>
        <slot />
    </section>
</template>

<style scoped>
.part { min-width: 0; }

header {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px 24px;
    padding-bottom: 12px;
}

header > :first-child {
    flex: 1 1 16rem;
    min-width: 0;
}

header p {
    max-width: 66ch;
    margin-top: 2px;
    color: var(--muted);
    line-height: 1.5;
}

.part-end {
    display: flex;
    flex: none;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    min-height: var(--control-sm);
}

header + :deep(*) { border-top: 1px solid var(--line); }
header + :deep(form > .setting:first-child) { border-top: 0; }

/* What stands directly in it has room from the line. A setting and a table bring their own. */
.part > :deep(:is(.facts, .form-stack)) { padding-top: 14px; }
.part > :deep(.facts) { padding-block: 8px; }
.part :deep(.facts dt) { width: 180px; }

/* A table of what can be edited: a press on a row opens it, and so does the button at its end. */
.part :deep(.plain-table :is(strong, th[scope="row"])) { font-weight: 500; }
/* The words of a table stand under the words of its section. */
.part :deep(.table-wrap) { margin-inline: -12px; padding: 0; }
.part :deep(.plain-table small) { display: block; color: var(--muted); font-weight: 400; }
.part :deep(.plain-table .does .p-button-icon) { font-size: 14px; }
.part :deep(.plain-table tr.opens) { cursor: pointer; }

.part :deep(.plain-table .does) {
    width: 1%;
    padding-right: 4px;
    text-align: right;
    white-space: nowrap;
}

@container settings (max-width: 520px) {
    .part :deep(.facts dt) { width: 124px; }

    /* A row with a control in it is too wide for a phone: the control goes under the name. */
    .part :deep(:is(.stack, .stack tbody)) { display: block; }
    .part :deep(.stack thead) { display: none; }

    .part :deep(.stack tr) {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto;
        align-items: center;
        padding: 6px 0;
        border-bottom: 1px solid var(--line-soft);
    }

    .part :deep(.stack tr > :is(th, td)) {
        grid-column: 1 / -1;
        width: auto;
        height: auto;
        padding: 4px 0;
        border: 0;
        background: none;
    }

    .part :deep(.stack tr > th) { grid-column: 1; }
    .part :deep(.stack tr > .does) { grid-area: 1 / 2; }
}
</style>
