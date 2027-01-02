<script setup>
/** One field to ask the AI on this device in. What it finds or cannot do is said under it; the rest it does. */
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import AiDownloadDialog from '@/components/AiDownloadDialog.vue';
import {
    agentPlanNeedsModel,
    applyToneHint,
    decideAgentSteps,
    describeAgentPlan,
    resolveOpenTarget,
    routeAgentSteps,
    saveAgentFollowup,
    shiftPunchAllowed,
    shiftRefusal,
    shiftStatusText,
} from '@/agent';
import {
    ai,
    initAiCapabilities,
    isDownloadRequired,
    planAgentActionLocally,
    prepareModel,
    rewriteDraftLocally,
    writeDraftLocally,
} from '@/ai';
import { factsAbout, knownNames } from '@/aiFacts';
import { searchMessages } from '@/e2e';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

const props = defineProps({
    messages: { type: Array, default: () => [] },
    channelSlug: { type: String, default: '' },
    heading: { type: Boolean, default: true },
    getDraft: { type: Function, default: null },
    setDraft: { type: Function, default: null },
    initialSteps: { type: Array, default: () => [] },
});

const busy = defineModel('busy', { type: Boolean, default: false });
const phase = defineModel('phase', { type: String, default: '' });

const emit = defineEmits(['close', 'revert', 'deliver', 'started', 'summarize']);

const router = useRouter();
const toast = useToast();
const auth = useAuthStore();
const office = useOfficeStore();

const field = ref(null);
const request = ref('');

function focus() {
    const input = field.value?.$el || field.value;
    (input?.querySelector?.('textarea') || input)?.focus?.();
}

defineExpose({ focus });
const tone = ref('neutral');
const outcome = ref(null);
const downloadConfirm = ref(false);
const downloadBusy = ref(false);
const pendingRun = ref(null);
let runToken = 0;

const toneOptions = [
    { label: 'Neutral', value: 'neutral' },
    { label: 'Professional', value: 'formal' },
    { label: 'Casual', value: 'casual' },
];

const suggestions = [
    { label: 'Summarize', text: 'Summarize this conversation' },
    { label: 'Unread', text: 'What is unread?' },
    { label: 'My shift', text: 'Am I checked in?' },
    { label: 'Break', text: 'break' },
    { label: 'Reply', text: 'Draft a reply' },
];

const canRun = computed(() => request.value.trim().length >= 2 && !busy.value);

const pages = computed(() => ({
    today: `/w/${office.slug}`,
    attendance: `/w/${office.slug}/attendance`,
    schedule: `/w/${office.slug}/hours`,
    people: `/w/${office.slug}/members`,
    settings: `/w/${office.slug}/settings`,
    billing: `/w/${office.slug}/billing`,
}));

function context() {
    const channel = office.channels.find((item) => item.slug === props.channelSlug);

    return {
        channelLabel: channel?.label || '',
        channelSlug: channel?.slug || '',
        hasDraft: Boolean(props.getDraft?.().trim()),
        hasMessages: props.messages.some((message) => String(message?.text || '').trim()),
        // In a conversation the page sums up, and reads what is not loaded.
        canSummarize: Boolean(channel),
        shift: office.today?.status || 'idle',
        hiddenPages: office.manages ? [] : ['billing'],
        channels: office.channels.map((item) => ({ slug: item.slug, label: item.label, type: item.type })),
        people: office.members
            .filter((person) => person.id !== auth.user?.id)
            .map((person) => ({ id: person.id, name: person.name })),
    };
}

function explainUnavailable() {
    toast.add({
        severity: 'info',
        summary: 'On-device AI',
        detail: 'This browser cannot run the on-device model. Nothing is sent to the server.',
        life: 4200,
    });
}

async function ensureModel(action) {
    try {
        await initAiCapabilities();
    } catch {
        explainUnavailable();
        return false;
    }

    if (ai.engine === 'unavailable') {
        explainUnavailable();
        return false;
    }

    if (ai.modelState === 'ready') {
        return true;
    }

    if (ai.engine === 'gemini-nano') {
        try {
            await prepareModel();
            return ai.modelState === 'ready';
        } catch (error) {
            if (!isDownloadRequired(error)) {
                toast.add({
                    severity: 'warn',
                    summary: 'On-device AI',
                    detail: errorText(error, 'Could not set up on-device AI.'),
                    life: 3800,
                });
                return false;
            }
        }
    }

    pendingRun.value = action;
    downloadConfirm.value = true;
    return false;
}

