<script setup>
/** Following up on a gate pass: what was said on the phone, the latest first. */
import { computed, ref } from 'vue';
import api from '@/api';
import UiTimeline from '@/components/ui/UiTimeline.vue';
import { shortDay } from '@/lib/employees';
import { useChange } from '@/records';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({ pass: { type: Object, required: true } });
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const { busy, send } = useChange(() => props.pass.number, (data) => emit('changed', data?.pass ?? null));
const note = ref('');
const notes = computed(() => props.pass.notes.map((row) => ({ id: row.id, title: row.note, sub: `${shortDay(row.on)}, by ${row.by}` })));
async function add() {
    if (await send('note', () => api.post(`/workspaces/${office.slug}/gate-passes/${props.pass.ref}/notes`, { note: note.value.trim() }))) note.value = '';
}
</script>

<template>
    <form v-if="office.can('assets.passes')" class="add" @submit.prevent="add">
        <InputText v-model="note" maxlength="1000" placeholder="Called the shop, waiting for the part" aria-label="Follow-up note" autocomplete="off" fluid />
        <Button label="Add" type="submit" severity="secondary" :loading="busy === 'note'" :disabled="!note.trim()" />
    </form>
    <p v-else-if="!notes.length" class="fine">No notes yet.</p>
    <UiTimeline v-if="notes.length" :items="notes" />
</template>

<style scoped>
.add {
    display: flex;
    gap: 8px;
}

.add + * { margin-top: 14px; }
</style>
