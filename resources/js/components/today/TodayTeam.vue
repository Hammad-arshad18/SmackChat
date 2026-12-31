<script setup>
/**
 * Who is in today. People who see everyone's attendance get each day on a line of hours; for the
 * others it is who is around now and who is away, and a press writes to them.
 */
import { computed, ref } from 'vue';
import FloorLine from '@/components/attendance/FloorLine.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiState from '@/components/ui/UiState.vue';
import { whereabouts } from '@/lib/floor';
import { awayLabel } from '@/lib/leave';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

defineProps({ start: { type: String, default: undefined }, end: { type: String, default: undefined } });
const emit = defineEmits(['message', 'open']);
const office = useOfficeStore();
const me = useAuthStore().user.id;
const hours = computed(() => office.can('attendance.view'));
const show = ref('all');

const everyone = computed(() => {
    const order = { in: 0, leave: 1, out: 2 };

    return office.members.map((person) => {
        const row = office.floorRows.find((one) => Number(one.user_id) === person.id) || null;
        const entry = { id: person.id, name: person.name, person, row, leave: person.on_leave };

        return { ...entry, group: hours.value ? whereabouts(entry) : person.on_leave && !person.online ? 'leave' : person.online ? 'in' : 'out' };
    }).sort((a, b) => order[a.group] - order[b.group] || a.name.localeCompare(b.name));
});
const tabs = computed(() => [['all', 'Everyone'], ['in', hours.value ? 'In' : 'Online'], ['leave', 'On leave'], ['out', hours.value ? 'Not in' : 'Offline']]
    .map(([value, label]) => ({ value, label, count: everyone.value.filter((entry) => value === 'all' || entry.group === value).length })));
const shown = computed(() => everyone.value.filter((entry) => show.value === 'all' || entry.group === show.value));
const TONES = { in: 'in', leave: 'leave', out: 'off' };
</script>

<template>
    <UiPanel flush title="Team today">
        <template #actions><UiSegment v-model="show" :options="tabs" aria-label="Who to show" /></template>
        <UiEmpty v-if="!shown.length" icon="pi pi-users">Nobody here right now.</UiEmpty>
        <FloorLine v-else-if="hours" :people="shown" :start="start || office.workspace.work_start" :end="end || office.workspace.work_end" :zone="office.workspace.timezone" @pick="(line) => emit('open', line.person)" />
        <div v-else class="rows people">
            <button v-for="entry in shown" :key="entry.id" type="button" class="row-link" :disabled="entry.id === me" :aria-label="entry.id === me ? undefined : `Message ${entry.name}`" @click="emit('message', entry.person)">
                <PersonAvatar :person="entry.person" />
                <span class="two-lines"><strong>{{ entry.name }}<span v-if="entry.id === me" class="muted"> (you)</span></strong><small>{{ entry.person.status_text || entry.person.title }}</small></span>
                <UiState :tone="TONES[entry.group]">{{ entry.group === 'leave' ? awayLabel(entry.leave) : entry.group === 'in' ? 'Online' : 'Offline' }}</UiState>
            </button>
        </div>
    </UiPanel>
</template>

<style scoped>
.people {
    max-height: 480px;
    overflow: auto;
}

.row-link:disabled { background: transparent; cursor: default; }
</style>
