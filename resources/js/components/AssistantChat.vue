<script setup>
import { computed, defineAsyncComponent, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { errorText } from '@/api';
import AssistantSlip from '@/components/AssistantSlip.vue';
import AssistantText from '@/components/AssistantText.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import { useTokens } from '@/colorTheme';
import { ASSISTANT } from '@/lib/assistant';
import { createPoll } from '@/lib/poll';
import { useAssistantStore } from '@/stores/assistant';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

/**
 * One conversation and the field under it. The page and the floating panel both show this, with the
 * same conversation from the store, so what was begun in one goes on in the other.
 */
defineProps({
    compact: { type: Boolean, default: false },
});

/** The conversation that was asked for is not there any more. */
const emit = defineEmits(['gone']);

const LONGEST = 8000;
// Phone keyboards have no Shift key. There, Enter is a new line, as in the chats.
const touch = window.matchMedia?.('(pointer: coarse)').matches;

const office = useOfficeStore();
const ui = useUiStore();
const tint = useTokens('--orb-1', '--orb-2', '--orb-3', '--canvas');
const Orb = defineAsyncComponent(() => import('@/components/bits/Orb/Orb.vue'));
const auth = useAuthStore();
const assistant = useAssistantStore();
const toast = useToast();

const problem = ref('');
const loading = ref(false);
const scroller = ref(null);
const inner = ref(null);
const field = ref(null);
const atEnd = ref(true);

const setup = computed(() => office.workspace.assistant || {});
const empty = computed(() => !assistant.messages.length && !loading.value);
const usedUp = computed(() => assistant.leftToday === 0);
const canSend = computed(() => Boolean(assistant.draft.trim()) && !loading.value && !assistant.writing && !assistant.writtenElsewhere && !usedUp.value);
// What this company has turned on comes first of the extra ones. Six at most, so they stay on one screen.
const ideas = computed(() => [
    { icon: 'pi pi-stopwatch', title: 'My hours this month', text: 'How many hours have I worked this month, and is there any overtime?' },
    { icon: 'pi pi-calendar-minus', title: 'Plan some leave', text: 'How many leave days do I have left, and who else is away soon?' },
    office.workspace.payroll?.enabled && { icon: 'pi pi-wallet', title: 'My last payslip', text: 'What was my last payslip, and what came off it?' },
    office.workspace.supplies?.enabled && { icon: 'pi pi-shopping-bag', title: 'Order supplies', text: 'I need some office supplies. What do people usually ask for?' },
    office.workspace.assets?.enabled && office.workspace.assets.mine > 0 && { icon: 'pi pi-box', title: 'My items', text: 'Which items of the company do I have, and is anything out for repair?' },
    office.hr('letters') && { icon: 'pi pi-file-edit', title: 'Ask for a letter', text: 'Which letters can I ask HR for, and how are my earlier requests doing?' },
    office.approvals?.shown && { icon: 'pi pi-inbox', title: 'Waiting for me', text: 'What is waiting for my decision, and what have I been told that I have not read?' },
    office.can('attendance.view')
        ? { icon: 'pi pi-users', title: 'Who is in today', text: 'Who is in today, who is on leave, and who has not checked in?' }
        : { icon: 'pi pi-calendar', title: 'Next holidays', text: 'Which holidays are coming up, and which days is the office open this week?' },
    { icon: 'pi pi-send', title: 'Write a message', text: 'Help me write a short message to #general that I will be out this afternoon.' },
].filter(Boolean).slice(0, 6));

// An answer that another tab is waiting for, or that was being written when this page was reloaded.
const poll = createPoll(() => assistant.refresh(), ({ hidden }) => (hidden || !assistant.writtenElsewhere ? null : 3000));
watch(() => assistant.writtenElsewhere, () => poll.retime());

let resize = null;

onMounted(() => {
    assistant.enter(office.slug);
    poll.start();
    resize = new ResizeObserver(() => { if (atEnd.value) toEnd(); });
    resize.observe(inner.value);
    assistant.loadList().catch(fail);
});

onUnmounted(() => {
    poll.stop();
    resize?.disconnect();
});

/** Shows a conversation, or an empty one. An answer that is on its way to an empty one stays. */
async function show(conversation = null) {
    problem.value = '';
    atEnd.value = true;
    if (!conversation) {
        if (!assistant.writingHere) assistant.startNew();
        return;
    }

    loading.value = assistant.ref !== conversation;
    try {
        await assistant.open(conversation);
    } catch (error) {
        if (assistant.ref !== conversation) return;
        if (error?.response?.status === 404) {
            assistant.startNew();
            emit('gone');
            toast.add({ severity: 'warn', summary: ASSISTANT, detail: 'That chat is no longer there.', life: 3200 });
        } else {
            fail(error);
        }
    } finally {
        loading.value = false;
        poll.retime();
        nextTick(toEnd);
    }
}

function fail(error) {
    problem.value = errorText(error, `Could not reach ${ASSISTANT}.`);
}

/** Not on a touch screen: the keyboard would cover half of what was opened. */
function focus() {
    nextTick(() => { if (!touch) field.value?.focus(); });
}

defineExpose({ show, focus });

async function send(text = assistant.draft) {
    const question = text.trim();
    // While a chat loads, what is asked would be lost under it.
    if (!question || loading.value || assistant.writing || assistant.writtenElsewhere || usedUp.value) return;

    problem.value = '';
    assistant.draft = '';
    atEnd.value = true;
    nextTick(toEnd);
    try {
        await assistant.ask(question);
    } catch (error) {
        // Not taken: what they wrote is theirs to send again.
        if (!assistant.draft) assistant.draft = question;
        problem.value = error.message;
        const status = error.cause?.response?.status;
        if (status === 429) assistant.loadList().catch(() => {});
        // Turned off meanwhile: this takes the page out of the menu.
        if (status === 403) office.refreshMembers().catch(() => {});
    }
}

function onEnter(event) {
    if (touch || event.shiftKey || event.isComposing) return;
    event.preventDefault();
    if (canSend.value) send();
}

/** The question an answer that failed was for. */
function retry(index) {
    const question = assistant.messages[index - 1];
    if (question?.role === 'user') send(question.text);
}

async function copy(text) {
    try {
        await navigator.clipboard.writeText(text);
        toast.add({ severity: 'success', summary: 'Copied', life: 1600 });
    } catch {
        toast.add({ severity: 'warn', summary: 'Could not copy', life: 2600 });
    }
}

function onScroll() {
    const box = scroller.value;
    // The last scroll can arrive after the page is gone.
    if (!box) return;
    atEnd.value = box.scrollHeight - box.scrollTop - box.clientHeight < 80;
}

/** An empty chat has no newest message: it is read from the top. */
function toEnd() {
    if (scroller.value && !empty.value) scroller.value.scrollTop = scroller.value.scrollHeight;
}

// A new chat after a long one would otherwise begin where the long one was scrolled to.
watch(empty, (now) => { if (now && scroller.value) scroller.value.scrollTop = 0; }, { flush: 'post' });
</script>

<template>
    <div class="chat" :class="{ compact }">
        <div ref="scroller" class="scroll" @scroll.passive="onScroll">
            <div ref="inner" class="talk" :class="{ empty }" :aria-busy="assistant.writingHere || loading">
                <div v-if="loading" class="line" aria-label="Loading"><Skeleton class="face" width="34px" height="34px" border-radius="50%" /><div class="said"><Skeleton width="30%" height="13px" /><Skeleton height="13px" /><Skeleton width="70%" height="13px" /></div></div>

                <div v-else-if="empty" class="start">
                    <!-- Tock before the first question: a light that turns to the pointer. -->
                    <div class="orb" aria-hidden="true"><Orb v-if="!ui.still" :key="tint['--canvas']" :colors="[tint['--orb-1'], tint['--orb-2'], tint['--orb-3']]" :background-color="tint['--canvas']" :hover-intensity="0.7" :speed="0.6" :click-pulse="false" /><i class="tock-icon" /></div>
                    <h2>Ask {{ ASSISTANT }}</h2>
                    <p>It looks up your hours, leave, people, schedule and whatever else your company uses here, and can prepare small jobs for you. You confirm every change before it happens.</p>
                    <ul class="rows">
                        <li v-for="idea in ideas" :key="idea.title">
                            <button type="button" class="row-link" :disabled="Boolean(assistant.writing) || usedUp" @click="send(idea.text)">
                                <i :class="idea.icon" aria-hidden="true" />
                                <span class="two-lines"><strong>{{ idea.title }}</strong><small>{{ idea.text }}</small></span>
                            </button>
                        </li>
                    </ul>
                </div>

                <template v-for="(message, index) in assistant.messages" v-else :key="message.id">
                    <div v-if="message.role === 'user'" class="line">
                        <PersonAvatar :person="auth.user" />
                        <div class="said"><strong class="by">{{ auth.user.name }}</strong><p class="asked">{{ message.text }}</p></div>
                    </div>
                    <article v-else class="line" aria-label="Answer">
                        <span class="tock-face" aria-hidden="true"><i class="tock-icon" /></span>
                        <div class="said">
                            <strong class="by">{{ ASSISTANT }}</strong>
                            <div v-if="message.steps.length" class="steps-line">
                                <i class="pi pi-search" aria-hidden="true" />
                                <ul aria-label="Looked up for this answer"><li v-for="step in message.steps" :key="step">{{ step }}</li></ul>
                            </div>
                            <AssistantText v-if="message.text" :text="message.text" />
                            <p v-if="message.status === 'writing'" class="busy"><i class="pi pi-spin pi-spinner" aria-hidden="true" /> {{ message.text ? 'Working on it' : 'Thinking' }}</p>
                            <AssistantSlip v-for="action in message.actions" :key="action.ref" :action="action" />
                            <p v-if="message.status === 'stopped'" class="muted">You stopped this answer.</p>
                            <UiNotice v-if="message.status === 'failed'" tone="danger" role="alert">
                                {{ message.problem || 'This answer was not finished.' }}
                                <template v-if="index === assistant.messages.length - 1" #end><Button label="Try again" size="small" severity="secondary" :disabled="usedUp" @click="retry(index)" /></template>
                            </UiNotice>
                            <button v-if="message.text && message.status !== 'writing'" type="button" class="icon-btn tiny" aria-label="Copy answer" v-tooltip.top="'Copy'" @click="copy(message.text)"><i class="pi pi-copy" aria-hidden="true" /></button>
                        </div>
                    </article>
                </template>
                <span class="sr-only" role="status">{{ assistant.writingHere ? `${ASSISTANT} is answering.` : assistant.messages.length ? 'The answer is ready.' : '' }}</span>
            </div>
        </div>

        <div class="dock composer-dock">
            <UiNotice v-if="assistant.writing && !assistant.writingHere">Your last question is still being answered. Wait for it, or stop it to ask something here.</UiNotice>
            <UiNotice v-if="problem" tone="danger" role="alert">{{ problem }}</UiNotice>
            <UiNotice v-if="usedUp" tone="warn">You have used all your messages for today. You can ask again tomorrow.</UiNotice>
            <form class="field-box" @submit.prevent="send()">
                <textarea
                    ref="field"
                    v-model="assistant.draft"
                    rows="1"
                    :maxlength="LONGEST"
                    :placeholder="`Ask ${ASSISTANT}`"
                    :disabled="usedUp"
                    :aria-label="`Message to ${ASSISTANT}`"
                    aria-describedby="assistant-privacy"
                    @keydown.enter="onEnter"
                />
                <div class="under">
                    <span v-if="assistant.leftToday !== null && assistant.leftToday <= 10 && !usedUp" class="muted">{{ assistant.leftToday }} left today</span>
                    <Button v-if="assistant.writing" type="button" label="Stop" icon="pi pi-stop" severity="secondary" @click="assistant.stop()" />
                    <Button v-else type="submit" label="Send" icon="pi pi-send" :disabled="!canSend" />
                </div>
            </form>
            <p id="assistant-privacy" class="fine">{{ setup.provider }} {{ setup.model }}. What you write here and what is looked up for it goes to {{ setup.company }}. {{ ASSISTANT }} cannot read your SmackChat messages.</p>
        </div>
    </div>
</template>

<style scoped>
.chat {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
    --pad: var(--edge);
}

.chat.compact { --pad: 16px; }

.scroll {
    position: relative;
    flex: 1;
    min-height: 0;
    overflow: auto;
    scrollbar-width: thin;
    scrollbar-color: var(--line-strong) transparent;
}

.talk {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    align-content: start;
    gap: 20px;
    padding: 20px var(--pad) 24px;
}

.line {
    display: flex;
    gap: 12px;
    min-width: 0;
    max-width: 800px;
}

.line > .p-avatar.p-component,
.tock-face {
    width: 34px;
    height: 34px;
}

.tock-face {
    display: grid;
    flex: none;
    place-items: center;
    border-radius: 36%;
    background: var(--pine);
    color: var(--lumen);
    font-size: 16px;
}

.face.p-skeleton.p-component { flex: none; }
.compact .line { gap: 10px; }

.compact .line > .p-avatar.p-component,
.compact .tock-face {
    width: 28px;
    height: 28px;
    font-size: var(--type-xs);
}

.compact .tock-face { font-size: 14px; }

.said {
    display: grid;
    flex: 1;
    grid-template-columns: minmax(0, 1fr);
    align-content: start;
    justify-items: start;
    gap: 8px;
    min-width: 0;
}

.said > .notice { width: 100%; }
.by + .notice { margin-top: 6px; }

.by {
    margin-bottom: -6px;
    color: var(--ink);
    line-height: 1.5;
}

.asked {
    font-size: var(--type-md);
    line-height: 1.5;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}

.steps-line {
    display: flex;
    gap: 7px;
    color: var(--muted);
}

.steps-line .pi {
    margin-top: 2px;
    font-size: 14px;
}

.steps-line ul {
    margin: 0;
    padding: 0;
    list-style: none;
}

.steps-line li { display: inline; }
.steps-line li:not(:last-child)::after { content: ", "; }

.busy {
    display: flex;
    align-items: center;
    gap: 7px;
    color: var(--muted);
}

.busy .pi { font-size: 14px; }

.icon-btn.tiny { margin-left: -5px; }

/* Nothing asked yet: what it is for, and questions to begin with. */
.talk.empty { min-height: 100%; align-content: safe center; }

.start {
    width: min(100%, 720px);
    margin-inline: auto;
    text-align: center;
}

.orb {
    position: relative;
    display: grid;
    place-items: center;
    width: 172px;
    height: 172px;
    margin: 0 auto 10px;
}

.orb :deep(.orb-container) { position: absolute; inset: 0; }
.orb .tock-icon { position: relative; color: var(--ink); font-size: 40px; pointer-events: none; }
.compact .orb { width: 120px; height: 120px; }
.compact .orb .tock-icon { font-size: 28px; }

.start h2 {
    font-size: 30px;
    letter-spacing: -0.04em;
    line-height: 1.15;
}

.compact .start h2 { font-size: var(--type-2xl); }

.start p {
    max-width: 56ch;
    margin: 8px auto 26px;
    color: var(--muted);
    line-height: 1.55;
    text-wrap: balance;
}

.start ul {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(min(100%, 260px), 1fr));
    gap: 10px;
    margin: 0;
    padding: 0;
    list-style: none;
    text-align: left;
}

