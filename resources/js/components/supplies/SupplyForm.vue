<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import SuggestField from '@/components/assets/SuggestField.vue';
import { blankItem, filledItems, URGENCIES, withItem } from '@/lib/supplies';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Asking for supplies: the lines of the paper form, with the usual items one press away. */
const visible = defineModel('visible', { type: Boolean, default: false });
/** An earlier request, to ask for the same again. */
const props = defineProps({ from: { type: Object, default: null } });
const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const options = ref(null);
const busy = ref(false);
const department = ref('');
const rows = ref([]);
let lastKey = 0;
/** A line keeps its fields when one above it is removed. */
const keyed = (row) => ({ key: ++lastKey, ...row });

const filled = computed(() => filledItems(rows.value));
const ready = computed(() => filled.value.length > 0 && filled.value.every((row) => row.name));
const has = (name) => rows.value.some((row) => row.name.trim().toLowerCase() === name.toLowerCase());

watch(visible, async (open) => {
    if (!open) return;
    rows.value = (props.from ? props.from.items.map((item) => ({ name: item.name, quantity: item.quantity, urgency: item.urgency, remarks: item.remarks || '' })) : [blankItem()]).map(keyed);
    options.value = null;
    department.value = props.from?.department || '';
    try {
        options.value = (await api.get(`/workspaces/${office.slug}/supplies/options`)).data;
        department.value ||= options.value.department || '';
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Supplies', detail: errorText(error), life: 4500 });
    }
});

/** One that is in the list already is not disabled: the keyboard would lose its place. */
function addUsual(name) {
    if (!has(name)) rows.value = withItem(rows.value, name).map((row) => (row.key ? row : keyed(row)));
}
const addRow = () => { rows.value = [...rows.value, keyed(blankItem())]; };
async function remove(key) {
    const at = rows.value.findIndex((row) => row.key === key);
    rows.value = rows.value.filter((row) => row.key !== key);
    if (!rows.value.length) addRow();
    await nextTick();
    // The button that was pressed is gone, so go on with the line that took its place.
    document.getElementById(`supply-name-${rows.value[Math.min(at, rows.value.length - 1)].key}`)?.focus();
}

async function save() {
    busy.value = true;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/supplies`, { department: department.value.trim() || null, items: filled.value });
        visible.value = false;
        office.refreshMembers().catch(() => {});
        toast.add({ severity: 'success', summary: data.request.number, detail: `Sent to ${data.request.approver} for approval.`, life: 3200 });
        router.push(`/w/${office.slug}/supplies/${data.request.ref}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Supplies', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <!-- At the top: one in the middle moves up with each line, and the next press lands on another item. -->
    <Dialog v-model:visible="visible" modal position="top" :style="{ width: '48rem' }" class="smack-dialog" header="Request office supplies">
        <form class="form-stack" @submit.prevent="save">
            <div v-if="options?.usual_items.length" class="field">
                <span id="supply-usual" class="form-label">Usual items</span>
                <div class="usual" role="group" aria-labelledby="supply-usual">
                    <button v-for="name in options.usual_items" :key="name" type="button" :aria-disabled="has(name)" @click="addUsual(name)"><i :class="['pi', has(name) ? 'pi-check' : 'pi-plus']" aria-hidden="true" />{{ name }}</button>
                </div>
            </div>
            <div class="lines">
                <div class="line head" aria-hidden="true"><span>Item</span><span>Quantity</span><span>Urgency</span><span>Remarks</span></div>
                <div v-for="(row, index) in rows" :key="row.key" class="line" role="group" :aria-label="`Item ${index + 1}`">
                    <SuggestField v-model="row.name" :input-id="`supply-name-${row.key}`" :suggestions="options?.usual_items" placeholder="What do you need?" :aria-label="`Item ${index + 1}`" />
                    <InputNumber v-model="row.quantity" :min="1" :max="99999" placeholder="Quantity" :aria-label="`Quantity of item ${index + 1}`" fluid />
                    <Select v-model="row.urgency" :options="URGENCIES" option-label="label" option-value="value" placeholder="Urgency" show-clear :aria-label="`Urgency of item ${index + 1}`" fluid />
                    <InputText v-model="row.remarks" maxlength="200" placeholder="Size, brand…" autocomplete="off" :aria-label="`Remarks for item ${index + 1}`" fluid />
                    <Button icon="pi pi-times" type="button" text severity="secondary" :aria-label="`Remove item ${index + 1}`" @click="remove(row.key)" />
                </div>
            </div>
            <div><Button label="Add another item" icon="pi pi-plus" type="button" size="small" severity="secondary" :disabled="rows.length >= 50" @click="addRow" /></div>
            <div class="field"><label for="supply-department">Department</label><InputText id="supply-department" v-model="department" maxlength="80" autocomplete="off" fluid /></div>
            <p v-if="options" class="fine">{{ options.approver }} approves this request.</p>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="visible = false" />
                <Button label="Send for approval" type="submit" :loading="busy" :disabled="!ready" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.usual {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.usual button {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    max-width: 100%;
    min-height: var(--control-sm);
    padding: 3px 9px 3px 7px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    text-align: left;
    overflow-wrap: anywhere;
    cursor: pointer;
}

.usual .pi { color: var(--muted); font-size: 14px; }
.usual button:hover:not([aria-disabled='true']) { background: var(--hover-strong); }

.usual button[aria-disabled='true'] {
    border-color: var(--primary-fill);
    background: var(--primary-soft);
    cursor: default;
}

.usual button[aria-disabled='true'] .pi { color: var(--primary); }

.lines {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
}

.line {
    display: grid;
    grid-template-columns: minmax(0, 1.5fr) 6.5rem 8.5rem minmax(0, 1.2fr) 2.25rem;
    align-items: center;
    gap: 8px;
}

.head {
    color: var(--muted-strong);
    font-weight: 500;
}

@media (max-width: 640px) {
    .head { display: none; }

    .line {
        grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 2.5rem;
        padding-bottom: 14px;
        border-bottom: 1px solid var(--line);
    }

    /* The item and its remove button, then number and urgency, then the remarks. */
    .line > :first-child { grid-column: 1 / 3; }
    .line > .p-button { grid-row: 1; grid-column: 3; }
    .line > .p-select { grid-column: 2 / -1; }
    .line > :nth-last-child(2) { grid-column: 1 / -1; }
}
</style>