async function confirmDownload() {
    if (downloadBusy.value) {
        return;
    }

    downloadBusy.value = true;
    const stop = toast.followPercent('ai-model', 'Downloading model', () => ai.downloadPercent);

    try {
        await prepareModel();
        stop();
        toast.finish('ai-model', {
            summary: 'Offline AI ready',
            detail: 'The model is cached on this device.',
            life: 2800,
        });
        downloadConfirm.value = false;
        const action = pendingRun.value;
        pendingRun.value = null;

        if (ai.modelState === 'ready' && action) {
            await action();
        }
    } catch (error) {
        stop();
        toast.finish('ai-model', {
            severity: 'warn',
            summary: 'Offline AI',
            detail: errorText(error, 'Could not start the offline AI model on this device.'),
            life: 4600,
        });
    } finally {
        downloadBusy.value = false;
    }
}

function cancelDownload() {
    pendingRun.value = null;
    downloadConfirm.value = false;
}

function useSuggestion(text) {
    request.value = text;
    run();
}

/** What the page sums up it also gets a model for, when one is needed. */
const needsModel = (steps) => agentPlanNeedsModel(steps?.filter((step) => step.action !== 'summarize') ?? steps);

async function run() {
    const brief = request.value.trim();

    if (brief.length < 2 || busy.value) {
        return;
    }

    if (needsModel(routeAgentSteps(brief, context())) && !(await ensureModel(() => perform(brief)))) {
        return;
    }

    await perform(brief);
}

async function perform(brief) {
    const token = ++runToken;
    busy.value = true;
    phase.value = 'Choosing an action';
    outcome.value = null;
    let drafted = false;

    try {
        const steps = (await decideAgentSteps(
            brief,
            context(),
            (text, agentContext) => planAgentActionLocally(text, agentContext),
        )).map((step) => ({ ...applyToneHint(step, tone.value), words: brief }));

        if (token !== runToken) {
            return;
        }

        await executeSteps(steps, token, () => {
            drafted = true;
        });
    } catch (error) {
        if (token !== runToken) {
            return;
        }

        if (drafted) {
            emit('revert');
        }

        toast.add({
            severity: 'warn',
            summary: 'On-device AI',
            detail: errorText(error, 'Could not run that on this device.'),
            life: 3800,
        });
    } finally {
        if (token === runToken) {
            busy.value = false;
            phase.value = '';
        }
    }
}

async function executeSteps(steps, token, markDrafted) {
    for (let index = 0; index < steps.length; index += 1) {
        if (token !== runToken) {
            return;
        }

        const plan = steps[index];
        const rest = steps.slice(index + 1);
        phase.value = describeAgentPlan(plan);

        if (plan.action === 'none') {
            outcome.value = { kicker: 'On-device AI', body: plan.say || 'I could not match that to an action.' };
            return;
        }

        if (plan.action === 'open' && rest.length) {
            const target = resolveOpenTarget(plan.target, context(), plan.intent || 'any');

            if (target?.type === 'channel' || target?.type === 'person') {
                await handoff(plan, rest);
                return;
            }
        }

        if ((plan.action === 'draft' || plan.action === 'reply') && !props.setDraft) {
            await handoff(plan, [plan, ...rest]);
            return;
        }

        await execute(plan, token, markDrafted);
    }
}

function postingChannel(plan) {
    if (plan?.target) {
        const resolved = resolveOpenTarget(plan.target, context(), plan.intent || 'channel');

        if (resolved?.type === 'channel') {
            return resolved;
        }
    }

    if (props.channelSlug) {
        const current = office.channels.find((item) => item.slug === props.channelSlug);

        if (current) {
            return { type: 'channel', slug: current.slug, label: current.label };
        }
    }

    const general = office.channels.find((item) => item.slug === 'general')
        || office.channels.find((item) => item.type === 'public');

    return general ? { type: 'channel', slug: general.slug, label: general.label } : null;
}

async function handoff(plan, steps) {
    const target = plan.action === 'open'
        ? resolveOpenTarget(plan.target, context(), plan.intent || 'any')
        : postingChannel(plan);

    if (!target || (target.type !== 'channel' && target.type !== 'person')) {
        outcome.value = { kicker: 'Open', body: 'Nothing is open to finish that in.' };
        return;
    }

    let slug = target.slug;

    if (target.type === 'person') {
        const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: target.id });
        slug = data.slug;
    }

    // The steps run in the channel's composer. Without one they would wait, and be sent the day it appears.
    const channel = office.channels.find((item) => item.slug === slug);
    if (steps.length && channel?.can_post === false) {
        outcome.value = { kicker: channel.label, body: 'Only chosen people can send messages there. You can read and react.' };
        return;
    }

    saveAgentFollowup(steps.map((step) => ({ ...step, channelSlug: slug })));
    await router.push(`/w/${office.slug}/c/${slug}`);
    request.value = '';
    emit('close');
}

watch(() => props.initialSteps, (steps) => {
    if (!steps?.length || busy.value) {
        return;
    }

    const pending = steps.slice(0, 3);
    emit('started');
    const token = ++runToken;
    performGiven(pending, token);
}, { deep: true, immediate: true });

