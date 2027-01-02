<script setup>
import { computed, onUnmounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { errorText } from '@/api';
import { runAction } from '@/assistantActions';
import UiFacts from '@/components/ui/UiFacts.vue';
import { useAssistantStore } from '@/stores/assistant';
import { useOfficeStore } from '@/stores/office';

/** What the assistant suggests, as a card with everything that would be sent: nothing happens before Confirm. */
const props = defineProps({
    action: { type: Object, required: true },
});

const router = useRouter();
const office = useOfficeStore();
const assistant = useAssistantStore();
const busy = ref('');
const problem = ref('');
const now = ref(Date.now());

const ICONS = {
    suggest_punch: 'pi pi-stopwatch',
    suggest_leave_request: 'pi pi-calendar-minus',
    suggest_leave_cancellation: 'pi pi-calendar-times',
    suggest_leave_decision: 'pi pi-calendar-minus',
    suggest_leave_type: 'pi pi-calendar-plus',
    suggest_leave_quota: 'pi pi-sliders-h',
    suggest_status: 'pi pi-face-smile',
    suggest_message: 'pi pi-send',
    suggest_direct_message: 'pi pi-comment',
    suggest_channel: 'pi pi-hashtag',
    suggest_channel_topic: 'pi pi-pencil',
    suggest_loan_request: 'pi pi-wallet',
    suggest_supplies_request: 'pi pi-shopping-bag',
    suggest_supplies_received: 'pi pi-box',
    suggest_supplies_cancellation: 'pi pi-times-circle',
    suggest_asset_problem: 'pi pi-wrench',
    suggest_letter_request: 'pi pi-file-edit',
};
/** Where to look at what a suggestion made, once it is done. */
const PAGES = {
    suggest_leave_request: { label: 'Open Leave', path: '/leave' },
    suggest_leave_cancellation: { label: 'Open Leave', path: '/leave' },
    suggest_leave_decision: { label: 'Open Leave', path: '/leave' },
    suggest_loan_request: { label: 'Open your pay', path: '/payroll?tab=mine' },
    suggest_supplies_request: { label: 'Open Supplies', path: '/supplies' },
    suggest_supplies_received: { label: 'Open Supplies', path: '/supplies' },
    suggest_supplies_cancellation: { label: 'Open Supplies', path: '/supplies' },
    suggest_asset_problem: { label: 'Open your items', path: '/assets?tab=mine' },
    suggest_letter_request: { label: 'Open HR letters', path: '/hr?tab=letters' },
};
const OUTCOMES = {
    done: { icon: 'pi pi-check', text: 'Done' },
    failed: { icon: 'pi pi-times', text: 'It did not work' },
    confirmed: { icon: 'pi pi-question-circle', text: 'You confirmed this, but it is not known whether it went through. Check before you try again.' },
    cancelled: { icon: 'pi pi-ban', text: 'Dismissed. Nothing was changed.' },
    expired: { icon: 'pi pi-clock', text: 'Not confirmed in time. Ask again if you still want it.' },
};

// Confirm goes away when its time is over, not only after a click that is refused.
const timer = setTimeout(() => { now.value = Date.now(); }, Math.max(0, new Date(props.action.expires_at) - Date.now()) + 500);
onUnmounted(() => clearTimeout(timer));

const status = computed(() => (props.action.status === 'pending' && new Date(props.action.expires_at) <= now.value ? 'expired' : props.action.status));
const open = computed(() => status.value === 'pending' || Boolean(busy.value));
const outcome = computed(() => OUTCOMES[status.value]);
const page = computed(() => (status.value === 'done' ? PAGES[props.action.type] : null));

async function confirm() {
    if (busy.value) return;

    busy.value = 'confirm';
    problem.value = '';
    try {
        await assistant.confirmAction(props.action, (action) => runAction(office, action, (slug) => router.push(`/w/${office.slug}/c/${slug}`)));
    } catch (error) {
        problem.value = errorText(error);
    } finally {
        busy.value = '';
    }
}

async function cancel() {
    if (busy.value) return;

    busy.value = 'cancel';
    problem.value = '';
    try {
        await assistant.cancelAction(props.action);
    } catch (error) {
        problem.value = errorText(error);
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <section class="suggestion" :class="`is-${open ? 'pending' : status}`" :aria-label="`Suggestion: ${action.title}`">
        <header>
            <i :class="ICONS[action.type] || 'pi pi-bolt'" aria-hidden="true" />
            <h3>{{ action.title }}</h3>
        </header>
        <UiFacts>
            <div v-for="line in action.lines" :key="line.label">
                <dt>{{ line.label }}</dt>
                <dd>{{ line.value }}</dd>
            </div>
        </UiFacts>
        <p v-if="problem" class="danger-text" role="alert">{{ problem }}</p>
        <footer v-if="open">
            <Button label="Confirm" :loading="busy === 'confirm'" :disabled="busy === 'cancel'" @click="confirm" />
            <Button label="Dismiss" severity="secondary" :loading="busy === 'cancel'" :disabled="busy === 'confirm'" @click="cancel" />
            <small>Nothing happens until you confirm.</small>
        </footer>
        <footer v-else role="status">
            <span class="outcome"><i :class="outcome.icon" aria-hidden="true" /> {{ action.result || outcome.text }}</span>
            <RouterLink v-if="page" class="text-link" :to="`/w/${office.slug}${page.path}`">{{ page.label }}</RouterLink>
        </footer>
    </section>
</template>

<style scoped>
.suggestion {
    width: 100%;
    max-width: 490px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
}

header {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 11px 14px;
    border-bottom: 1px solid var(--line);
}

header .pi { color: var(--muted); }

h3 {
    min-width: 0;
    overflow-wrap: anywhere;
}

.facts {
    padding: 7px 14px;
}

/* What will be sent, in the lines it was written in. */
.facts dd { white-space: pre-line; }

.danger-text { padding: 0 14px 10px; }

footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding: 10px 14px;
    border-top: 1px solid var(--line);
}

footer small {
    margin-left: 4px;
    color: var(--muted);
}

.outcome {
    display: flex;
    flex: 1 1 12rem;
    align-items: flex-start;
    gap: 8px;
}

.outcome .pi {
    margin-top: 1px;
    color: var(--muted);
}

.is-done .outcome .pi { color: var(--success); }
.is-failed .outcome .pi { color: var(--danger); }
.is-confirmed .outcome .pi { color: var(--warn); }

/* Nothing will come of these any more. */
.is-cancelled :is(h3, dd),
.is-expired :is(h3, dd) { color: var(--muted); }
</style>
