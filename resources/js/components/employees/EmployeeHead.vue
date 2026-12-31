<script setup>
/** Who this is: the photo, what they do, whom they work with, how long, and what can be done from here. */
import { computed, ref } from 'vue';
import UiState from '@/components/ui/UiState.vue';
import { HEIC_ACCEPT } from '@/lib/heic';
import { shortDay } from '@/lib/employees';
import { tenureOf } from '@/lib/tenure';
import { isoDate } from '@/time';

const props = defineProps({
    employee: { type: Object, required: true },
    // The same person as the list of people has them: whether they are online. Someone who left is not in it.
    member: { type: Object, default: null },
    manager: { type: Object, default: null },
    former: { type: Object, default: null },
    canEditPhoto: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
});
const emit = defineEmits(['photo', 'remove-photo', 'manager']);

const input = ref(null);
const menu = ref(null);
const here = computed(() => (props.former ? '' : tenureOf(props.employee.hired_on, isoDate())));
const items = [
    { label: 'Change photo', icon: 'pi pi-camera', command: () => input.value?.click() },
    { label: 'Remove photo', icon: 'pi pi-trash', class: 'menu-danger', command: () => emit('remove-photo') },
];
/** With a photo there are two things to do with it, without one only one. */
const press = (event) => (props.employee.avatar_url ? menu.value.toggle(event) : input.value?.click());
</script>

<template>
    <header class="bar">
        <div class="record-head">
            <div class="photo">
                <PersonAvatar :person="employee" size="xlarge" />
                <template v-if="canEditPhoto">
                    <input ref="input" type="file" :accept="`image/jpeg,image/png,image/webp,image/gif,${HEIC_ACCEPT}`" aria-label="Employee photo" hidden @change="$emit('photo', $event)">
                    <button type="button" :aria-label="employee.avatar_url ? 'Change or remove the photo' : 'Add a photo'" v-tooltip.bottom="employee.avatar_url ? 'Photo' : 'Add a photo'" :disabled="busy" @click="press"><i :class="busy ? 'pi pi-spin pi-spinner' : 'pi pi-camera'" aria-hidden="true" /></button>
                    <Menu ref="menu" :model="items" popup />
                </template>
            </div>
            <div class="words">
                <h2>{{ employee.name }}</h2>
                <p>{{ employee.title || 'No job title yet' }}<template v-if="employee.department">, {{ employee.department }}</template></p>
                <ul>
                    <li v-if="former"><UiState>{{ former.left_on ? `Left ${shortDay(former.left_on)}` : 'Former employee' }}</UiState></li>
                    <li v-else-if="member"><UiState :tone="member.online ? 'in' : 'off'">{{ member.online ? 'Online' : 'Offline' }}</UiState></li>
                    <li v-if="here">Here for {{ here.toLowerCase() }}</li>
                    <li v-if="manager">Reports to <button type="button" class="text-link" @click="$emit('manager')">{{ manager.name }}</button></li>
                    <li v-if="employee.employee_number">{{ employee.employee_number }}</li>
                    <li>{{ employee.email }}</li>
                </ul>
            </div>
        </div>
        <div class="bar-end"><slot /></div>
    </header>
</template>

<style scoped>
.bar { padding-block: 18px; }
.record-head { flex: 1 1 24rem; gap: 16px; }

.record-head > .photo {
    position: relative;
    flex: none;
}

.photo :deep(.p-avatar) {
    width: 64px;
    height: 64px;
    font-size: var(--type-2xl);
}

.photo > button {
    position: absolute;
    right: -4px;
    bottom: -4px;
    display: grid;
    place-items: center;
    width: 26px;
    height: 26px;
    padding: 0;
    border: 1px solid var(--line-strong);
    border-radius: 50%;
    background: var(--surface);
    color: var(--muted);
    cursor: pointer;
}

.photo > button:hover { color: var(--ink); }
.photo > button .pi { font-size: 14px; }

ul {
    display: flex;
    flex-wrap: wrap;
    gap: 2px 18px;
    margin: 4px 0 0;
    padding: 0;
    color: var(--muted);
    list-style: none;
    overflow-wrap: anywhere;
}
</style>
