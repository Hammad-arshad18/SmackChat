<script setup>
/** Every problem that was reported with an asset: what, by whom, the repairs it was sent to, and how it ended. */
import { problemEnd } from '@/lib/assets';
import { shortDay } from '@/lib/employees';
import { useOfficeStore } from '@/stores/office';

defineProps({
    // From `problemsOf`.
    problems: { type: Array, required: true },
});
const office = useOfficeStore();
</script>

<template>
    <ul v-if="problems.length" class="asset-list">
        <li v-for="item in problems" :key="item.id">
            <div class="setting-copy">
                <strong>{{ item.problem }}</strong>
                <small>Reported on {{ shortDay(item.on) }} by {{ item.by }}</small>
                <small v-for="pass in item.repairs" :key="pass.ref">Sent for repair on {{ shortDay(pass.on) }} to {{ pass.place }}, <RouterLink class="text-link" :to="`/w/${office.slug}/assets/passes/${pass.ref}`">{{ pass.number }}</RouterLink>{{ pass.back ? `. Back on ${shortDay(pass.back)}, ${pass.fixed ? 'fixed' : 'not fixed'}` : '' }}</small>
                <small v-if="item.solved && !item.solved.repair">Solved on {{ shortDay(item.solved.on) }} by {{ item.solved.by }}</small>
                <small v-if="item.solved?.note" class="asset-said">{{ item.solved.note }}</small>
            </div>
            <Tag :value="problemEnd(item).label" :severity="problemEnd(item).severity" />
        </li>
    </ul>
    <p v-else class="fine">No problem was ever reported.</p>
</template>
