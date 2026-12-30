<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import MoneyField from '@/components/MoneyField.vue';
import { currencies } from '@/lib/payroll';
import { OFFER_BASES } from '@/lib/recruitment';
import { useRecruitmentOptions } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** What the company offers a candidate. The amount is shown and sent only by someone who may see offer amounts. */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ application: { type: Object, required: true } });
const emit = defineEmits(['saved']);
const office = useOfficeStore();
const toast = useToast();
const { options, loadOptions } = useRecruitmentOptions(office);
const allCurrencies = currencies();
const busy = ref(false);
const form = reactive({ title: '', start_on: '', amount: null, currency: 'USD', basis: 'month' });
const amounts = computed(() => props.application.can.amounts);

watch(visible, async (on) => {
    if (!on) return;
    const offer = props.application.offer;
    Object.assign(form, { title: offer?.title ?? props.application.opening.title.slice(0, 80), start_on: offer?.start_on ?? '', amount: offer?.amount ?? null, currency: offer?.currency ?? options.value?.currency ?? 'USD', basis: offer?.basis ?? 'month' });
    await loadOptions();
    if (!offer?.currency && options.value?.currency) form.currency = options.value.currency;
});
async function save() {
    busy.value = true;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/recruitment/applications/${props.application.ref}/offer`, {
            title: form.title.trim() || null, start_on: form.start_on || null,
            // Left out by someone who does not see it, so that the one that is there stays.
            ...(amounts.value ? { amount: form.amount, currency: form.amount === null ? null : form.currency, basis: form.amount === null ? null : form.basis } : {}),
        });
        toast.add({ severity: 'success', summary: props.application.candidate.name, detail: 'The offer is saved.', life: 2400 });
        visible.value = false;
        emit('saved', data.application);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Offer', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '34rem' }" class="smack-dialog">
        <template #header><div class="dialog-title"><div><strong>Offer</strong><small>{{ application.candidate.name }} · {{ application.opening.title }}</small></div></div></template>
        <form class="form-stack" @submit.prevent="save">
            <div class="form-grid two">
                <div class="field"><label for="offer-title">Job title</label><InputText id="offer-title" v-model="form.title" maxlength="80" autocomplete="off" fluid /></div>
                <div class="field"><label for="offer-start">First day (optional)</label><DateField v-model="form.start_on" input-id="offer-start" /></div>
            </div>
            <template v-if="amounts">
                <div class="form-grid two">
                    <div class="field"><label for="offer-amount">Salary (optional)</label><MoneyField v-model="form.amount" input-id="offer-amount" :currency="form.currency" /></div>
                    <div class="field"><label id="offer-basis">For</label><Select v-model="form.basis" :options="OFFER_BASES" option-label="label" option-value="value" aria-labelledby="offer-basis" fluid /></div>
                    <div class="field"><label id="offer-currency">Currency</label><Select v-model="form.currency" :options="allCurrencies" option-label="label" option-value="value" filter aria-labelledby="offer-currency" fluid /></div>
                </div>
                <p class="fine">Only the people the owner named see the amount. It does not become their salary in Payroll: enter that there when they start.</p>
            </template>
            <p class="fine">When they join, the job title and the first day go into their employee record.</p>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" text @click="visible = false" />
                <Button label="Save offer" type="submit" :loading="busy" />
            </div>
        </form>
    </Dialog>
</template>
