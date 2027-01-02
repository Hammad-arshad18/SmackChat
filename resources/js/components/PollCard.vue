<script setup>
import { computed, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import { errorText } from '@/api';
import PollVoters from '@/components/PollVoters.vue';
import UiCount from '@/components/ui/UiCount.vue';
import { ballotOf, hasDoubles, leaders, MAX_OPTIONS, OPTION_LENGTH, press, share, withChoice } from '@/lib/ballot';
import { addPollOption, closePoll, votePoll } from '@/polls';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { formatClock, formatDay, isToday } from '@/time';
import { useToast } from '@/toast';

/** A poll in a chat: the question, a button for each option, and as much of the count as this person may see. */
const props = defineProps({
    message: { type: Object, required: true },
    canPost: { type: Boolean, default: false },
    /** Not sent yet. It takes the room it will have, or the chat would jump when it is sent. */
    preview: { type: Boolean, default: false },
});

const office = useOfficeStore();
const auth = useAuthStore();
const toast = useToast();
const confirm = useConfirm();
const id = useId();

/** What was pressed and is not answered yet. */
const wanted = ref(null);
let sending = false;
const namesOpen = ref(false);
const adding = ref('');
const busyAdding = ref(false);
/** Its time came while it was on the screen. The server says the result within a minute. */
const timeUp = ref(false);
let timer;

const known = computed(() => ballotOf(props.message));
const poll = computed(() => (wanted.value ? withChoice(known.value, wanted.value) : known.value));
const closed = computed(() => poll.value.closed || timeUp.value);
const chosen = computed(() => poll.value.options.filter((option) => option.mine).map((option) => option.key));
const full = computed(() => press(chosen.value, '', poll.value.max_choices) === null);
const ahead = computed(() => (closed.value && poll.value.results_shown ? leaders(poll.value) : []));
const canClose = computed(() => !props.preview && !closed.value && (props.message.user?.id === auth.user.id || office.can('chat.moderate')));
const canAdd = computed(() => (props.canPost || props.preview) && !closed.value && poll.value.allow_add && poll.value.options.length < MAX_OPTIONS);
const doubled = computed(() => hasDoubles([...poll.value.options.map((option) => option.text), adding.value]));

const rule = computed(() => {
    const { max_choices: most } = poll.value;
    // The round marks say that it is one.
    if (most === 1) return '';

    return most ? `choose up to ${most}` : 'choose any number';
});
const turnout = computed(() => {
    const { voters } = poll.value;
    const channel = office.channels.find((item) => item.id === props.message.channel_id);
    const people = channel?.type === 'public' ? office.members.length : channel?.member_ids?.length || 0;

    // Someone who voted may have left since.
    return people >= voters && people ? `${voters} of ${people} voted` : `${voters} voted`;
});
const ending = computed(() => {
    if (closed.value) return 'closed';
    const at = poll.value.closes_at;
    if (!at) return '';

    return `closes ${isToday(at) ? '' : `${formatDay(at)} `}at ${formatClock(at)}`;
});
const facts = computed(() => [turnout.value, rule.value, poll.value.anonymous && 'anonymous', ending.value].filter(Boolean).join(', '));
const waiting = computed(() => {
    if (poll.value.results_shown) return '';
    if (closed.value) return 'Counting the votes…';

    return poll.value.results === 'voted' ? 'You see the results after you vote.' : 'You see the results when the poll closes.';
});

function nameOf(userId) {
    return userId === auth.user.id ? 'you' : office.members.find((person) => person.id === userId)?.name || 'someone who left';
}

function countOf(option) {
    return `${option.votes} ${option.votes === 1 ? 'vote' : 'votes'}, ${share(option.votes, poll.value.voters)}%`;
}

function choose(option) {
    if (props.preview || closed.value) return;
    const next = press(chosen.value, option.key, poll.value.max_choices);
    if (!next) return;
    wanted.value = next;
    send();
}

/** One request at a time, always with the last choice: two that overtake each other could swap. */
async function send() {
    if (sending) return;
    sending = true;
    while (wanted.value) {
        const keys = wanted.value;
        try {
            await votePoll(office, auth.user.id, props.message, keys);
        } catch (error) {
            wanted.value = null;
            toast.add({ severity: 'error', summary: 'Your vote was not counted', detail: errorText(error), life: 4000 });
        }
        if (wanted.value === keys) wanted.value = null;
    }
    sending = false;
}

async function add() {
    if (!adding.value.trim() || doubled.value || busyAdding.value) return;
    busyAdding.value = true;
    try {
        await addPollOption(office, auth.user.id, props.message, adding.value);
        adding.value = '';
    } catch (error) {
        toast.add({ severity: 'error', summary: 'The option was not added', detail: errorText(error), life: 4000 });
    } finally {
        busyAdding.value = false;
    }
}

function askToClose() {
    confirm.require({
        message: 'Nobody can vote after this, and it cannot be opened again. Everyone in the channel sees the result.',
        header: 'Close this poll',
        rejectProps: { label: 'Cancel', severity: 'secondary' },
        acceptProps: { label: 'Close poll' },
        accept: async () => {
            try {
                await closePoll(office, auth.user.id, props.message);
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Poll', detail: errorText(error), life: 4000 });
            }
        },
    });
}

watch(() => known.value.closes_at, (at) => {
    clearTimeout(timer);
    const left = at ? new Date(at) - Date.now() : null;
    timeUp.value = left !== null && left <= 0;
    // A browser runs a timer of more than 24 days at once.
    if (left > 0 && left < 2 ** 31) timer = setTimeout(() => { timeUp.value = true; }, left);
}, { immediate: true });
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <section class="poll" :class="{ closed }" :aria-labelledby="`${id}-kind ${id}-question`">
        <span :id="`${id}-kind`" class="sr-only">Poll</span>
        <h3 :id="`${id}-question`">{{ poll.question }}</h3>

        <ul class="poll-options" :aria-labelledby="`${id}-question`">
            <li v-for="option in poll.options" :key="option.key">
                <button
                    type="button"
                    class="poll-option"
                    :class="{ chosen: option.mine, ahead: ahead.includes(option.key), several: poll.max_choices !== 1 }"
                    :aria-pressed="option.mine"
                    :disabled="preview || closed || (full && !option.mine)"
                    :title="poll.results_shown ? countOf(option) : undefined"
                    @click="choose(option)"
                >
                    <span v-if="poll.results_shown" class="poll-bar" :style="{ width: `${share(option.votes, poll.voters)}%` }" />
                    <span class="poll-mark"><i v-if="option.mine && poll.max_choices !== 1" class="pi pi-check" aria-hidden="true" /></span>
                    <span class="poll-text">
                        {{ option.text || 'This option cannot be read on this device.' }}
                        <small v-if="option.added_by">Added by {{ nameOf(option.added_by) }}</small>
                    </span>
                    <template v-if="poll.results_shown">
                        <span class="poll-share" aria-hidden="true">{{ share(option.votes, poll.voters) }}%</span>
                        <span class="poll-count" aria-hidden="true"><UiCount :value="option.votes" /></span>
                        <span class="sr-only">{{ countOf(option) }}{{ ahead.includes(option.key) ? ', most votes' : '' }}</span>
                    </template>
                </button>
            </li>
        </ul>

        <form v-if="canAdd" class="poll-add" @submit.prevent="add">
            <InputText v-model="adding" :maxlength="OPTION_LENGTH" placeholder="Add an option" aria-label="Add an option" :invalid="doubled" :disabled="preview" fluid />
            <Button type="submit" icon="pi pi-plus" severity="secondary" aria-label="Add this option" :disabled="!adding.trim() || doubled" :loading="busyAdding" />
        </form>
        <p v-if="canAdd && doubled" class="poll-note danger-text" role="alert">That option is already there.</p>
        <p v-if="waiting" class="poll-note">{{ waiting }}</p>

        <footer class="poll-note poll-foot">
            <span>{{ facts }}</span>
            <button v-if="!poll.anonymous && poll.results_shown && poll.voters" type="button" class="text-link" @click="namesOpen = true">See who voted</button>
            <button v-if="canClose" type="button" class="text-link" @click="askToClose">Close poll</button>
        </footer>

        <PollVoters v-if="!preview" v-model:visible="namesOpen" :message="message" :poll="poll" />
    </section>
</template>

<style scoped>
.poll {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 10px;
    max-width: 490px;
    margin-top: 6px;
    padding: 14px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
    font-size: var(--type-base);
    line-height: 1.45;
}

h3 { overflow-wrap: anywhere; }

.poll-options {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.poll-option {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    min-height: 38px;
    padding: 7px 12px;
    overflow: hidden;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--ink);
    font-weight: 500;
    text-align: left;
    cursor: pointer;
    transition: border-color var(--motion-fast) ease;
}

.poll-option:hover:not(:disabled) { border-color: var(--faint); }
.poll-option:disabled { cursor: default; }
.poll-option.chosen { border-color: var(--primary); }
.poll-option > :not(.sr-only) { position: relative; }

.poll-option > .poll-bar {
    position: absolute;
    inset: 0 auto 0 0;
    background: var(--surface-3);
    transition: width var(--motion-slow) var(--curve-out);
}

.poll-option:is(.chosen, .ahead) > .poll-bar { background: var(--primary-fill); }

.poll-mark {
    display: grid;
    flex: none;
    place-items: center;
    width: 14px;
    height: 14px;
    border: 1.5px solid var(--faint);
    border-radius: 50%;
    background: var(--surface);
}

.chosen .poll-mark { border: 4px solid var(--primary); }
.several .poll-mark { border-radius: 3px; }

.several.chosen .poll-mark {
    border-width: 0;
    background: var(--primary);
    color: var(--on-primary);
}

.poll-mark .pi { font-size: 11px; }
/* It cannot be chosen any more. The words stay in line with the one that was. */
.closed .poll-option:not(.chosen) .poll-mark { visibility: hidden; }

.poll-text {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}

.poll-text small {
    display: block;
    color: var(--muted);
    font-weight: 400;
}

.poll-share { position: relative; flex: none; color: var(--muted); font-size: var(--type-sm); }
.ahead :is(.poll-text, .poll-count) { font-weight: 600; }

.poll-add {
    display: flex;
    gap: 6px;
}

.poll-note {
    color: var(--muted);
    font-size: var(--type-sm);
}

.poll-foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 14px;
}

@media (pointer: coarse) {
    .poll-option { min-height: 44px; }
    .poll-foot button { min-height: 32px; }
}

.reduce-motion .poll-bar { transition: none; }
</style>
