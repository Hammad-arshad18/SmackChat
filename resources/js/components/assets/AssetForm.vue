<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import SuggestField from '@/components/assets/SuggestField.vue';
import { currencies } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Adding an asset, or changing the details of one. */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ asset: { type: Object, default: null } });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const toast = useToast();
const options = ref(null);
const busy = ref('');
const money = currencies();
const FIELDS = ['name', 'tag', 'category', 'serial', 'supplier', 'price', 'currency', 'bought_on', 'warranty_until', 'note', 'office_id'];
const form = reactive({});
/** Someone who does not see prices does not send any, so what is there stays. */
const prices = computed(() => office.can('assets.prices'));
const people = computed(() => office.members.map((member) => ({ value: member.id, label: member.name })));

watch(visible, async (open) => {
    if (!open) return;
    options.value = null;
    FIELDS.forEach((key) => { form[key] = props.asset?.[key] ?? (['price', 'office_id'].includes(key) ? null : ''); });
    form.user_id = null;
    form.currency ||= 'USD';
    await loadOptions();
});

async function loadOptions() {
    try {
        options.value = (await api.get(`/workspaces/${office.slug}/assets/options`)).data;
        if (!props.asset?.currency) form.currency = options.value.currency;
        if (!props.asset) form.office_id ??= options.value.offices[0]?.id ?? null;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Assets', detail: errorText(error), life: 4500 });
    }
}

const clean = (value) => (typeof value === 'string' ? value.trim() : value) || null;
/** `more` keeps the form open with the same details, for the next one of ten equal laptops. */
async function save(more = false) {
    busy.value = more ? 'more' : 'save';
    const body = Object.fromEntries(FIELDS.filter((key) => prices.value || !['price', 'currency'].includes(key)).map((key) => [key, key === 'price' ? form.price : clean(form[key])]));
    if (prices.value && body.price === null) body.currency = null;
    const base = `/workspaces/${office.slug}/assets`;
    try {
        const { data } = props.asset ? await api.put(`${base}/${props.asset.ref}`, body) : await api.post(base, form.user_id ? { ...body, user_id: form.user_id } : body);
        toast.add({ severity: 'success', summary: data.asset.name, detail: props.asset ? 'Saved.' : `Added as ${data.asset.tag}.`, life: 2600 });
        if (more) {
            Object.assign(form, { tag: '', serial: '', user_id: null });
            await loadOptions();
        } else {
            visible.value = false;
        }
        office.refreshMembers().catch(() => {});
        emit('saved', data.asset, more);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Asset', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '38rem' }" class="smack-dialog" :header="asset ? 'Edit details' : 'Add an asset'">
        <form class="form-stack" @submit.prevent="save()">
            <div class="field"><label for="asset-name">Name</label><InputText id="asset-name" v-model="form.name" maxlength="120" placeholder="Dell Latitude 7450" autocomplete="off" fluid autofocus /></div>
            <div class="form-grid two">
                <div class="field"><label for="asset-category">Type</label><SuggestField v-model="form.category" input-id="asset-category" :suggestions="options?.categories" :maxlength="60" placeholder="Laptop" /></div>
                <div class="field"><label for="asset-tag">Tag number</label><InputText id="asset-tag" v-model="form.tag" maxlength="40" :placeholder="asset ? '' : options?.next_tag" autocomplete="off" fluid /></div>
                <div class="field"><label for="asset-serial">Serial number</label><InputText id="asset-serial" v-model="form.serial" maxlength="120" autocomplete="off" fluid /></div>
                <div v-if="(options?.offices.length || 0) > 1" class="field"><label id="asset-office">Office</label><Select v-model="form.office_id" :options="options.offices" option-label="name" option-value="id" aria-labelledby="asset-office" fluid /></div>
                <div v-if="!asset && office.can('assets.assign')" class="field"><label id="asset-user">Who uses it?</label><Select v-model="form.user_id" :options="people" option-label="label" option-value="value" filter show-clear placeholder="Nobody yet, keep in stock" aria-labelledby="asset-user" fluid /></div>
            </div>
            <h3 class="part">Purchase</h3>
            <div class="form-grid two">
                <div class="field"><label for="asset-supplier">Supplier</label><SuggestField v-model="form.supplier" input-id="asset-supplier" :suggestions="options?.suppliers" /></div>
                <div v-if="prices" class="field">
                    <label for="asset-price">Price</label>
                    <div class="money-row">
                        <MoneyField :key="form.currency" v-model="form.price" input-id="asset-price" :currency="form.currency || 'USD'" />
                        <Select v-model="form.currency" :options="money" option-label="label" option-value="value" filter aria-label="Currency"><template #value="{ value }">{{ value }}</template></Select>
                    </div>
                </div>
                <div class="field"><label for="asset-bought">Bought on</label><DateField v-model="form.bought_on" input-id="asset-bought" /></div>
                <div class="field"><label for="asset-warranty">Warranty until</label><DateField v-model="form.warranty_until" input-id="asset-warranty" /></div>
            </div>
            <div class="field"><label for="asset-note">Note</label><Textarea id="asset-note" v-model="form.note" rows="2" maxlength="1000" auto-resize fluid /></div>
            <p v-if="!asset" class="fine">Photos and the invoice are added once it is saved.</p>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="visible = false" />
                <Button v-if="!asset" label="Add and enter another" type="button" severity="secondary" :loading="busy === 'more'" :disabled="!form.name?.trim() || !!busy" @click="save(true)" />
                <Button :label="asset ? 'Save' : 'Add asset'" type="submit" :loading="busy === 'save'" :disabled="!form.name?.trim() || !!busy" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.part {
    padding-top: 14px;
    border-top: 1px solid var(--line);
    font-size: var(--type-base);
}
</style>
