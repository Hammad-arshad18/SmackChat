<script setup>
/** The papers in someone's record: what each is, since when, and until when it counts. The page opens, adds and deletes them. */
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiState from '@/components/ui/UiState.vue';
import PaperName from '@/components/employees/PaperName.vue';
import { categoryLabel } from '@/lib/documents';
import { expiryOf, shortDay } from '@/lib/employees';

defineProps({
    documents: { type: Array, required: true },
    // What the server says the viewer may do with this person.
    can: { type: Object, required: true },
    // How many wait here for the viewer's decision.
    waiting: { type: Number, default: 0 },
});
defineEmits(['add', 'open', 'remove']);

function stateOf(item) {
    if (item.status === 'waiting') return { tone: 'warn', says: 'Waiting for approval' };
    const expiry = expiryOf(item.expires_on);

    return expiry ? { tone: expiry.severity, says: expiry.label } : { tone: 'in', says: item.expires_on ? 'Valid' : 'In the record' };
}
</script>

<template>
    <UiPanel title="Documents" flush>
        <template v-if="can.add_documents?.length" #actions><Button label="Upload" icon="pi pi-upload" size="small" severity="secondary" @click="$emit('add')" /></template>
        <div v-if="waiting" class="hint"><ApprovalsHint :count="waiting" /></div>
        <table v-if="documents.length" class="plain-table papers">
            <thead><tr><th scope="col">Name</th><th scope="col">Kind</th><th scope="col">Added</th><th scope="col">Expires</th><th scope="col">State</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
                <tr v-for="item in documents" :key="item.id">
                    <td class="paper">
                        <button v-if="item.can.open" type="button" class="who" :aria-label="`Open ${item.name}`" @click="$emit('open', item)"><PaperName :item="item" /></button>
                        <span v-else class="who"><PaperName :item="item" /></span>
                    </td>
                    <td data-label="Kind">{{ categoryLabel(item.category) }}</td>
                    <td data-label="Added"><span>{{ shortDay(item.uploaded_at.slice(0, 10)) }}<small v-if="item.uploaded_by">{{ item.uploaded_by }}</small></span></td>
                    <td data-label="Expires"><span :class="{ muted: !item.expires_on }">{{ item.expires_on ? shortDay(item.expires_on) : 'No date' }}</span></td>
                    <td data-label="State"><UiState :tone="stateOf(item).tone">{{ stateOf(item).says }}</UiState></td>
                    <td class="do">
                        <Button v-if="item.can.open" icon="pi pi-eye" text size="small" severity="secondary" :aria-label="`View ${item.name}`" v-tooltip.top="'View'" @click="$emit('open', item)" />
                        <Button v-if="item.can.withdraw" label="Take back" size="small" severity="secondary" :aria-label="`Take back ${item.name}`" @click="$emit('remove', item)" />
                        <Button v-else-if="item.can.delete" icon="pi pi-trash" text size="small" severity="secondary" :aria-label="`Delete ${item.name}`" v-tooltip.top="'Delete'" @click="$emit('remove', item)" />
                    </td>
                </tr>
            </tbody>
        </table>
        <UiEmpty v-else icon="pi pi-file">{{ can.documents ? 'No documents yet. Add a contract, passport copy, or visa.' : 'No documents in your record yet. Add a passport copy, certificate, or other paper.' }}</UiEmpty>
        <p v-if="can.documents" class="fine foot">PDF, photo, Word or Excel, up to 10 MB each. The person sees the documents in their own record. Otherwise only admins and people given document access see them, and each opening is logged.{{ can.documents_wait ? ' What you add waits until someone who approves documents has looked at it.' : ' What other people add waits for approval first.' }}</p>
        <p v-else class="fine foot">PDF, photo, Word or Excel, up to 10 MB each. These are the documents in your record, your own and the ones the company added. What you add waits until someone who approves documents has looked at it, and until then you can take it back. Only the people who handle documents can delete one from the record.</p>
    </UiPanel>
</template>

<style scoped>
.hint { padding: 12px 16px; border-bottom: 1px solid var(--line); }
.papers :is(th, td):first-child { padding-left: 16px; }
.papers :is(th, td):last-child { padding-right: 10px; }
.paper { width: 40%; }
button.who:hover :deep(strong) { text-decoration: underline; text-underline-offset: 2px; }

small {
    display: block;
    color: var(--muted);
    font-size: var(--type-sm);
}

.papers td:not(.paper) { white-space: nowrap; }
.do { width: 1%; text-align: right; white-space: nowrap; }

.foot {
    padding: 10px 16px 12px;
    background: var(--surface-2);
}

/* No room for columns: each paper is a few lines, with what each figure is before it. */
@container parts (max-width: 659px) {
    .papers,
    .papers tbody { display: block; }

    .papers thead { display: none; }

    .papers tr {
        position: relative;
        display: grid;
        gap: 3px;
        padding: 11px 16px;
        border-bottom: 1px solid var(--line-soft);
    }

    .papers td {
        display: flex;
        gap: 12px;
        width: auto;
        height: auto;
        padding: 0;
        border: 0;
    }

    .papers td:first-child { padding: 0 84px 5px 0; }
    .papers tbody tr:hover > * { background: none; }

    .papers td[data-label]::before {
        flex: none;
        width: 76px;
        color: var(--muted);
        content: attr(data-label);
    }

    .papers td.do:empty { display: none; }
    .papers td.do { position: absolute; top: 8px; right: 8px; gap: 2px; }
    /* To take one back is a word, and has no room beside the name. */
    .papers tr:has(.p-button:not(.p-button-icon-only)) td.do { position: static; justify-content: flex-start; margin-top: 6px; }
}
</style>
