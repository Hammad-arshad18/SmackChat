<script setup>
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import { errorText } from '@/api';
import { MORE, moved, orderOf, toSave, usualOrder } from '@/lib/menu';
import { useAuthStore } from '@/stores/auth';
import { useToast } from '@/toast';

/** Each person's own menu: drag a page, or the line between what stands above the conversations and below them. */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ links: { type: Array, required: true } });
const auth = useAuthStore();
const toast = useToast();
const order = ref([]);
const list = ref(null);
const dragged = ref(null);
const said = ref('');
const busy = ref(false);

const rows = computed(() => order.value.map((key) => (key === MORE ? { key, label: 'Below the conversations' } : props.links.find((link) => link.key === key))).filter(Boolean));
const usual = computed(() => usualOrder(props.links));
const isUsual = computed(() => String(order.value) === String(usual.value));

watch(visible, (open) => {
    if (!open) return;
    order.value = orderOf(props.links, auth.user.menu);
    said.value = '';
});

function put(key, to) {
    const from = order.value.indexOf(key);
    const next = Math.max(0, Math.min(to, order.value.length - 1));
    if (next === from) return;
    order.value = moved(order.value, from, next);
    said.value = `${rows.value[next].label}: place ${next + 1} of ${rows.value.length}`;
}
const rowOf = (key) => list.value?.querySelector(`[data-key="${key}"]`);

/** A finger on the row itself scrolls the list, so on a touch screen it is dragged by its handle. */
function grab(event, key) {
    if (event.button > 0 || (event.pointerType === 'touch' && !event.target.closest('.menu-grip'))) return;
    event.preventDefault();
    dragged.value = key;
    window.addEventListener('pointermove', drag);
    window.addEventListener('pointerup', drop);
    window.addEventListener('pointercancel', drop);
}
function drag(event) {
    // Every row is as high as the next.
    const box = list.value.getBoundingClientRect();
    put(dragged.value, Math.floor((event.clientY - box.top) / (box.height / rows.value.length)));
    nextTick(() => rowOf(dragged.value)?.scrollIntoView({ block: 'nearest' }));
}
function drop() {
    dragged.value = null;
    window.removeEventListener('pointermove', drag);
    window.removeEventListener('pointerup', drop);
    window.removeEventListener('pointercancel', drop);
}
onBeforeUnmount(drop);

async function step(key, by) {
    put(key, order.value.indexOf(key) + by);
    // The row was moved in the page, which takes the focus off its handle.
    await nextTick();
    rowOf(key)?.querySelector('.menu-grip').focus();
}

async function save() {
    busy.value = true;
    try {
        await auth.updateProfile({ menu: isUsual.value ? null : toSave(order.value, auth.user.menu) });
        visible.value = false;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Menu', detail: errorText(error), life: 4500 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '25rem' }" class="smack-dialog" header="Arrange your menu">
        <div class="form-stack">
            <p id="menu-order-help" class="fine">Drag a page to where you want it. Pages below the line stand under your conversations, in Workplace. Only your own menu changes.</p>
            <ol ref="list" class="menu-order">
                <li v-for="(row, index) in rows" :key="row.key" :data-key="row.key" :class="{ dragged: dragged === row.key, 'menu-line': row.key === MORE }" @pointerdown="grab($event, row.key)">
                    <button type="button" class="menu-grip" :aria-label="`Move ${row.label}, place ${index + 1} of ${rows.length}`" aria-describedby="menu-order-help menu-order-keys" @keydown.up.prevent="step(row.key, -1)" @keydown.down.prevent="step(row.key, 1)"><i class="pi pi-bars" aria-hidden="true" /></button>
                    <i v-if="row.icon" :class="row.icon" aria-hidden="true" />
                    <span>{{ row.label }}</span>
                </li>
            </ol>
            <span id="menu-order-keys" class="sr-only">Use the up and down arrow keys to move it.</span>
            <span class="sr-only" aria-live="polite">{{ said }}</span>
        </div>
        <template #footer>
            <Button label="Reset" text severity="secondary" class="menu-reset" :disabled="isUsual" @click="order = usual" />
            <Button label="Cancel" severity="secondary" @click="visible = false" />
            <Button label="Save" :loading="busy" @click="save" />
        </template>
    </Dialog>
</template>

<style scoped>
.menu-order {
    margin: 0;
    padding: 0;
    list-style: none;
    user-select: none;
}

.menu-order li {
    display: flex;
    align-items: center;
    gap: 9px;
    height: 34px;
    padding-right: 12px;
    border-radius: var(--radius-sm);
    cursor: grab;
}

.menu-order li:hover { background: var(--hover); }
.menu-order li.dragged { background: var(--selected); cursor: grabbing; }
.menu-order li > i { width: 16px; color: var(--muted); font-size: 16px; }

.menu-line {
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
}

.menu-line::after {
    flex: 1;
    height: 1px;
    background: var(--line);
    content: '';
}

.menu-grip {
    display: grid;
    place-items: center;
    width: 34px;
    height: 34px;
    padding: 0;
    border: 0;
    border-radius: var(--radius-sm);
    background: transparent;
    color: var(--faint);
    cursor: inherit;
    touch-action: none;
}

.menu-reset.p-button { margin-right: auto; }

@media (pointer: coarse) {
    .menu-order li,
    .menu-grip { height: 44px; }
    .menu-grip { width: 44px; }
}
</style>
