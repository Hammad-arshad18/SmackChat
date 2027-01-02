<script setup>
/** A gate pass beside the list: how it stands, what it took along, the follow-up, and what can be done with it. */
import api from '@/api';
import PassActions from '@/components/assets/PassActions.vue';
import PassFacts from '@/components/assets/PassFacts.vue';
import PassItems from '@/components/assets/PassItems.vue';
import PassNotes from '@/components/assets/PassNotes.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { passStatus } from '@/lib/assets';
import { toneOf, useRecord } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';

const props = defineProps({ pass: { type: String, required: true } });
const emit = defineEmits(['close', 'changed']);
const office = useOfficeStore();
const { record, failed, load } = useRecord('smack-assets', () => props.pass, async (wanted) => (await api.get(`/workspaces/${office.slug}/gate-passes/${wanted}`)).data.pass);
const status = (pass) => passStatus(pass, isoDateInZone(office.workspace.timezone));
function take(pass) {
    if (pass) record.value = pass;
    else load();
    emit('changed');
}
</script>

<template>
    <UiPeek :title="record?.number || 'Gate pass'" :to="`/w/${office.slug}/assets/passes/${pass}`" @close="emit('close')">
        <p v-if="failed" class="peek-part first">{{ failed }}</p>
        <div v-else-if="!record" class="peek-waiting" aria-busy="true"><Skeleton height="40px" /><Skeleton height="32px" /><Skeleton height="160px" /></div>
        <template v-else>
            <div class="peek-part first">
                <div class="record-head"><div><h2>{{ record.number }}</h2><UiState :tone="toneOf(status(record).severity)">{{ status(record).label }}</UiState></div></div>
                <PassActions :pass="record" beside @changed="take" />
            </div>
            <section class="peek-part"><h3>{{ record.items.length === 1 ? 'Asset' : `${record.items.length} assets` }}</h3><PassItems :pass="record" beside /></section>
            <section class="peek-part"><h3>Details</h3><PassFacts :pass="record" /></section>
            <section class="peek-part"><h3>Follow-up</h3><PassNotes :pass="record" @changed="take" /></section>
        </template>
    </UiPeek>
</template>
