<script setup>
/**
 * What can be done with a record: the first few as buttons, the rest by name in a menu, and there always
 * what cannot be taken back (`danger`). Actions are
 * `{ key, label, icon?, run, main?, danger?, disabled? }`, the most useful first; `busy` is the key of the
 * one that is being done. In the bar of a page the first stands last, and is the green one when it is
 * `main`. `start` is for a row inside a card, which begins with it. In a side panel (`beside`) all are quiet.
 */
import { computed, onBeforeUnmount, ref } from 'vue';

const props = defineProps({
    actions: { type: Array, required: true },
    // Of the record, for the name of the menu.
    of: { type: String, default: 'this' },
    busy: { type: String, default: '' },
    beside: { type: Boolean, default: false },
    start: { type: Boolean, default: false },
    small: { type: Boolean, default: false },
    front: { type: Number, default: null },
});
const menu = ref(null);
/** A phone has room for two in the bar of a page. */
const phone = window.matchMedia('(max-width: 700px)');
const narrow = ref(phone.matches);
const measure = (event) => { narrow.value = event.matches; };
phone.addEventListener('change', measure);
onBeforeUnmount(() => phone.removeEventListener('change', measure));
const most = computed(() => Math.min(props.front ?? (props.beside ? 2 : 3), narrow.value && !props.beside ? 2 : Infinity));
const shown = computed(() => props.actions.filter((action) => !action.danger).slice(0, most.value));
const rest = computed(() => props.actions.filter((action) => !shown.value.includes(action)));
const more = computed(() => rest.value.map((action) => ({ label: action.label, icon: action.icon, disabled: action.disabled, class: action.danger ? 'menu-danger' : undefined, command: action.run })));
/** In the order they are drawn. `null` is the menu. */
const row = computed(() => {
    const dots = more.value.length ? [null] : [];

    return props.beside || props.start ? [...shown.value, ...dots] : [...dots, ...shown.value.slice(1), ...shown.value.slice(0, 1)];
});
const menuBusy = computed(() => rest.value.some((action) => action.key === props.busy));
</script>

<template>
    <div v-if="row.length" :class="[beside && !start ? 'peek-actions' : 'record-actions', { start }]">
        <template v-for="action in row" :key="action?.key ?? 'more'">
            <Button v-if="action" :label="action.label" :icon="beside ? undefined : action.icon" :severity="action.main && !beside ? undefined : 'secondary'" :size="small ? 'small' : undefined" :loading="busy === action.key" :disabled="action.disabled || (busy !== '' && busy !== action.key)" @click="action.run" />
            <template v-else>
                <Button icon="pi pi-ellipsis-h" severity="secondary" :size="small ? 'small' : undefined" :aria-label="`More for ${of}`" aria-haspopup="menu" :loading="menuBusy" @click="menu[0].toggle($event)" />
                <Menu ref="menu" :model="more" popup />
            </template>
        </template>
    </div>
</template>

<style scoped>
.record-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 8px;
}

.record-actions.start { justify-content: flex-start; }

/* A long name takes more room than a short one. */
.peek-actions > .p-button.p-component:not(.p-button-icon-only) {
    flex: 1 1 auto;
}
</style>
