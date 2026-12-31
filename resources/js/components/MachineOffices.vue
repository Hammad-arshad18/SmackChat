<script setup>
import { computed, ref, watch } from 'vue';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { useOfficeStore } from '@/stores/office';

/** Which offices' attendance machines someone can use. Open while `access` is set. */
const props = defineProps({
    person: { type: Object, default: null },
    access: { type: Object, default: null },
    // The office they were just moved to, ticked instead of the ones they had.
    moved: { type: Number, default: null },
});
const emit = defineEmits(['close', 'saved']);
const office = useOfficeStore();
const toast = useToast();
const chosen = ref([]);
const busy = ref(false);

const offices = computed(() => (props.access?.offices || []).filter((row) => row.takes_changes));

watch(() => props.access, (access) => {
    if (!access) return;
    const moved = offices.value.find((row) => row.id === props.moved);
    chosen.value = moved ? [moved.id, ...moved.same_as] : [...new Set(access.employees.flatMap((row) => row.office_ids || []))];
}, { immediate: true });

/* Offices in one BioTime area go together: BioTime cannot tell them apart. */
function toggle(row, on) {
    const together = [row.id, ...row.same_as];
    chosen.value = on ? [...new Set([...chosen.value, ...together])] : chosen.value.filter((id) => !together.includes(id));
}

const names = (ids) => offices.value.filter((row) => ids.includes(row.id)).map((row) => row.name).join(', ');

async function save() {
    busy.value = true;
    try {
        const { data } = await api.put(`/workspaces/${office.slug}/members/${props.person.id}/machine/offices`, { office_ids: chosen.value });
        toast.add({ severity: 'success', summary: props.person.name, detail: 'The office computer will change this in BioTime.', life: 3200 });
        emit('saved', data);
        emit('close');
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Attendance machine', detail: errorText(error), life: 4500 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog :visible="!!access" modal :style="{ width: '30rem' }" class="smack-dialog" @update:visible="emit('close')">
        <template #header>
            <div class="dialog-title"><div><strong>Machines {{ person?.name }} can use</strong><small>They are taken off the machines of any office you leave out.</small></div></div>
        </template>
        <ul>
            <li v-for="row in offices" :key="row.id">
                <Checkbox binary :model-value="chosen.includes(row.id)" :input-id="`machine-office-${row.id}`" :disabled="busy" @update:model-value="toggle(row, $event)" />
                <label :for="`machine-office-${row.id}`">{{ row.name }}<small v-if="row.same_as.length">Shares a BioTime area with {{ names(row.same_as) }}, so they go together.</small></label>
            </li>
        </ul>
        <p v-if="!chosen.length" class="fine">Choose at least one. To take someone off every machine, remove them in Settings, Attendance.</p>
        <template #footer>
            <Button label="Cancel" severity="secondary" @click="emit('close')" />
            <Button label="Save" :loading="busy" :disabled="!chosen.length" @click="save" />
        </template>
    </Dialog>
</template>

<style scoped>
ul {
    margin: 0;
    padding: 0;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    list-style: none;
}

li {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 14px;
}

li + li { border-top: 1px solid var(--line-soft); }
label { flex: 1; min-width: 0; cursor: pointer; }
small { display: block; color: var(--muted); font-size: var(--type-sm); }
.fine { margin-top: 10px; }
</style>