async function performGiven(steps, token) {
    if (needsModel(steps) && !(await ensureModel(() => performGiven(steps, token)))) {
        return;
    }

    busy.value = true;
    let drafted = false;

    try {
        await executeSteps(steps, token, () => {
            drafted = true;
        });
    } catch (error) {
        if (drafted) {
            emit('revert');
        }

        toast.add({
            severity: 'warn',
            summary: 'On-device AI',
            detail: errorText(error, 'Could not run that on this device.'),
            life: 3800,
        });
    } finally {
        if (token === runToken) {
            busy.value = false;
            phase.value = '';
        }
    }
}

async function execute(plan, token, markDrafted) {
    if (plan.action === 'draft' || plan.action === 'reply') {
        markDrafted();
        const result = await writeDraftLocally(plan.brief, {
            tone: plan.tone || 'neutral',
            reply: plan.action === 'reply',
            // Also a new message is written knowing what was said last.
            messages: plan.action === 'reply' ? props.messages : props.messages.slice(-4),
            about: await factsAbout(plan.brief, { channelSlug: plan.channelSlug || props.channelSlug }),
            names: knownNames(),
        }, {
            onChunk: (chunk) => {
                if (token === runToken && props.setDraft) {
                    props.setDraft(chunk);
                }
            },
        });

        if (token !== runToken) {
            return;
        }

        const text = result || plan.brief;

        if (props.setDraft) {
            props.setDraft(text);
            request.value = '';

            if (text.trim() && plan.deliver !== false) {
                emit('deliver');
                toast.add({ severity: 'success', summary: 'Sent', life: 1800 });
            }

            emit('close');
            return;
        }

        await handoff(plan, [plan]);
        return;
    }

    if (plan.action === 'rewrite') {
        const current = props.getDraft?.() || '';

        if (!current.trim() || !props.setDraft) {
            outcome.value = { kicker: 'Rewrite', body: 'Write a draft in the composer first.' };
            return;
        }

        markDrafted();
        const result = await rewriteDraftLocally(current, {
            tone: plan.tone === 'formal' ? 'more-formal' : plan.tone === 'casual' ? 'more-casual' : 'as-is',
            length: plan.length === 'shorter' ? 'shorter' : 'as-is',
            action: plan.mode === 'fix-grammar' ? 'fix-grammar' : 'rewrite',
            names: knownNames(),
        }, {
            onChunk: (chunk) => {
                if (token === runToken) {
                    props.setDraft(chunk);
                }
            },
        });

        if (token !== runToken) {
            return;
        }

        const polished = result || current;
        props.setDraft(polished);
        request.value = '';

        if (polished.trim() && plan.deliver) {
            emit('deliver');
            toast.add({ severity: 'success', summary: 'Sent', life: 1800 });
        }

        emit('close');
        return;
    }

    // The page of the conversation asks which part, and reads what is not on the screen.
    if (plan.action === 'summarize') {
        emit('summarize', plan.words || '');
        request.value = '';
        // Once this is closed it can no longer tell the field that it is done.
        busy.value = false;
        phase.value = '';
        emit('close');
        return;
    }

    if (plan.action === 'search') {
        const found = await searchMessages(
            office,
            plan.query,
            plan.scope === 'channel' ? props.channelSlug || null : null,
        );

        if (token !== runToken) {
            return;
        }

        outcome.value = {
            kicker: 'Search',
            body: found.length ? '' : `No decrypted messages matched “${plan.query}”.`,
            note: 'The search phrase stayed on this device.',
            items: found.slice(0, 6).map((result) => ({
                label: result.snippet,
                meta: `${result.channel.label}, ${result.message.user?.name || 'Someone'}`,
                command: () => openMessage(result),
            })),
        };
        return;
    }

    if (plan.action === 'open') {
        const target = resolveOpenTarget(plan.target, context(), plan.intent || 'any');

        if (!target) {
            outcome.value = { kicker: 'Open', body: `Nothing matched “${plan.target}”.` };
            return;
        }

        if (target.type === 'page') {
            await router.push(pages.value[target.id]);
        } else if (target.type === 'channel') {
            await router.push(`/w/${office.slug}/c/${target.slug}`);
        } else {
            await startDm(target.id);
        }

        request.value = '';
        emit('close');
        return;
    }

    if (plan.action === 'unread') {
        const rows = office.catchUp;
        outcome.value = {
            kicker: 'Unread',
            body: rows.length ? '' : 'You are caught up.',
            items: rows.slice(0, 8).map((channel) => ({
                label: channel.label,
                meta: `${channel.unread} unread`,
                command: () => {
                    router.push(`/w/${office.slug}/c/${channel.slug}`);
                    emit('close');
                },
            })),
        };
        return;
    }

    if (plan.action === 'shift') {
        await runShift(plan.punch || 'status');
        return;
    }

    outcome.value = { kicker: 'On-device AI', body: plan.say || 'I could not match that to an action.' };
}