.start li { border: 0; }

.start .row-link {
    align-items: flex-start;
    height: 100%;
    padding: 14px 16px;
    border-radius: var(--radius-md);
    background: var(--surface-2);
}

.start .row-link:hover:enabled { background: var(--primary-soft); }
.start .row-link > .pi { margin-top: 1px; color: var(--primary); }
.start .row-link small { white-space: normal; }

.start .row-link:disabled {
    opacity: 0.55;
    cursor: default;
}

.dock {
    display: grid;
    flex: none;
    grid-template-columns: minmax(0, 1fr);
    gap: 8px;
    padding: 0 var(--pad) calc(14px + env(safe-area-inset-bottom));
}

.field-box {
    border: 1px solid var(--line-strong);
    border-radius: 20px;
    background: var(--surface);
    box-shadow: var(--rest);
    transition: border-color var(--motion-fast) ease, box-shadow var(--motion-fast) ease;
}

.field-box:focus-within {
    border-color: color-mix(in srgb, var(--primary) 70%, transparent);
    box-shadow: 0 0 0 4px var(--primary-soft);
}

textarea {
    display: block;
    width: 100%;
    max-height: 32dvh;
    padding: 14px 18px 4px;
    border: 0;
    outline: 0;
    background: none;
    color: var(--text);
    font-size: var(--type-md);
    line-height: 1.5;
    resize: none;
    field-sizing: content;
}

textarea::placeholder {
    color: var(--muted);
    opacity: 1;
}

.under {
    display: flex;
    align-items: center;
    justify-content: flex-end;
    gap: 12px;
    padding: 4px 8px 8px;
}

.under .p-button.p-component { border-radius: 17px; padding-inline: 16px; }

@media (max-width: 700px) {
    /* Smaller text makes an iPhone zoom in on the field. */
    textarea { font-size: 16px; }
}
</style>
