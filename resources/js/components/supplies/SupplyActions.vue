<script setup>
/** What the viewer may do with a supplies request (`can` from the server), with the dialogs it takes. */
import { computed, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api from '@/api';
import SupplyDecisionDialog from '@/components/supplies/SupplyDecisionDialog.vue';
import SupplyForm from '@/components/supplies/SupplyForm.vue';
import SupplyMoneyDialog from '@/components/supplies/SupplyMoneyDialog.vue';
import UiActions from '@/components/ui/UiActions.vue';
import { useChange } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

const props = defineProps({ supply: { type: Object, required: true }, beside: { type: Boolean, default: false } });
/** With the request as it is now, or with nothing when it has to be looked up again. */
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const ui = useUiStore();
const confirm = useConfirm();
const { busy, send } = useChange(() => props.supply.number, (data) => emit('changed', data?.request ?? null));
const base = computed(() => `/workspaces/${office.slug}/supplies/${props.supply.ref}`);
const again = ref(false);
const deciding = ref(null);
const releasing = ref(null);
const step = (name, done) => send(name, () => api.post(`${base.value}/${name}`, {}), done);

/** A number may have slashes in it, and a file name may not. */
const print = () => ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/pdf`, name: `${props.supply.number.replace(/[^\p{L}\p{N}.-]+/gu, '-')}.pdf`, extension: 'pdf', kind: 'file' }], index: 0 });
/** A dialog answers with the request as it is now, or with nothing when it did not work. */
function changed(answer) {
    emit('changed', answer);
    office.refreshMembers().catch(() => {});
}
function cancel() {
    confirm.require({
        header: `Cancel ${props.supply.number}?`,
        message: 'Nobody has to do anything about it any more. It stays in the list as cancelled.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Cancel request', severity: 'danger' },
        accept: () => step('cancel', 'The request is cancelled.'),
    });
}

const actions = computed(() => {
    const { can, mine } = props.supply;

    return [
        can.decide && { key: 'decide', label: 'Review', icon: 'pi pi-verified', main: true, run: () => { deciding.value = props.supply; } },
        can.release && { key: 'release', label: 'Release money', icon: 'pi pi-wallet', main: true, run: () => { releasing.value = props.supply; } },
        can.issue && { key: 'issue', label: 'Mark as issued', icon: 'pi pi-box', main: true, run: () => step('issue', 'The items are issued.') },
        can.receive && { key: 'receive', label: mine ? 'I received it' : 'Close as received', icon: 'pi pi-check', main: true, run: () => step('receive', 'Received.') },
        { key: 'print', label: 'Print', icon: 'pi pi-print', run: print },
        can.correct && { key: 'correct', label: 'Correct the amount', icon: 'pi pi-pencil', run: () => { releasing.value = props.supply; } },
        mine && { key: 'again', label: 'Request again', icon: 'pi pi-copy', run: () => { again.value = true; } },
        can.cancel && { key: 'cancel', label: 'Cancel request', icon: 'pi pi-times', danger: true, run: cancel },
    ].filter(Boolean).map((action, index) => ({ ...action, main: action.main && index === 0 }));
});
</script>

<template>
    <UiActions :actions="actions" :of="supply.number" :busy="busy" :beside="beside" />
    <SupplyDecisionDialog v-model:request="deciding" @decided="changed" />
    <SupplyMoneyDialog v-model:request="releasing" @saved="changed" />
    <SupplyForm v-model:visible="again" :from="supply" />
</template>