async function runShift(punch) {
    const status = shiftStatusText(office.today);

    if (punch === 'status') {
        outcome.value = { kicker: 'Shift', body: status };
        toast.add({ severity: 'info', summary: 'Shift', detail: status, life: 2800 });
        return;
    }

    if (!office.punchesHere) {
        const body = 'Your office uses the attendance machine. Punch there instead.';
        outcome.value = { kicker: 'Shift', body };
        toast.add({ severity: 'info', summary: 'Attendance', detail: body, life: 3500 });
        return;
    }

    if (punch === 'break_in' && shiftPunchAllowed('check_in', office.today)) {
        await office.punch('check_in');
    }

    if (punch === 'break_in' && office.today?.status === 'on_break') {
        const body = 'You are already on a break.';
        outcome.value = { kicker: 'Shift', body };
        toast.add({ severity: 'info', summary: 'Break', detail: body, life: 2800 });
        return;
    }

    if (!shiftPunchAllowed(punch, office.today)) {
        const body = shiftRefusal(punch, office.today);
        outcome.value = { kicker: 'Shift', body };
        toast.add({ severity: 'warn', summary: 'Attendance', detail: body, life: 3500 });
        return;
    }

    const result = await office.punch(punch);
    const detail = punch === 'check_in'
        ? 'Your day has started.'
        : punch === 'break_in'
            ? 'Your break has started.'
            : punch === 'break_out'
                ? 'You are back to work.'
                : `${result.day?.work_label || 'The shift'} landed in Timesheets.`;
    outcome.value = { kicker: 'Shift', body: detail };
    toast.add({
        severity: 'success',
        summary: punch === 'break_in' ? 'On a break' : punch === 'break_out' ? 'Back to work' : punch === 'check_in' ? 'On the clock' : 'Shift filed',
        detail,
        life: 3200,
        confetti: punch === 'check_in',
    });
}

function openMessage(result) {
    const message = result.message;
    const parent = message.parent_ref || message.ref;
    const reply = message.parent_ref ? message.ref : null;
    router.push({
        path: `/w/${office.slug}/c/${result.channel.slug}`,
        query: parent ? { m: parent, ...(reply ? { reply } : {}) } : {},
    });
    emit('close');
}

async function startDm(userId) {
    const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: userId });
    await router.push(`/w/${office.slug}/c/${data.slug}`);
}
</script>

<template>
    <form class="ask" @submit.prevent="run">
        <div v-if="heading">
            <h3>Ask on-device AI</h3>
            <p class="fine">It runs here, then sends the message or updates your clock. It does not ask again.</p>
        </div>
        <Textarea
            ref="field"
            v-model="request"
            rows="3"
            auto-resize
            fluid
            maxlength="1000"
            aria-label="What to do"
            placeholder="Summarize this, search for the demo, open #general, or describe a message"
            :disabled="busy"
        />
        <div class="ideas">
            <Button v-for="item in suggestions" :key="item.label" :label="item.label" size="small" severity="secondary" type="button" :disabled="busy" @click="useSuggestion(item.text)" />
        </div>
        <UiSegment v-model="tone" :options="toneOptions" :disabled="busy" size="sm" aria-label="Tone" />
        <div class="dialog-actions">
            <Button label="Cancel" severity="secondary" type="button" :disabled="busy" @click="emit('close')" />
            <Button label="Run" type="submit" :disabled="!canRun" :loading="busy" />
        </div>

        <section v-if="outcome" class="outcome">
            <h3>{{ outcome.kicker }}</h3>
            <p v-if="outcome.body">{{ outcome.body }}</p>
            <div v-if="outcome.items?.length" class="rows">
                <button v-for="(item, index) in outcome.items" :key="index" type="button" class="row-link" @click="item.command">
                    <span class="two-lines"><strong>{{ item.label }}</strong><small>{{ item.meta }}</small></span>
                </button>
            </div>
            <p v-if="outcome.note" class="fine">{{ outcome.note }}</p>
        </section>
    </form>

    <AiDownloadDialog v-model:visible="downloadConfirm" :busy="downloadBusy" @confirm="confirmDownload" @cancel="cancelDownload" />
</template>

<style scoped>
.ask {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
}

.ideas {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.outcome {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    padding-top: 12px;
    border-top: 1px solid var(--line);
}

.outcome > p {
    line-height: 1.5;
    white-space: pre-wrap;
}

.outcome > .rows {
    position: relative;
    max-height: 14rem;
    overflow: auto;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
}

.outcome .row-link { padding: 8px 12px; }
</style>
