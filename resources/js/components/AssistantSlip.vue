<script setup>
import { computed, onUnmounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { errorText } from '@/api';
import { runAction } from '@/assistantActions';
import { useAssistantStore } from '@/stores/assistant';
import { useOfficeStore } from '@/stores/office';

/** What the assistant suggests, as a slip to sign: nothing happens before Confirm. */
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
    cancelled: { icon: 'pi pi-ban', text: 'Cancelled. Nothing was changed.' },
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
    <section class="slip" :class="`is-${open ? 'pending' : status}`" :aria-label="`Suggestion: ${action.title}`">
        <header>
            <i :class="ICONS[action.type] || 'pi pi-bolt'" aria-hidden="true" />
            <h3>{{ action.title }}</h3>
        </header>
        <dl>
            <div v-for="line in action.lines" :key="line.label">
                <dt>{{ line.label }}</dt>
                <dd>{{ line.value }}</dd>
            </div>
        </dl>
        <footer v-if="open">
            <small>Nothing happens until you confirm.</small>
            <span class="slip-buttons">
                <Button label="Cancel" severity="secondary" text size="small" :loading="busy === 'cancel'" :disabled="busy === 'confirm'" @click="cancel" />
                <Button label="Confirm" icon="pi pi-check" size="small" :loading="busy === 'confirm'" :disabled="busy === 'cancel'" @click="confirm" />
            </span>
        </footer>
        <footer v-else role="status">
            <span class="slip-outcome"><i :class="outcome.icon" aria-hidden="true" /> {{ action.result || outcome.text }}</span>
            <RouterLink v-if="page" class="slip-page" :to="`/w/${office.slug}${page.path}`">{{ page.label }}</RouterLink>
        </footer>
        <p v-if="problem" class="slip-problem" role="alert">{{ problem }}</p>
    </section>
</template>
