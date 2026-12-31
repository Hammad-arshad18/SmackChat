<script setup>
/** One interview on the page of its candidate: when, how, who takes part and what they thought. It is moved and cancelled from here. */
import { computed } from 'vue';
import InterviewSeats from '@/components/recruitment/InterviewSeats.vue';
import UiActions from '@/components/ui/UiActions.vue';
import UiState from '@/components/ui/UiState.vue';
import { interviewTime, kindLabel } from '@/lib/recruitment';
import { downloadInterview, interviewState } from '@/recruitment';
import { toneOf } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const props = defineProps({ interview: { type: Object, required: true } });
const emit = defineEmits(['feedback', 'edit', 'cancel']);
const office = useOfficeStore();
const toast = useToast();
const state = computed(() => interviewState(props.interview));
const isLink = computed(() => /^https?:\/\//i.test(props.interview.place || ''));
const calendar = () => downloadInterview(office, props.interview).catch((error) => toast.add({ severity: 'error', summary: 'Calendar', detail: error.message, life: 5000 }));
const actions = computed(() => {
    const { can, mine, status } = props.interview;

    return [
        can.feedback && { key: 'feedback', label: mine?.given ? 'Change my feedback' : 'Give feedback', icon: 'pi pi-comment', run: () => emit('feedback', props.interview) },
        can.edit && { key: 'edit', label: 'Change', icon: 'pi pi-pencil', run: () => emit('edit', props.interview) },
        status !== 'cancelled' && { key: 'calendar', label: 'Add to calendar', icon: 'pi pi-calendar-plus', run: calendar },
        can.edit && { key: 'cancel', label: 'Cancel interview', icon: 'pi pi-times', danger: true, run: () => emit('cancel', props.interview) },
    ].filter(Boolean);
});
</script>

<template>
    <article class="interview">
        <header><h4>Interview {{ interview.round }}</h4><UiState :tone="toneOf(state.severity)">{{ state.label }}</UiState></header>
        <p>{{ interviewTime(interview.starts_at, office.workspace.timezone) }}, {{ interview.minutes }} min, {{ kindLabel(interview.kind).toLowerCase() }}</p>
        <p v-if="interview.place" class="place"><a v-if="isLink" :href="interview.place" target="_blank" rel="noopener noreferrer" class="text-link">{{ interview.place }}</a><template v-else>{{ interview.place }}</template></p>
        <p v-if="interview.note" class="muted note">{{ interview.note }}</p>
        <InterviewSeats :interview="interview" class="panel-of" />
        <UiActions v-if="actions.length" :actions="actions" :of="`interview ${interview.round}`" start beside small :front="2" />
    </article>
</template>

<style scoped>
.interview {
    padding: 12px 0;
    border-top: 1px solid var(--line-soft);
}

.interview:first-child { padding-top: 0; border-top: 0; }
.interview:last-child { padding-bottom: 0; }

header {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
}

h4 { font-size: var(--type-base); }
.place { overflow-wrap: anywhere; }
.note { white-space: pre-wrap; overflow-wrap: anywhere; }
.panel-of { margin: 12px 0; }
</style>
