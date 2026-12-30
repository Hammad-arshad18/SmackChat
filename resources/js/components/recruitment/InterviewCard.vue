<script setup>
import { computed } from 'vue';
import { downloadFile } from '@/download';
import { interviewTime, kindLabel, ratingOf } from '@/lib/recruitment';
import { candidateFileItem } from '@/recruitment';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

/** One interview: when, how, who takes part and what they thought. `candidate` is shown where the page is not about one already, `manage` where it can be moved and cancelled. */
const props = defineProps({ interview: { type: Object, required: true }, candidate: { type: Boolean, default: false }, manage: { type: Boolean, default: false } });
defineEmits(['feedback', 'edit', 'cancel']);
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const base = computed(() => `/workspaces/${office.slug}/recruitment`);
const state = computed(() => {
    if (props.interview.status === 'cancelled') return { label: 'Cancelled', severity: 'secondary' };
    if (props.interview.status === 'done') return { label: 'Done', severity: 'success' };

    return new Date(props.interview.starts_at) <= new Date() ? { label: 'Waiting for feedback', severity: 'warn' } : { label: 'Planned', severity: 'info' };
});
const isLink = computed(() => /^https?:\/\//i.test(props.interview.place || ''));
const openCv = (file) => ui.openMediaPreview({ items: [candidateFileItem(office, props.interview.candidate.ref, file)], index: 0 });
const calendar = () => downloadFile(`${base.value}/interviews/${props.interview.ref}/ics`, 'interview.ics').catch((error) => toast.add({ severity: 'error', summary: 'Calendar', detail: error.message, life: 5000 }));
</script>

<template>
    <article class="recruit-interview">
        <header>
            <div class="setting-copy">
                <strong v-if="candidate">{{ interview.candidate.name }}</strong>
                <strong v-else>Interview {{ interview.round }}</strong>
                <small v-if="candidate">{{ interview.opening.title }}{{ interview.candidate.headline ? ` · ${interview.candidate.headline}` : '' }}</small>
                <small>{{ interviewTime(interview.starts_at, office.workspace.timezone) }} · {{ interview.minutes }} min · {{ kindLabel(interview.kind) }}</small>
                <small v-if="interview.place"><a v-if="isLink" :href="interview.place" target="_blank" rel="noopener noreferrer" class="text-link">{{ interview.place }}</a><template v-else>{{ interview.place }}</template></small>
            </div>
            <Tag :value="state.label" :severity="state.severity" />
        </header>
        <p v-if="interview.note" class="leave-reason asset-note">{{ interview.note }}</p>
        <ul class="recruit-panel">
            <li v-for="seat in interview.panel" :key="seat.user?.id">
                <PersonAvatar :person="seat.user" />
                <div class="setting-copy">
                    <strong>{{ seat.user?.name ?? 'Someone who left' }}</strong>
                    <small v-if="!seat.given">No feedback yet</small>
                    <small v-else-if="!('rating' in seat)">Gave feedback. You see it once you gave yours.</small>
                    <p v-else-if="seat.feedback" class="recruit-feedback">{{ seat.feedback }}</p>
                </div>
                <Tag v-if="ratingOf(seat.rating)" :value="ratingOf(seat.rating).label" :severity="ratingOf(seat.rating).severity" />
            </li>
        </ul>
        <div class="asset-actions">
            <Button v-if="interview.can.feedback" :label="interview.mine?.given ? 'Change my feedback' : 'Give feedback'" icon="pi pi-comment" size="small" :severity="interview.mine?.given ? 'secondary' : undefined" :outlined="interview.mine?.given" @click="$emit('feedback', interview)" />
            <Button v-for="file in candidate ? interview.candidate.files : []" :key="file.ref" label="Open CV" icon="pi pi-file" size="small" severity="secondary" outlined @click="openCv(file)" />
            <RouterLink v-if="candidate && interview.application" :to="`/w/${office.slug}/recruitment/candidates/${interview.candidate.ref}`" class="text-link">Candidate</RouterLink>
            <Button v-if="interview.status !== 'cancelled'" label="Add to calendar" icon="pi pi-calendar-plus" size="small" severity="secondary" text @click="calendar" />
            <Button v-if="manage && interview.can.edit" label="Change" size="small" severity="secondary" text @click="$emit('edit', interview)" />
            <Button v-if="manage && interview.can.edit" label="Cancel interview" size="small" severity="danger" text @click="$emit('cancel', interview)" />
        </div>
    </article>
</template>
