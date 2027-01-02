<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { useToast } from '@/toast';
import {
    ai,
    aiReadyBadge,
    clearCachedThreadSummary,
    initAiCapabilities,
    isDownloadRequired,
    prepareModel,
    readCachedThreadSummary,
    summarizeMessagesLocally,
    threadSummaryFingerprint,
    writeCachedThreadSummary,
} from '@/ai';
import api, { errorText } from '@/api';
import { deliverMessage, leaveConversation, openConversation } from '@/conversations';
import { plainText, revealMessage, sealDocument, searchMessages, sessionKey } from '@/e2e';
import ChannelPosting from '@/components/ChannelPosting.vue';
import Composer from '@/components/Composer.vue';
import EmojiPicker from '@/components/EmojiPicker.vue';
import MessageAttachments from '@/components/MessageAttachments.vue';
import MessageBody from '@/components/MessageBody.vue';
import MessageReaders from '@/components/MessageReaders.vue';
import MessageRow from '@/components/MessageRow.vue';
import PendingMessage from '@/components/PendingMessage.vue';
import PollCard from '@/components/PollCard.vue';
import PollComposer from '@/components/PollComposer.vue';
import SummaryPick from '@/components/SummaryPick.vue';
import TimesheetSummary from '@/components/TimesheetSummary.vue';
import { dayAfter } from '@/lib/ahead';
import { ballotOf } from '@/lib/ballot';
import { isEmojiOnlyText } from '@/lib/emojis';
import { reportViewing } from '@/push';
import { createPoll } from '@/lib/poll';
import { receiptLabels } from '@/lib/receipts';
import { recapAsked, recapDays, recapHas, recapMoments } from '@/lib/recap';
import { useHistoryScroll } from '@/lib/scroll';
import { addUpTimesheets, readEntry } from '@/lib/timesheet';
import { discardMessage, retryMessage, sendMessage, usePending } from '@/outbox';
import { publishTyping, realtimeConnected, watchTyping, whenRealtime } from '@/realtime';
import { useAuthStore } from '@/stores/auth';
import { useCallStore } from '@/stores/calls';
import { useOfficeStore } from '@/stores/office';
import { formatClock, formatDay, isoDate, isoDateInZone, sameDay, timeAgo } from '@/time';

const props = defineProps({ channel: { type: String, required: true } });
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const auth = useAuthStore();
const calls = useCallStore();
const toast = useToast();
const confirm = useConfirm();

// This view belongs to one conversation for as long as it lives: `Shell` makes a new one for the next.
const slug = office.slug;

// What is loaded, and how it stays up to date, is in `lib/conversation.js`. This page draws it.
const chat = openConversation(office, props.channel, auth.user.id);
const history = chat.roots.state;
const messages = computed(() => history.items);
const thread = computed(() => chat.state.thread?.parent || null);
const threadHistory = computed(() => chat.state.thread?.timeline.state || null);
const replies = computed(() => threadHistory.value?.items || []);
/** False until the address was followed: to a message, a thread, or where reading stopped. */
const settled = ref(false);
/** The first message under the "New" line, and whether what is under it was read since. */
const unreadFrom = ref(null);
let unreadLineRead = false;
/** Messages that came while the person was further up. */
const fresh = ref(0);
let countedTo = 0;
const scroller = ref(null);
const threadScroller = ref(null);
const composerRef = ref(null);
const threadComposerRef = ref(null);
const typing = ref('');
const editing = ref(null);
const pollOpen = ref(false);
const detailsOpen = ref(false);
const searchOpen = ref(false);
const searchQuery = ref('');
const searchResults = ref([]);
const searchBusy = ref(false);
const focusedId = ref(null);
const savingChannel = ref(false);
const savingMembers = ref(false);
const memberIds = ref([]);
const savingPosting = ref(false);
const postingForm = reactive({ posting: 'everyone', poster_ids: [] });
const reactionTarget = ref(null);
const reactionPop = ref(null);
const readersPop = ref(null);
const readersFor = ref(null);
let readersOpener = null;
const channelForm = reactive({ topic: '', description: '' });
const arriving = ref(new Set());
const emojis = ['👍', '❤️', '😄', '🎉', '✅', '👀', '🚀', '🔥'];
const channelSummary = ref('');
const channelSummaryOpen = ref(true);
const channelSummaryBusy = ref(false);
/** How many messages it is of, and whether it quotes them. */
const channelSummaryRead = ref(null);
const channelSummaryTitle = ref('');
/** Of #timesheets: what people worked, added up. */
const timesheet = ref(null);
const summaryPick = ref(false);
const threadSummary = ref('');
const threadSummaryOpen = ref(true);
const threadSummaryBusy = ref(false);
const threadSummaryHidden = ref(false);
const threadSummaryFromCache = ref(false);
const threadSummaryCachedAt = ref(null);
const downloadConfirm = ref(false);
const downloadBusy = ref(false);
const pendingDownloadAction = ref(null);
let polling = true;
/** False once the person has moved on. Ask after every wait, before touching the address, the read marks or a listener. */
const here = () => polling && route.params.slug === slug && route.params.channel === props.channel;
// Ably brings new messages. This is for an office without it, and for what a lost line missed.
const poll = createPoll(catchUp, ({ hidden }) => {
    if (realtimeConnected()) return hidden ? null : 60000;

    return hidden ? 30000 : 8000;
});
let keyRetry;
let stopTyping = () => {};
let stopListening = () => {};
let typingTimer;
let searchTimer;
let searchToken = 0;
let focusTimer;
let channelSummaryRun = 0;
let threadSummaryRun = 0;
const arriveTimers = new Map();

const transcript = useHistoryScroll(scroller, () => chat.roots);
const threadScroll = useHistoryScroll(threadScroller, () => chat.state.thread?.timeline || null);

const current = computed(() => office.channels.find((item) => item.slug === props.channel));
// What is on its way. One the server already has can come back live before its own answer does.
const unsent = usePending(() => current.value?.id);
const unsentReplies = usePending(() => current.value?.id, () => thread.value?.id);
const pending = computed(() => unsent.value.filter((item) => !messages.value.some((message) => message.client_id === item.id)));
const pendingReplies = computed(() => unsentReplies.value.filter((item) => !replies.value.some((reply) => reply.client_id === item.id)));
const isDm = computed(() => current.value?.type === 'dm');
const receipts = computed(() => receiptLabels(chat.state.receipts, messages.value, auth.user.id, isDm.value));
/** In a direct message "Seen" already says who. */
const listsReaders = computed(() => !isDm.value && Boolean(chat.state.receipts?.seen.length));
// A private channel can keep sending for chosen people. The server decides and enforces it.
const canPost = computed(() => Boolean(current.value) && current.value.can_post !== false);
const cannotPost = computed(() => (current.value ? 'Only chosen people can send messages here. You can read and react.' : 'You can no longer open this conversation.'));
const narrow = window.matchMedia('(max-width: 1080px)');
// Calls are for two people. A channel has them only when the server allows it.
const hasCalls = computed(() => isDm.value || Boolean(office.workspace.calls?.channels && current.value && current.value.type !== 'attendance'));
const channelCall = computed(() => (hasCalls.value ? calls.callFor(current.value.id) : null));
// Starting a huddle rings everyone, so it goes with sending. Joining one does not.
const canHuddle = computed(() => hasCalls.value && (canPost.value || Boolean(channelCall.value)));
const canPoll = computed(() => ['public', 'private'].includes(current.value?.type) && !editing.value);
const callNoun = computed(() => (isDm.value ? 'call' : 'huddle'));
const mentionPeople = computed(() => {
    if (!current.value || current.value.type === 'public') {
        return office.members;
    }

    const ids = new Set(current.value.member_ids || []);
    return office.members.filter((person) => ids.has(person.id));
});
const channelMembers = computed(() => {
    if (!current.value) return [];

    if (current.value.type === 'public') {
        return office.members;
    }

    const ids = new Set(memberIds.value);
    return office.members.filter((person) => ids.has(person.id));
});
const canManageMembers = computed(() => current.value?.type === 'private' || (current.value?.type === 'attendance' && office.can('timesheets.manage')));
const canChoosePosters = computed(() => current.value?.type === 'private' && office.can('chat.moderate'));
const savedMembers = computed(() => office.members.filter((person) => current.value?.member_ids?.includes(person.id)));
const composerKey = computed(() => (editing.value ? `edit-${editing.value.id}-${editing.value.attempt || 0}` : `channel-${props.channel}`));
const composerPlaceholder = computed(() => `Message ${current.value?.label || ''}`);
const composerSubmit = computed(() => (editing.value ? 'Save changes' : 'Send'));
const isTimesheets = computed(() => current.value?.type === 'attendance');
/** The days of a chat go by the clock of this device, those of #timesheets by the company's. */
const recapToday = () => (isTimesheets.value ? isoDateInZone(office.workspace.timezone) : isoDate());
/** The day of the last message that can be summed up. Empty while the newest ones are not loaded. */
const newestDay = computed(() => {
    if (history.hasNewer) return '';
    // A day is posted when it is filed, which can be after later ones.
    if (isTimesheets.value) return messages.value.map((item) => readEntry(item)?.day || '').reduce((last, day) => (day > last ? day : last), '');
    const last = messages.value.findLast((item) => !item.system_type && messagePlainForAi(item));

    return last ? isoDate(new Date(last.created_at)) : '';
});
/** Where what is new begins: the line on the screen, or where it was when the person came. */
const newFrom = computed(() => unreadFrom.value || chat.state.firstUnreadId);
const threadHasSummaryMaterial = computed(() => replies.value.some((item) => messagePlainForAi(item)));
const threadAiMessages = computed(() => {
    if (!thread.value) {
        return [];
    }

    return [thread.value, ...replies.value]
        .filter((item) => messagePlainForAi(item))
        .map((item) => ({
            ...item,
            text: messagePlainForAi(item),
        }));
});
const channelAiMessages = computed(() => messages.value
    .slice(-60)
    .filter((item) => messagePlainForAi(item))
    .slice(-30)
    .map((item) => ({
        name: item.user?.name || (item.system_type ? 'System' : 'Someone'),
        text: messagePlainForAi(item),
    })));
const threadContextMessages = computed(() => threadAiMessages.value.slice(-30).map((item) => ({
    name: item.user?.name || (item.system_type ? 'System' : 'Someone'),
    text: item.text,
})));
const threadFingerprint = computed(() => threadSummaryFingerprint(threadAiMessages.value));
const showThreadSummaryCard = computed(() => (
    !threadSummaryHidden.value && (threadSummaryBusy.value || !!threadSummary.value)
));
const showThreadSummarizeCta = computed(() => {
    if (threadSummaryBusy.value || showThreadSummaryCard.value) {
        return false;
    }

    if (threadSummaryHidden.value && threadSummary.value) {
        return true;
    }

    return replies.value.length >= 3;
});
/** Not all of a long thread is loaded, so the server's count goes first. */
const replyCount = computed(() => Math.max(thread.value?.reply_count || 0, replies.value.filter((reply) => !reply.deleted).length));
const aiReady = computed(() => ai.engine !== 'unavailable');
const aiBadgeLabel = computed(() => aiReadyBadge());

function explainSummarizeUnavailable() {
    toast.add({
        severity: 'info',
        summary: 'On-device AI',
        detail: 'On-device summarization is not available in this browser. Nothing is sent to the server.',
        life: 4200,
    });
}

async function ensureSummaryReady(action) {
    try {
        await initAiCapabilities();
    } catch {
        explainSummarizeUnavailable();
        return false;
    }

    if (ai.engine === 'unavailable') {
        explainSummarizeUnavailable();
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

    pendingDownloadAction.value = action;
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
        const action = pendingDownloadAction.value;
        pendingDownloadAction.value = null;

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
    pendingDownloadAction.value = null;
    downloadConfirm.value = false;
}

watch(current, (channel) => {
    channelForm.topic = channel?.topic || '';
    channelForm.description = channel?.description || '';
    memberIds.value = [...(channel?.member_ids || [])];
}, { immediate: true });

// The channel list is fetched again and again; only a real change may replace what is being chosen.
watch(() => JSON.stringify([current.value?.id, current.value?.posting, current.value?.poster_ids]), () => {
    postingForm.posting = current.value?.posting || 'everyone';
    postingForm.poster_ids = [...(current.value?.poster_ids || [])];
}, { immediate: true });

watch([transcript.atEnd, () => Boolean(thread.value)], () => readNow());

watch(canPost, (allowed) => {
    if (!allowed) editing.value = null;
});

watch(() => [route.query.m, route.query.reply], async () => {
    if (!here() || !settled.value || !route.query.m || route.query.thread) {
        return;
    }

    await focusFromQuery().catch(() => {});
});

watch(() => route.query.thread, async (id) => {
    if (!here() || !settled.value) {
        return;
    }

    const next = queryToken(id);
    if ((thread.value?.ref || '') === next) {
        return;
    }

    if (!next) {
        chat.closeThread();
        return;
    }

    await restoreThread(next).catch(() => {});
});

watch([() => current.value?.id, thread], () => {
    reportViewing(current.value?.id ?? null, thread.value?.id ?? null, covered());
}, { immediate: true });

watch(searchQuery, (value) => {
    clearTimeout(searchTimer);
    const needle = value.trim();

    if (needle.length < 2) {
        searchToken += 1;
        searchResults.value = [];
        searchBusy.value = false;
        return;
    }

    searchBusy.value = true;
    const token = ++searchToken;
    searchTimer = setTimeout(async () => {
        try {
            const results = await searchMessages(office, needle, props.channel);
            if (token === searchToken) {
                searchResults.value = results;
            }
        } catch {
            if (token === searchToken) {
                searchResults.value = [];
            }
        } finally {
            if (token === searchToken) {
                searchBusy.value = false;
            }
        }
    }, 240);
});

function queryToken(value) {
    const token = Array.isArray(value) ? value[0] : value;

    return typeof token === 'string' && token.startsWith('v1.') ? token : '';
}

async function load() {
    settled.value = false;
    const threadToken = queryToken(route.query.thread);
    if ((route.query.thread && !threadToken) || (route.query.m && !queryToken(route.query.m)) || (route.query.reply && !queryToken(route.query.reply))) {
        const cleaned = { ...route.query };
        if (!threadToken) delete cleaned.thread;
        if (!queryToken(route.query.m)) delete cleaned.m;
        if (!queryToken(route.query.reply)) delete cleaned.reply;
        router.replace({ query: cleaned });
    }
    if ((thread.value?.ref || '') !== threadToken) chat.closeThread();
    const focusToken = queryToken(route.query.m) || threadToken;
    const kept = history.ready && (focusToken ? messages.value.some((message) => message.ref === focusToken) : !history.hasNewer);

    if (kept) {
        // Opened before: it is on the screen already, and what it missed follows. Offline it simply stays.
        await nextTick();
        transcript.toEnd();
        await chat.sync().catch((error) => {
            if (!history.ready) throw error;
        });
        chat.reopen();
    } else {
        const page = await chat.show(focusToken ? { focus: focusToken } : {});
        // More is unread than one page holds: start where reading stopped.
        if (here() && !focusToken && page?.first_unread_ref && !messages.value.some((message) => message.ref === page.first_unread_ref)) {
            await chat.show({ focus: page.first_unread_ref });
        }
    }
    if (!here()) return;
    unreadFrom.value = chat.state.firstUnreadId;
    unreadLineRead = false;
    countedTo = messages.value.at(-1)?.id || 0;
    settled.value = true;

    if (threadToken) {
        await restoreThread(threadToken);
    } else if (queryToken(route.query.m)) {
        await focusFromQuery();
    } else {
        await nextTick();
        const line = scroller.value?.querySelector('.unread-divider');
        if (line) transcript.toElement(line);
        else transcript.toEnd();
    }

    readNow();
    setupTyping();
    scheduleKeyRetry();
}

function syncThreadQuery(ref, history = 'replace') {
    const next = { ...route.query };
    delete next.m;
    delete next.reply;
    if (ref) {
        next.thread = ref;
    } else {
        delete next.thread;
    }

    const unchanged = String(route.query.thread || '') === String(next.thread || '')
        && !route.query.m
        && !route.query.reply;
    if (unchanged) {
        return;
    }

    const location = { query: next };
    if (history === 'push') {
        router.push(location);
    } else {
        router.replace(location);
    }
}

async function restoreThread(token) {
    let parent = messages.value.find((message) => message.ref === token && !message.parent_id);

    if (!parent && token) {
        await chat.show({ focus: token });
        if (!here()) return;
        parent = messages.value.find((message) => message.ref === token && !message.parent_id);
    }

    if (!parent) {
        syncThreadQuery(null);
        return;
    }

    await openThread(parent, { focus: false, history: 'replace' });
}

function closeThread() {
    chat.closeThread();
    resetThreadSummaryUi();
    syncThreadQuery(null);
}

function messagePlainForAi(message) {
    if (!message || message.deleted) {
        return '';
    }

    if (message.text?.trim()) {
        return message.text.trim();
    }

    if (message.document) {
        return plainText(message.document).trim();
    }

    return '';
}

function escapeHtml(value) {
    return String(value || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');
}

function formatAiMarkdown(value) {
    const escaped = escapeHtml(value).replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    const lines = escaped.split('\n');
    const html = [];
    let inList = false;

    for (const line of lines) {
        const bullet = line.match(/^\s*[-*•]\s+(.+)$/);
        if (bullet) {
            if (!inList) {
                html.push('<ul>');
                inList = true;
            }
            html.push(`<li>${bullet[1]}</li>`);
            continue;
        }

        if (inList) {
            html.push('</ul>');
            inList = false;
        }

        if (!line.trim()) {
            continue;
        }

        html.push(`<p>${line}</p>`);
    }

    if (inList) {
        html.push('</ul>');
    }

    return html.join('') || '<p></p>';
}

function dismissChannelSummary() {
    channelSummaryRun += 1;
    channelSummary.value = '';
    timesheet.value = null;
    channelSummaryBusy.value = false;
    channelSummaryOpen.value = true;
}

function resetThreadSummaryUi() {
    threadSummaryRun += 1;
    threadSummary.value = '';
    threadSummaryBusy.value = false;
    threadSummaryOpen.value = true;
    threadSummaryHidden.value = false;
    threadSummaryFromCache.value = false;
    threadSummaryCachedAt.value = null;
}

function dismissThreadSummary() {
    threadSummaryRun += 1;
    threadSummaryBusy.value = false;
    threadSummaryHidden.value = true;
}

function applyCachedThreadSummary(entry) {
    if (!entry?.text) {
        return false;
    }

    threadSummary.value = entry.text;
    threadSummaryOpen.value = true;
    threadSummaryHidden.value = false;
    threadSummaryFromCache.value = true;
    threadSummaryCachedAt.value = entry.savedAt || null;
    threadSummaryBusy.value = false;

    return true;
}

function restoreThreadSummaryFromCache() {
    if (!thread.value?.ref || !office.slug) {
        return false;
    }

    const fingerprint = threadFingerprint.value;
    if (!fingerprint) {
        return false;
    }

    const cached = readCachedThreadSummary(office.slug, thread.value.ref);
    if (!cached || cached.fingerprint !== fingerprint) {
        if (cached && cached.fingerprint !== fingerprint) {
            clearCachedThreadSummary(office.slug, thread.value.ref);
        }

        if (threadSummary.value && threadSummaryFromCache.value) {
            threadSummary.value = '';
            threadSummaryFromCache.value = false;
            threadSummaryCachedAt.value = null;
        }

        return false;
    }

    return applyCachedThreadSummary(cached);
}

watch(threadFingerprint, (fingerprint, previous) => {
    if (!thread.value?.ref) {
        return;
    }

    if (!fingerprint) {
        resetThreadSummaryUi();
        return;
    }

    if (restoreThreadSummaryFromCache()) {
        return;
    }

    if (previous && fingerprint !== previous && threadSummary.value) {
        // New or edited reply — drop the stale summary so we don't show outdated TL;DR
        threadSummary.value = '';
        threadSummaryFromCache.value = false;
        threadSummaryCachedAt.value = null;
        threadSummaryHidden.value = false;
        clearCachedThreadSummary(office.slug, thread.value.ref);
    }
});

/** When a message was written, for the AI to read. */
const summaryTime = (message) => (message.created_at ? new Intl.DateTimeFormat('en', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(new Date(message.created_at)) : '');
/** More than this is not read for one summary: the model has room for the newest part only. */
const SUMMARY_MESSAGES = 400;
const SUMMARY_TITLES = { new: 'New since you last read', today: 'Today', yesterday: 'Yesterday', week: 'Last 7 days' };
/** Says what the summary is of, so nobody takes it for the whole conversation. */
const channelSummaryNote = computed(() => {
    if (isTimesheets.value && !timesheet.value) return 'Added up without AI.';
    if (timesheet.value) return `Added up from ${timesheet.value.total.days === 1 ? '1 check-out' : `${timesheet.value.total.days} check-outs`}. No AI was used.`;
    const read = channelSummaryRead.value;
    if (!read) return '';
    const all = read.of > read.messages || read.more ? `the last ${read.messages} of ${read.more ? 'more than ' : ''}${read.of} messages` : read.messages === 1 ? '1 message' : `${read.messages} messages`;

    return `${read.quoted ? 'The messages that matter most, as they were written' : 'Made on this device'}, from ${all}. Not sent anywhere.`;
});

/** Someone asked in words. When they named a period that has something in it there is nothing to choose. */
function askSummary(words = '') {
    const choice = recapAsked(words);
    if (choice && (choice !== 'new' || newFrom.value) && recapHas(choice, recapToday(), newestDay.value)) summarizeChannel(choice);
    else summaryPick.value = true;
}

/** The messages of a period, also those that are not on the screen. */
function readPeriod(days, stopped) {
    const limits = { stopped, most: isTimesheets.value ? undefined : SUMMARY_MESSAGES };
    if (!days) return chat.period({ from_id: newFrom.value }, limits);
    if (!isTimesheets.value) return chat.period(recapMoments(days), limits);

    // A day is posted when it is filed: at check-out, in the night after it by a machine, or weeks later when a
    // missing check-out was put right. Which day each post is of is in the post.
    return chat.period(recapMoments({ from: dayAfter(days.from, -1), to: dayAfter(days.to, 31) }), limits);
}

async function summarizeChannel(choice, date = '') {
    if (channelSummaryBusy.value) {
        return;
    }

    // Adding up needs no model.
    if (!isTimesheets.value && !(await ensureSummaryReady(() => summarizeChannel(choice, date)))) {
        return;
    }

    dismissChannelSummary();
    const token = channelSummaryRun;
    const days = recapDays(choice, recapToday(), date);
    channelSummaryRead.value = null;
    channelSummaryTitle.value = SUMMARY_TITLES[choice] || formatDay(date);
    channelSummaryBusy.value = true;
    const nothing = () => toast.add({ severity: 'info', summary: 'Nothing to summarize', detail: `${isTimesheets.value ? 'No check-outs were posted' : 'There are no messages to read'} (${channelSummaryTitle.value}).`, life: 3500 });

    try {
        const { messages: found, more } = await readPeriod(days, () => token !== channelSummaryRun);
        if (token !== channelSummaryRun) return;

        if (isTimesheets.value) {
            const sheet = addUpTimesheets(found, days || {});
            if (sheet.people.length) timesheet.value = sheet;
            else nothing();

            return;
        }

        const result = await summarizeMessagesLocally(
            found.filter((item) => messagePlainForAi(item)).map((item) => ({ ...item, text: messagePlainForAi(item) })),
            { when: summaryTime },
            {
                onRead: (read) => { if (token === channelSummaryRun) channelSummaryRead.value = { ...read, more }; },
                onChunk: (chunk) => {
                    if (token === channelSummaryRun) {
                        channelSummary.value = chunk;
                    }
                },
            },
        );
        if (token !== channelSummaryRun) return;

        channelSummary.value = result;
        if (!result) nothing();
    } catch (error) {
        if (token !== channelSummaryRun) return;
        channelSummary.value = '';
        toast.add({ severity: 'warn', summary: 'No summary this time', detail: errorText(error, 'Could not summarize this conversation.'), life: 3500 });
    } finally {
        if (token === channelSummaryRun) {
            channelSummaryBusy.value = false;
        }
    }
}

async function summarizeThread({ force = false } = {}) {
    if (threadSummaryBusy.value || !thread.value) {
        return;
    }

    const fingerprint = threadFingerprint.value;
    if (!force && restoreThreadSummaryFromCache()) {
        return;
    }

    if (!threadHasSummaryMaterial.value && !messagePlainForAi(thread.value)) {
        toast.add({
            severity: 'info',
            summary: 'Summarize thread',
            detail: 'This thread does not have enough readable text yet.',
            life: 2800,
        });
        return;
    }

    if (!(await ensureSummaryReady(() => summarizeThread({ force })))) {
        return;
    }

    const token = ++threadSummaryRun;
    toast.loading('ai-summary', 'Summarizing thread', 'On this device');
    threadSummaryBusy.value = true;
    threadSummaryOpen.value = true;
    threadSummaryHidden.value = false;
    threadSummaryFromCache.value = false;
    threadSummaryCachedAt.value = null;
    threadSummary.value = '';

    try {
        const result = await summarizeMessagesLocally(
            threadAiMessages.value,
            { when: summaryTime },
            {
                onChunk: (chunk) => {
                    if (token === threadSummaryRun) {
                        threadSummary.value = chunk;
                    }
                },
            },
        );

        if (token !== threadSummaryRun) {
            toast.dismiss('ai-summary');
            return;
        }

        threadSummary.value = result;
        toast.finish('ai-summary', { summary: 'Thread summarized', life: 1600 });
        if (result && fingerprint === threadFingerprint.value) {
            writeCachedThreadSummary(office.slug, thread.value.ref, result, fingerprint);
            threadSummaryFromCache.value = false;
            threadSummaryCachedAt.value = Date.now();
        }
    } catch (error) {
        if (token === threadSummaryRun) {
            threadSummary.value = '';
            toast.finish('ai-summary', {
                severity: 'warn',
                summary: 'On-device AI',
                detail: errorText(error, 'Could not summarize this thread locally.'),
                life: 3500,
            });
        } else {
            toast.dismiss('ai-summary');
        }
    } finally {
        if (token === threadSummaryRun) {
            threadSummaryBusy.value = false;
        }
    }
}

async function focusFromQuery() {
    const parentToken = queryToken(route.query.m);
    let parent = messages.value.find((message) => message.ref === parentToken);

    if (!parent && parentToken) {
        await chat.show({ focus: parentToken });
        if (!here()) return false;
        parent = messages.value.find((message) => message.ref === parentToken);
    }

    if (!parent) {
        return false;
    }

    const replyToken = queryToken(route.query.reply);
    if (replyToken) {
        await openThread(parent, { history: 'replace', reply: replyToken });
        const reply = replies.value.find((message) => message.ref === replyToken);

        return reply ? highlightMessage(reply.id) : false;
    }

    return highlightMessage(parent.id);
}

/** On a narrow screen an open thread lies over the conversation. */
function covered() {
    return Boolean(thread.value) && narrow.matches;
}

/** The newest message is really on the screen, and the person is looking at it. */
function reading() {
    return here() && settled.value && !covered() && document.visibilityState === 'visible' && document.hasFocus()
        && transcript.atEnd.value && !history.hasNewer;
}

/** `always` also for a reply, which is not in the conversation itself. */
function readNow({ always = false } = {}) {
    if (!reading()) return;
    fresh.value = 0;
    unreadLineRead = true;
    const news = chat.markRead();
    if (!news && !always && !current.value?.unread) return;
    if (current.value) current.value.unread = 0;
    if (firstRead) tellRead();
    // In a busy channel everyone who is looking would tell the server at the same moment, for each message.
    else readTimer ??= setTimeout(tellRead, 1500 + Math.random() * 2500);
    firstRead = false;
}

let firstRead = true;
let readTimer = null;

function tellRead() {
    clearTimeout(readTimer);
    readTimer = null;
    // Which message, so that one that came since does not count as seen.
    api.post(`/workspaces/${slug}/channels/${props.channel}/read`, { message_id: chat.readTo() || null }).catch(() => {});
}

const onLook = () => readNow();

async function jumpToLatest() {
    if (history.hasNewer) {
        try {
            await chat.show();
        } catch (error) {
            toast.add({ severity: 'error', summary: 'Conversation', detail: errorText(error), life: 3000 });
            return;
        }
        await nextTick();
        transcript.toEnd();
    } else {
        transcript.toEnd({ smooth: true });
    }
    readNow();
}

/** A message that was not here before, or one that belongs to a part that is not loaded. */
async function onArrival(message, result) {
    const theirs = message.user?.id !== auth.user.id && !message.deleted;

    if (message.parent_id) {
        if (thread.value?.id !== message.parent_id) return;
        if (theirs && result === 'added') markArriving(message.id);
        await nextTick();
        if (theirs) readNow({ always: true });
        return;
    }

    if (!settled.value || message.id <= countedTo) return;
    countedTo = message.id;
    if (!theirs) return;
    if (result === 'added') markArriving(message.id);

    if (!reading()) {
        if (!transcript.atEnd.value || history.hasNewer) fresh.value += 1;
        if (!unreadFrom.value || unreadLineRead) {
            unreadFrom.value = message.id;
            unreadLineRead = false;
        }
        return;
    }

    await nextTick();
    readNow();
}

function markArriving(id) {
    const next = new Set(arriving.value);
    next.add(id);
    arriving.value = next;
    clearTimeout(arriveTimers.get(id));
    arriveTimers.set(id, setTimeout(() => {
        const cleaned = new Set(arriving.value);
        cleaned.delete(id);
        arriving.value = cleaned;
        arriveTimers.delete(id);
    }, 700));
}

function canDelete(message) {
    if (!message || message.deleted || message.system_type) {
        return false;
    }

    return message.user?.id === auth.user.id || office.can('chat.moderate');
}

async function unlockLockedMessages() {
    // Nothing can open until this conversation's key is here.
    if (!current.value || !chat.locked() || !await sessionKey(office, current.value)) {
        return;
    }

    await chat.unlock();
}

let keyWait = 4000;

/** A teammate just shared keys. */
function onKeys() {
    keyWait = 4000;
    unlockLockedMessages().catch(() => {}).finally(scheduleKeyRetry);
}

/** The key can be hours away, so this asks less and less. `keys.shared` brings it at once. */
function scheduleKeyRetry() {
    clearTimeout(keyRetry);
    if (!polling || !chat.locked()) {
        keyWait = 4000;
        return;
    }

    keyRetry = setTimeout(async () => {
        try {
            await unlockLockedMessages();
        } catch {
            /* the next pass retries */
        }
        keyWait = Math.min(keyWait * 2, 120000);
        scheduleKeyRetry();
    }, keyWait);
}

/** The answer to something this person did here. */
async function absorb(payload) {
    if (payload?.message) {
        deliverMessage(office, auth.user.id, { ...payload, message: await revealMessage(office, payload.message) }, { own: true });
    }
}

const unsavedEdit = (id) => `smack.draft.edit-${id}`;

/** What was written the last time this message was edited, when that never got through. */
function unsaved(message) {
    try {
        return JSON.parse(localStorage.getItem(unsavedEdit(message.id)));
    } catch {
        return null;
    }
}

/** An edit waits for its answer. When it does not get through, the composer opens again with what was written. */
async function saveEdit(document) {
    const message = editing.value;
    editing.value = null;
    // Kept like a draft until the server has it: the person may leave, or the page may be loaded again.
    try {
        localStorage.setItem(unsavedEdit(message.id), JSON.stringify(document));
    } catch {
        /* private mode or full: it still opens again below */
    }

    try {
        const sealed = await sealDocument(office, current.value, document);
        const { data } = await api.patch(`/workspaces/${slug}/messages/${message.id}`, { sealed }, { timeout: 30000 });
        localStorage.removeItem(unsavedEdit(message.id));
        await absorb(data);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Your change was not saved', detail: `${errorText(error)} Edit the message again to find what you wrote.`, life: 6000 });
        if (here() && !editing.value) editing.value = { ...message, document, attempt: (message.attempt || 0) + 1 };
    }
}

async function send({ document, attachments }) {
    if (editing.value) {
        await saveEdit(document);
        return;
    }

    await post({ document, attachments });
}

/** A poll waits in the outbox like any other message. */
async function post(message) {
    sendMessage({ slug, channelId: current.value.id, label: current.value.label, ...message });
    unreadFrom.value = null;
    // Written while reading old messages: it belongs at the end, so go there.
    if (history.hasNewer) await chat.show().catch(() => {});
    await nextTick();
    transcript.toEnd();
}

async function sendReply({ document, attachments }) {
    if (!thread.value) return;
    const { timeline } = chat.state.thread;

    sendMessage({ slug, channelId: current.value.id, label: current.value.label, parentId: thread.value.id, document, attachments });
    if (timeline.state.hasNewer) await timeline.show().catch(() => {});
    await nextTick();
    threadScroll.toEnd();
}

/** `reply` is the token of a reply to open the thread at. Without it, a thread opens at its newest one. */
async function openThread(message, { focus = true, history: step = 'push', reply = '' } = {}) {
    if (!message?.id) {
        return;
    }

    editing.value = null;
    if (thread.value?.id !== message.id) {
        resetThreadSummaryUi();
    }
    const opening = chat.openThread(chat.roots.find(message.id) || message, reply ? { focus: reply } : {});
    syncThreadQuery(message.ref, step);

    try {
        await opening;
        await nextTick();
        if (!here() || thread.value?.id !== message.id) return;
        restoreThreadSummaryFromCache();
        if (!reply) threadScroll.toEnd();
        const row = document.getElementById(`msg-${message.id}`);
        if (row) transcript.toElement(row, { block: 'nearest' });
        if (focus) threadComposerRef.value?.focus();
        readNow({ always: true });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Thread', detail: errorText(error), life: 3000 });
    }
}

async function react(message, emoji) {
    try {
        const { data } = await api.post(`/workspaces/${slug}/messages/${message.id}/reactions`, { emoji });
        await absorb(data);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Reaction', detail: errorText(error), life: 3000 });
    }
}

function isEmojiOnly(message) {
    if (!message || message.deleted || message.poll || message.attachments?.length) {
        return false;
    }
    const text = message.text || (message.document ? plainText(message.document) : '');
    return isEmojiOnlyText(text);
}

function openReactions(event, message) {
    reactionTarget.value = message;
    reactionPop.value.toggle(event);
}

function openReaders(event, message) {
    readersFor.value = message.id;
    readersOpener = event.currentTarget;
    readersPop.value.toggle(event);
    // In a channel receipts are not told live, so look when someone asks.
    catchUp().catch(() => {});
}

/** Back to the button, unless the person went on to something else. */
function closedReaders() {
    if (document.activeElement === document.body) readersOpener?.focus();
}

function pickReaction(emoji) {
    if (!reactionTarget.value) return;
    reactionPop.value?.hide?.();
    react(reactionTarget.value, emoji);
}

function remove(message) {
    confirm.require({
        message: 'This removes the message for everyone in the conversation.',
        header: 'Delete message',
        icon: 'pi pi-trash',
        rejectProps: { label: 'Cancel', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            try {
                const { data } = await api.delete(`/workspaces/${slug}/messages/${message.id}`);
                await absorb(data);
            } catch (error) {
                toast.add({ severity: 'error', summary: 'Delete', detail: errorText(error), life: 3000 });
            }
        },
    });
}

async function copyMessage(message) {
    try {
        await navigator.clipboard.writeText(message.text || '');
        toast.add({ severity: 'success', summary: 'Copied', life: 1600 });
    } catch {
        toast.add({ severity: 'warn', summary: 'Could not copy', life: 2200 });
    }
}

function startEdit(message) {
    closeThread();
    editing.value = { ...message, document: unsaved(message) || message.document };
    nextTick(() => composerRef.value?.focus());
}

function cancelEdit() {
    localStorage.removeItem(unsavedEdit(editing.value.id));
    editing.value = null;
}

function stacked(message, index, list) {
    const previous = list[index - 1];
    if (!previous || message.system_type || previous.system_type || previous.deleted) {
        return false;
    }

    const gap = new Date(message.created_at) - new Date(previous.created_at);

    return previous.user?.id === message.user?.id
        && sameDay(previous.created_at, message.created_at)
        && gap < 5 * 60 * 1000;
}

/** Under a message of my own from just before, as it will be once it is sent. */
function stackedPending(item, index, list, before) {
    const asMessage = (entry) => ({ user: { id: auth.user.id }, created_at: entry.createdAt });

    return stacked(asMessage(item), 1, [index ? asMessage(list[index - 1]) : before]);
}

function showDay(message, index, list) {
    if (index === 0) return true;

    return !sameDay(list[index - 1].created_at, message.created_at);
}

function channelIcon(type) {
    if (type === 'dm') return 'pi pi-user';
    if (type === 'attendance') return 'pi pi-clipboard';
    if (type === 'private') return 'pi pi-lock';

    return 'pi pi-hashtag';
}

function subtitle() {
    if (isDm.value) return 'Only the two of you can read this conversation';
    if (current.value?.topic) return current.value.topic;
    if (current.value?.description) return current.value.description;

    return 'Start the conversation';
}

async function saveChannel() {
    savingChannel.value = true;
    try {
        await api.patch(`/workspaces/${slug}/channels/${props.channel}`, {
            topic: channelForm.topic,
            description: channelForm.description,
        });
        await office.refreshChannels();
        toast.add({ severity: 'success', summary: 'Conversation updated', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Conversation', detail: errorText(error), life: 3000 });
    } finally {
        savingChannel.value = false;
    }
}

async function saveMembers() {
    savingMembers.value = true;
    try {
        const { data } = await api.put(`/workspaces/${slug}/channels/${props.channel}/members`, {
            member_ids: memberIds.value,
        });
        memberIds.value = data.member_ids;
        await Promise.all([office.refreshChannels(), office.refreshMembers()]);
        toast.add({ severity: 'success', summary: 'Members updated', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Members', detail: errorText(error), life: 3000 });
    } finally {
        savingMembers.value = false;
    }
}

async function savePosting() {
    savingPosting.value = true;
    try {
        await api.put(`/workspaces/${slug}/channels/${props.channel}/posting`, postingForm);
        await office.refreshChannels();
        toast.add({ severity: 'success', summary: 'Who can send updated', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Who can send', detail: errorText(error), life: 3000 });
    } finally {
        savingPosting.value = false;
    }
}

function openSearch() {
    searchOpen.value = true;
    searchQuery.value = '';
    searchResults.value = [];
}

function startHuddle(kind = 'audio') {
    if (!canHuddle.value) {
        return;
    }

    calls.start(current.value, kind);
}

async function highlightMessage(id) {
    await nextTick();
    const element = document.getElementById(`msg-${id}`);

    if (!element) {
        return false;
    }

    (element.closest('.thread-scroll') ? threadScroll : transcript).toElement(element);
    focusedId.value = id;
    clearTimeout(focusTimer);
    focusTimer = setTimeout(() => { focusedId.value = null; }, 2600);

    return true;
}

async function goToResult(result) {
    searchOpen.value = false;
    const query = result.message.parent_ref
        ? { m: result.message.parent_ref, reply: result.message.ref }
        : { m: result.message.ref };
    const path = `/w/${office.slug}/c/${result.channel?.slug || props.channel}`;
    const dest = `${path}?${new URLSearchParams(query).toString()}`;

    if (route.fullPath === dest) {
        await focusFromQuery();
        return;
    }

    await (result.channel?.slug && result.channel.slug !== props.channel
        ? router.push({ path, query })
        : router.replace({ path, query }));
}

function prompt(text) {
    composerRef.value?.insertText(text);
}

let pollTimer = null;

/**
 * Someone voted on a poll whose count is not for everyone yet, so the event does not say it. Whoever
 * may see it asks, at different moments: everyone in the channel hears the same event.
 */
function onPollChanged(event) {
    const { event: name, message } = event.detail || {};
    if (name !== 'poll.changed' || pollTimer || message?.channel_id !== current.value?.id || message.poll?.results_shown) return;
    if (!chat.find(message.id)?.poll?.results_shown) return;
    pollTimer = setTimeout(() => {
        pollTimer = null;
        if (here()) catchUp().catch(() => {});
    }, 2000 + Math.random() * 6000);
}

function announceIncoming(message) {
    if (!message || message.user?.id === auth.user.id) {
        return;
    }

    window.dispatchEvent(new CustomEvent('smack-message', {
        detail: { event: 'message.created', message },
    }));
}

function setupTyping() {
    stopTyping();
    const channel = current.value;
    if (!channel) return;

    whenRealtime().then((connected) => {
        if (!connected || !here()) return;
        stopTyping();
        stopTyping = watchTyping(office.workspace.id, channel.id, (payload) => {
            if (Number(payload.user_id) === auth.user.id) return;
            typing.value = payload.name;
            clearTimeout(typingTimer);
            typingTimer = setTimeout(() => { typing.value = ''; }, 2600);
        });
    });
}

async function catchUp() {
    if (!settled.value) return load();

    const arrived = await chat.sync();
    arrived.forEach(announceIncoming);
    if (arrived.length) office.scheduleRefresh();
}

onMounted(async () => {
    // On-device AI stays hidden when this fails. The conversation does not wait for it.
    initAiCapabilities().catch(() => {});
    stopListening = chat.onArrival(onArrival);
    window.addEventListener('focus', onLook);
    document.addEventListener('visibilitychange', onLook);
    window.addEventListener('smack-keys', onKeys);
    window.addEventListener('smack-live', setupTyping);
    window.addEventListener('smack-message', onPollChanged);

    try {
        await load();
    } catch {
        /* the page says so and offers to try again */
    }

    if (polling) poll.start();
});

onBeforeUnmount(() => {
    channelSummaryRun += 1;
    threadSummaryRun += 1;
    reportViewing(null, null);
    polling = false;
    poll.stop();
    window.removeEventListener('smack-keys', onKeys);
    window.removeEventListener('smack-live', setupTyping);
    window.removeEventListener('smack-message', onPollChanged);
    clearTimeout(pollTimer);
    clearTimeout(keyRetry);
    clearTimeout(typingTimer);
    clearTimeout(searchTimer);
    clearTimeout(focusTimer);
    arriveTimers.forEach((timer) => clearTimeout(timer));
    arriveTimers.clear();
    stopTyping();
    stopListening();
    window.removeEventListener('focus', onLook);
    document.removeEventListener('visibilitychange', onLook);
    if (readTimer) tellRead();
    leaveConversation(chat);
});
</script>

<template>
    <div class="chat" :class="{ 'with-thread': thread }">
        <header class="chat-header">
            <div class="chat-identity">
                <PersonAvatar
                    v-if="isDm"
                    :person="current?.people?.[0]"
                    :name="current?.label"
                    size="large"
                />
                <span v-else class="chat-icon" :class="`type-${current?.type}`">
                    <i :class="channelIcon(current?.type)" />
                </span>
                <div class="chat-copy">
                    <div class="chat-title-line">
                        <h1>{{ current?.label || props.channel }}</h1>
                        <Tag v-if="current?.type === 'private'" value="Private" severity="secondary" />
                        <Tag v-if="current?.type === 'attendance'" value="Private ledger" severity="warn" />
                    </div>
                    <p>{{ subtitle() }}</p>
                </div>
            </div>

            <div class="chat-tools">
                <span v-if="aiBadgeLabel" class="ai-ready-badge chat-ai-badge">{{ aiBadgeLabel }}</span>
                <Tag
                    v-if="channelCall"
                    severity="success"
                    :value="`${isDm ? 'Call' : 'Huddle'} · ${channelCall.participants.length}`"
                    class="huddle-tag"
                />
                <Button
                    v-if="canHuddle"
                    icon="pi pi-phone"
                    text
                    rounded
                    :severity="channelCall ? 'success' : undefined"
                    :aria-label="channelCall ? `Join the ${callNoun}` : `Start an audio ${callNoun}`"
                    v-tooltip.bottom="channelCall ? `Join ${callNoun} · ${channelCall.participants.length} in` : `Start an audio ${callNoun}`"
                    @click="startHuddle(channelCall?.kind || 'audio')"
                />
                <Button
                    v-if="canHuddle"
                    icon="pi pi-video"
                    text
                    rounded
                    :aria-label="`Start a video ${callNoun}`"
                    v-tooltip.bottom="`Start a video ${callNoun}`"
                    @click="startHuddle('video')"
                />
                <Button
                    v-if="aiReady || isTimesheets"
                    icon="pi pi-sparkles"
                    text
                    rounded
                    :loading="channelSummaryBusy"
                    aria-label="Summarize"
                    v-tooltip.bottom="isTimesheets ? 'Summarize · added up, without AI' : aiBadgeLabel || 'Summarize · on-device'"
                    @click="askSummary()"
                />
                <Button icon="pi pi-search" text rounded aria-label="Search conversation" v-tooltip.bottom="'Search this conversation'" @click="openSearch" />
                <Button icon="pi pi-info-circle" text rounded aria-label="Conversation details" v-tooltip.bottom="'Details'" @click="detailsOpen = true" />
                <Tag
                    v-if="office.workspace.plan === 'standard'"
                    severity="secondary"
                    :value="`${office.workspace.retention_days}-day history`"
                    class="history-tag"
                />
                <Tag v-else severity="success" value="Forever archive" class="history-tag" />
            </div>
        </header>

        <div class="chat-body">
            <section ref="scroller" class="transcript" @scroll.passive="transcript.look">
                <div class="transcript-inner">
                    <div v-if="history.hasOlder && history.ready" class="history-edge">
                        <Button v-if="history.olderFailed" label="Load earlier messages" icon="pi pi-refresh" size="small" severity="secondary" outlined @click="chat.roots.older()" />
                        <i v-else class="pi pi-spin pi-spinner" role="status" aria-label="Loading earlier messages" />
                    </div>

                    <section
                        v-if="channelSummaryBusy || channelSummary || timesheet"
                        class="ai-summary-card channel-ai-summary"
                        :class="{ collapsed: !channelSummaryOpen && (channelSummary || timesheet) }"
                    >
                        <header class="ai-summary-head">
                            <div>
                                <p class="card-kicker">{{ isTimesheets ? 'Hours' : 'On-device AI · Private' }}</p>
                                <strong>{{ channelSummaryTitle }}</strong>
                                <small v-if="channelSummaryNote" class="ai-summary-meta">{{ channelSummaryNote }}</small>
                            </div>
                            <div class="ai-summary-actions">
                                <Button
                                    v-if="!channelSummaryBusy"
                                    icon="pi pi-calendar"
                                    text
                                    rounded
                                    size="small"
                                    aria-label="Choose another period"
                                    v-tooltip.top="'Choose another period'"
                                    @click="askSummary()"
                                />
                                <Button
                                    v-if="channelSummary || timesheet"
                                    :icon="channelSummaryOpen ? 'pi pi-chevron-up' : 'pi pi-chevron-down'"
                                    text
                                    rounded
                                    size="small"
                                    aria-label="Toggle summary"
                                    @click="channelSummaryOpen = !channelSummaryOpen"
                                />
                                <Button
                                    icon="pi pi-times"
                                    text
                                    rounded
                                    size="small"
                                    aria-label="Dismiss summary"
                                    @click="dismissChannelSummary"
                                />
                            </div>
                        </header>
                        <p v-if="ai.modelState === 'downloading'" class="ai-summary-progress">
                            {{ ai.downloadLabel }}
                        </p>
                        <p v-else-if="channelSummaryBusy && !channelSummary" class="ai-summary-progress">
                            {{ isTimesheets ? 'Adding up the check-outs.' : 'Reading the messages.' }}
                        </p>
                        <div v-if="timesheet && channelSummaryOpen" class="ai-summary-body">
                            <TimesheetSummary :sheet="timesheet" :attendance="`/w/${office.slug}/attendance`" />
                        </div>
                        <div
                            v-else-if="channelSummary && channelSummaryOpen"
                            class="ai-summary-body"
                            v-html="formatAiMarkdown(channelSummary)"
                        />
                    </section>

                    <div v-if="!history.ready && !history.failed" class="message-skeletons">
                        <Skeleton v-for="index in 5" :key="index" :height="index === 1 ? '4.2rem' : '3.2rem'" border-radius="16px" />
                    </div>

                    <div v-else-if="!history.ready" class="channel-empty" role="alert">
                        <h2>This conversation did not load</h2>
                        <p>Check your connection, then try again.</p>
                        <Button label="Try again" icon="pi pi-refresh" size="small" severity="secondary" @click="load().catch(() => {})" />
                    </div>

                    <div v-else-if="!messages.length && !pending.length" class="channel-empty">
                        <span class="empty-mark" :class="`type-${current?.type}`"><i :class="channelIcon(current?.type)" /></span>
                        <h2>{{ isDm ? `Say hi to ${current?.label}` : `Welcome to ${current?.label}` }}</h2>
                        <p>{{ current?.description || 'This is the very beginning. Make it useful.' }}</p>
                        <div v-if="canPost" class="prompt-chips">
                            <button type="button" @click="prompt('Hey team, here is what I am working on today: ')">Share an update</button>
                            <button type="button" @click="prompt('Quick question: ')">Ask a question</button>
                            <button type="button" @click="prompt('👋 Hello!')">Say hello</button>
                        </div>
                    </div>

                    <template v-for="(message, index) in messages" :key="message.id">
                        <div v-if="showDay(message, index, messages)" class="day-divider">
                            <span>{{ formatDay(message.created_at) }}</span>
                        </div>
                        <div v-if="message.id === unreadFrom" class="unread-divider" role="separator"><span>New</span></div>

                        <div
                            v-if="message.system_type === 'attendance'"
                            class="system-row"
                            :id="`msg-${message.id}`"
                        >
                            <Message severity="secondary" :closable="false" icon="pi pi-stopwatch">
                                {{ message.text }}
                            </Message>
                        </div>
                        <MessageRow
                            v-else
                            :message="message"
                            :mine="message.user?.id === auth.user.id"
                            :stacked="stacked(message, index, messages)"
                            :focused="focusedId === message.id"
                            :arriving="arriving.has(message.id)"
                            :emoji-only="isEmojiOnly(message)"
                            :can-post="canPost"
                            :can-delete="canDelete(message)"
                            :receipt="receipts[message.id]"
                            :has-readers="listsReaders && message.user?.id === auth.user.id && !message.system_type"
                            @readers="openReaders($event, message)"
                            @react="react(message, $event)"
                            @pick-reaction="openReactions($event, message)"
                            @thread="openThread(message)"
                            @copy="copyMessage(message)"
                            @edit="startEdit(message)"
                            @remove="remove(message)"
                        />
                    </template>

                    <div v-if="history.hasNewer" class="history-edge">
                        <Button v-if="history.newerFailed" label="Load later messages" icon="pi pi-refresh" size="small" severity="secondary" outlined @click="chat.roots.newer()" />
                        <i v-else class="pi pi-spin pi-spinner" role="status" aria-label="Loading later messages" />
                    </div>

                    <PendingMessage
                        v-for="(item, index) in pending"
                        :key="item.id"
                        :item="item"
                        :stacked="stackedPending(item, index, pending, messages.at(-1))"
                        :emoji-only="isEmojiOnly(item)"
                        @retry="retryMessage(item.id)"
                        @discard="discardMessage(item)"
                    />
                </div>

                <Transition name="jump">
                    <Button
                        v-if="(!transcript.atEnd.value || history.hasNewer) && messages.length"
                        icon="pi pi-arrow-down"
                        rounded
                        class="jump-latest"
                        :label="fresh ? `${fresh} new` : undefined"
                        :aria-label="fresh ? `Jump to latest, ${fresh} new` : 'Jump to latest'"
                        v-tooltip.left="'Jump to latest'"
                        @click="jumpToLatest"
                    />
                </Transition>
            </section>

            <footer class="composer-dock">
                <div v-if="typing && !thread" class="typing-line">
                    <span class="typing-dots"><i /><i /><i /></span>
                    <strong>{{ typing }}</strong> is typing…
                </div>
                <div v-if="editing" class="editing-line">
                    <i class="pi pi-pencil" />
                    <span>Editing a message</span>
                    <Button label="Cancel" link size="small" @click="cancelEdit" />
                </div>
                <p v-if="!canPost" class="composer-locked">
                    <i class="pi pi-lock" />
                    <span>{{ cannotPost }}</span>
                </p>
                <Composer
                    v-else
                    ref="composerRef"
                    :key="composerKey"
                    :placeholder="composerPlaceholder"
                    :members="mentionPeople"
                    :channel="props.channel"
                    :initial="editing?.document || null"
                    :allow-attachments="!editing"
                    :allow-poll="canPoll"
                    :submit-label="composerSubmit"
                    :draft-key="editing ? '' : `channel-${office.slug}-${props.channel}`"
                    :context-messages="channelAiMessages"
                    @send="send"
                    @poll="pollOpen = true"
                    @summarize="askSummary"
                    @typing="current && publishTyping(office.workspace.id, current.id, { user_id: auth.user.id, name: auth.user.name })"
                />
            </footer>

            <aside v-if="thread" class="thread-panel">
                <header class="thread-head">
                    <div>
                        <p class="card-kicker">Thread</p>
                        <h2>{{ current?.label || 'Conversation' }}</h2>
                    </div>
                    <div class="thread-head-actions">
                        <Button
                            v-if="replies.length >= 3"
                            icon="pi pi-sparkles"
                            text
                            rounded
                            size="small"
                            :loading="threadSummaryBusy"
                            :severity="showThreadSummaryCard ? 'secondary' : undefined"
                            aria-label="Summarize thread"
                            v-tooltip.bottom="aiBadgeLabel || (showThreadSummaryCard ? 'Refresh thread summary · on-device' : 'Summarize thread · on-device')"
                            @click="summarizeThread({ force: !!threadSummary })"
                        />
                        <Button icon="pi pi-times" text rounded aria-label="Close thread" @click="closeThread" />
                    </div>
                </header>

                <div ref="threadScroller" class="thread-scroll" @scroll.passive="threadScroll.look">
                    <div class="thread-inner">
                    <section
                        v-if="showThreadSummaryCard"
                        class="ai-summary-card thread-ai-summary"
                        :class="{ collapsed: !threadSummaryOpen && threadSummary }"
                    >
                        <header class="ai-summary-head">
                            <div>
                                <p class="card-kicker">On-device AI · Private</p>
                                <strong>Thread TL;DR</strong>
                                <small v-if="threadSummary && !threadSummaryBusy" class="ai-summary-meta">
                                    {{ threadSummaryFromCache ? 'Saved on this device' : 'Just generated' }}
                                    · stays until a new reply
                                </small>
                            </div>
                            <div class="ai-summary-actions">
                                <Button
                                    v-if="threadSummary && !threadSummaryBusy"
                                    icon="pi pi-refresh"
                                    text
                                    rounded
                                    size="small"
                                    aria-label="Refresh thread summary"
                                    v-tooltip.top="'Regenerate'"
                                    @click="summarizeThread({ force: true })"
                                />
                                <Button
                                    v-if="threadSummary"
                                    :icon="threadSummaryOpen ? 'pi pi-chevron-up' : 'pi pi-chevron-down'"
                                    text
                                    rounded
                                    size="small"
                                    aria-label="Toggle thread summary"
                                    @click="threadSummaryOpen = !threadSummaryOpen"
                                />
                                <Button
                                    icon="pi pi-times"
                                    text
                                    rounded
                                    size="small"
                                    aria-label="Hide thread summary"
                                    @click="dismissThreadSummary"
                                />
                            </div>
                        </header>
                        <p v-if="ai.modelState === 'downloading'" class="ai-summary-progress">
                            {{ ai.downloadLabel }}
                        </p>
                        <p v-else-if="threadSummaryBusy && !threadSummary" class="ai-summary-progress">
                            The thread notes will land in this card.
                        </p>
                        <div
                            v-if="threadSummary && threadSummaryOpen"
                            class="ai-summary-body"
                            v-html="formatAiMarkdown(threadSummary)"
                        />
                    </section>

                    <article class="thread-parent">
                        <div class="thread-parent-head">
                            <PersonAvatar :person="thread.user" color="#928875" />
                            <div><strong>{{ thread.user?.name }}</strong><time>{{ formatClock(thread.created_at) }}</time></div>
                        </div>
                        <div class="thread-parent-body" :class="{ 'is-emoji-only': isEmojiOnly(thread) }">
                            <PollCard v-if="ballotOf(thread)" :message="thread" :can-post="canPost" />
                            <MessageBody v-else-if="thread.document" :node="thread.document" />
                            <p v-else-if="thread.cipher === 'e2e'" class="locked-copy">Waiting for the conversation key on this device. Sign in again if you just opened a new browser.</p>
                            <MessageAttachments
                                v-if="thread.attachments?.length"
                                :items="thread.attachments"
                                :mine="thread.user?.id === auth.user.id"
                            />
                        </div>
                        <div v-if="thread.reactions?.length" class="msg-foot">
                            <button
                                v-for="reaction in thread.reactions"
                                :key="reaction.emoji"
                                type="button"
                                class="reaction"
                                :class="{ mine: reaction.mine }"
                                @click="react(thread, reaction.emoji)"
                            >
                                {{ reaction.emoji }} <span>{{ reaction.count }}</span>
                            </button>
                        </div>
                    </article>

                    <p v-if="threadHistory && !threadHistory.ready && !threadHistory.failed" class="thread-empty">Loading replies…</p>
                    <div v-else-if="threadHistory?.failed && !replies.length" class="thread-empty" role="alert">
                        <p>The replies did not load.</p>
                        <Button label="Try again" icon="pi pi-refresh" size="small" severity="secondary" @click="openThread(thread, { history: 'replace' })" />
                    </div>
                    <p v-else-if="!replies.length && !pendingReplies.length" class="thread-empty">No replies yet.</p>
                    <div v-else class="thread-replies-row">
                        <div class="thread-replies-label">
                            <span>{{ replyCount }} {{ replyCount === 1 ? 'reply' : 'replies' }}</span>
                        </div>
                        <button
                            v-if="showThreadSummarizeCta"
                            type="button"
                            class="thread-summarize-cta"
                            @click="summarizeThread()"
                        >
                            <i :class="threadSummaryHidden && threadSummary ? 'pi pi-eye' : 'pi pi-sparkles'" />
                            {{ threadSummaryHidden && threadSummary ? 'Show summary' : 'Summarize thread' }}
                        </button>
                    </div>

                    <div v-if="threadHistory?.hasOlder" class="history-edge">
                        <Button v-if="threadHistory.olderFailed" label="Load earlier replies" icon="pi pi-refresh" size="small" severity="secondary" outlined @click="chat.state.thread.timeline.older()" />
                        <i v-else class="pi pi-spin pi-spinner" role="status" aria-label="Loading earlier replies" />
                    </div>

                    <article
                        v-for="reply in replies"
                        :id="`msg-${reply.id}`"
                        :key="reply.id"
                        class="thread-reply"
                        :class="{
                            mine: reply.user?.id === auth.user.id,
                            deleted: reply.deleted,
                            focused: focusedId === reply.id,
                            arriving: arriving.has(reply.id),
                        }"
                    >
                        <PersonAvatar :person="reply.user" color="#928875" />
                        <div>
                            <div class="thread-reply-head">
                                <strong>{{ reply.user?.id === auth.user.id ? 'You' : reply.user?.name }}</strong>
                                <time>{{ formatClock(reply.created_at) }}</time>
                            </div>
                            <div class="thread-reply-body" :class="{ 'is-emoji-only': isEmojiOnly(reply) }">
                                <p v-if="reply.deleted" class="deleted-copy">This reply was deleted.</p>
                                <template v-else>
                                    <MessageBody v-if="reply.document" :node="reply.document" />
                                    <p v-else-if="reply.cipher === 'e2e'" class="locked-copy">Waiting for the conversation key on this device. Sign in again if you just opened a new browser.</p>
                                    <MessageAttachments
                                        v-if="reply.attachments?.length"
                                        :items="reply.attachments"
                                        :mine="reply.user?.id === auth.user.id"
                                    />
                                </template>
                                <div v-if="!reply.deleted" class="msg-tools thread-tools">
                                    <Button 
                                        icon="pi pi-face-smile"
                                        text
                                        rounded
                                        size="small"
                                        severity="secondary"
                                        aria-label="React"
                                        @click="openReactions($event, reply)"
                                    />
                                    <Button
                                        v-if="canDelete(reply)"
                                        icon="pi pi-trash"
                                        text
                                        rounded
                                        size="small"
                                        severity="danger"
                                        aria-label="Delete reply"
                                        @click="remove(reply)"
                                    />
                                </div>
                            </div>
                            <div v-if="reply.reactions?.length" class="msg-foot">
                                <button
                                    v-for="reaction in reply.reactions"
                                    :key="reaction.emoji"
                                    type="button"
                                    class="reaction"
                                    :class="{ mine: reaction.mine }"
                                    @click="react(reply, reaction.emoji)"
                                >
                                    {{ reaction.emoji }} <span>{{ reaction.count }}</span>
                                </button>
                            </div>
                        </div>
                    </article>
                    <div v-if="threadHistory?.hasNewer" class="history-edge">
                        <Button v-if="threadHistory.newerFailed" label="Load later replies" icon="pi pi-refresh" size="small" severity="secondary" outlined @click="chat.state.thread.timeline.newer()" />
                        <i v-else class="pi pi-spin pi-spinner" role="status" aria-label="Loading later replies" />
                    </div>

                    <PendingMessage
                        v-for="item in pendingReplies"
                        :key="item.id"
                        :item="item"
                        :emoji-only="isEmojiOnly(item)"
                        @retry="retryMessage(item.id)"
                        @discard="discardMessage(item)"
                    />
                    </div>
                </div>

                <footer class="thread-composer">
                    <div v-if="typing" class="typing-line">
                        <span class="typing-dots"><i /><i /><i /></span>
                        <strong>{{ typing }}</strong> is typing…
                    </div>
                    <p v-if="!canPost" class="composer-locked">
                        <i class="pi pi-lock" />
                        <span>{{ cannotPost }}</span>
                    </p>
                    <Composer
                        v-else
                        ref="threadComposerRef"
                        :key="`reply-${thread.id}`"
                        placeholder="Reply…"
                        submit-label="Reply"
                        :members="mentionPeople"
                        :channel="props.channel"
                        :draft-key="`reply-${office.slug}-${thread.id}`"
                        :context-messages="threadContextMessages"
                        @send="sendReply"
                        @summarize="summarizeThread()"
                        @typing="current && publishTyping(office.workspace.id, current.id, { user_id: auth.user.id, name: auth.user.name })"
                    />
                </footer>
            </aside>
        </div>

        <Popover ref="reactionPop">
            <EmojiPicker for-reactions @select="pickReaction" />
        </Popover>

        <Popover ref="readersPop" aria-label="Who has seen this" @hide="closedReaders">
            <MessageReaders v-if="readersFor" :receipts="chat.state.receipts" :message-id="readersFor" />
        </Popover>

        <PollComposer v-model:visible="pollOpen" :channel="current?.label" @send="post" />

        <Drawer v-model:visible="detailsOpen" position="right" class="details-drawer">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-info-circle" /></span>
                    <div><strong>Conversation details</strong><small>Context, people, and history.</small></div>
                </div>
            </template>

            <div v-if="current" class="details-body">
                <section class="details-hero">
                    <span class="empty-mark small" :class="`type-${current.type}`"><i :class="channelIcon(current.type)" /></span>
                    <div>
                        <h2>{{ current.label }}</h2>
                        <p>{{ current.type === 'attendance' ? 'Private attendance ledger' : current.type === 'dm' ? 'Direct message' : `${current.type} channel` }}</p>
                    </div>
                </section>

                <section v-if="canPost" class="detail-section">
                    <header><span>About</span></header>
                    <FloatLabel variant="on">
                        <InputText id="detail-topic" v-model="channelForm.topic" fluid />
                        <label for="detail-topic">Topic</label>
                    </FloatLabel>
                    <FloatLabel variant="on">
                        <Textarea id="detail-description" v-model="channelForm.description" rows="3" auto-resize fluid />
                        <label for="detail-description">Description</label>
                    </FloatLabel>
                    <Button label="Save details" icon="pi pi-check" size="small" :loading="savingChannel" @click="saveChannel" />
                </section>

                <section v-else-if="current.topic || current.description" class="detail-section">
                    <header><span>About</span></header>
                    <p v-if="current.topic">{{ current.topic }}</p>
                    <p v-if="current.description" class="fine">{{ current.description }}</p>
                </section>

                <section class="detail-section">
                    <header>
                        <span>Members · {{ channelMembers.length }}</span>
                        <Tag v-if="current.type === 'public'" value="Everyone" severity="secondary" />
                    </header>
                    <ul class="member-list">
                        <li v-for="person in channelMembers" :key="person.id">
                            <span class="presence-avatar" :class="{ online: person.online }">
                                <PersonAvatar :person="person" />
                            </span>
                            <span><strong>{{ person.name }}</strong><small>{{ person.title || person.email }}</small></span>
                            <Tag :value="person.role" severity="secondary" />
                        </li>
                    </ul>

                    <template v-if="canManageMembers">
                        <p class="fine">Add or remove the people who can read this conversation.</p>
                        <MultiSelect
                            v-model="memberIds"
                            :options="office.members"
                            option-label="name"
                            option-value="id"
                            display="chip"
                            filter
                            placeholder="Choose members"
                            fluid
                        >
                            <template #option="slotProps">
                                <div class="select-person">
                                    <PersonAvatar :person="slotProps.option" />
                                    <span>{{ slotProps.option.name }}</span>
                                </div>
                            </template>
                        </MultiSelect>
                        <Button label="Update members" icon="pi pi-users" size="small" :loading="savingMembers" @click="saveMembers" />
                    </template>
                </section>

                <section v-if="canChoosePosters" class="detail-section">
                    <header><span>Sending</span></header>
                    <ChannelPosting
                        v-model:posting="postingForm.posting"
                        v-model:poster-ids="postingForm.poster_ids"
                        :people="savedMembers"
                        :disabled="savingPosting"
                    />
                    <Button label="Save who can send" icon="pi pi-check" size="small" :loading="savingPosting" @click="savePosting" />
                </section>

                <section class="detail-section">
                    <header><span>History</span></header>
                    <div class="history-note">
                        <i :class="office.workspace.plan === 'archive' ? 'pi pi-verified' : 'pi pi-history'" />
                        <div>
                            <strong>{{ office.workspace.plan === 'archive' ? 'Kept forever' : `${office.workspace.retention_days}-day history` }}</strong>
                            <p>{{ office.workspace.plan === 'archive' ? 'Every message stays in this workspace.' : `Older messages are pruned automatically.${office.manages ? ' Upgrade to keep everything.' : ''}` }}</p>
                        </div>
                    </div>
                    <Button
                        v-if="office.isOwner && office.workspace.plan !== 'archive'"
                        label="Keep history forever"
                        icon="pi pi-sparkles"
                        size="small"
                        severity="secondary"
                        outlined
                        @click="router.push(`/w/${office.slug}/billing`)"
                    />
                </section>
            </div>
        </Drawer>

        <SummaryPick v-if="current" v-model:visible="summaryPick" :label="current.label" :today="recapToday()" :has-new="Boolean(newFrom)" :newest="newestDay" :things="isTimesheets ? 'check-outs' : 'messages'" :note="isTimesheets ? 'Adds up the hours people worked' : 'It is made on this device and sent nowhere'" @pick="summarizeChannel" />

        <Dialog v-model:visible="downloadConfirm" modal :style="{ width: '28rem' }" class="smack-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-download" /></span>
                    <div><strong>Download Offline AI</strong><small>One-time setup · stays on this device</small></div>
                </div>
            </template>
            <div class="ai-download-dialog">
                <p>
                    Download Offline AI ({{ ai.modelSizeHint }})? Downloads once to this device so you can
                    rewrite, draft, and summarize E2E messages privately offline. If the full model cannot
                    run here, a smaller one is used automatically.
                </p>
                <div v-if="ai.modelState === 'downloading'" class="ai-download-row">
                    <div class="ai-download-copy">
                        <i class="pi pi-cloud-download" />
                        <span>{{ ai.downloadLabel }}</span>
                    </div>
                    <ProgressBar :value="ai.downloadPercent" :show-value="false" class="ai-download-bar" />
                </div>
                <div class="link-actions">
                    <Button label="Not now" text severity="secondary" size="small" :disabled="downloadBusy" @click="cancelDownload" />
                    <Button
                        label="Download Once & Enable"
                        icon="pi pi-download"
                        size="small"
                        :loading="downloadBusy"
                        :disabled="ai.modelState === 'downloading'"
                        @click="confirmDownload"
                    />
                </div>
            </div>
        </Dialog>

        <Dialog v-model:visible="searchOpen" modal :style="{ width: '36rem' }" class="smack-dialog search-dialog">
            <template #header>
                <div class="dialog-title">
                    <span class="dialog-icon"><i class="pi pi-search" /></span>
                    <div><strong>Search this conversation</strong><small>Find a decision, a link, or a detail.</small></div>
                </div>
            </template>
            <div class="conversation-search">
                <IconField>
                    <InputIcon class="pi pi-search" />
                    <InputText v-model="searchQuery" placeholder="Search messages in this conversation…" fluid autofocus />
                </IconField>
                <span v-if="searchBusy" class="search-status"><i class="pi pi-spin pi-spinner" /> Searching…</span>
                <div v-if="searchResults.length" class="search-results">
                    <button v-for="result in searchResults" :key="result.message.id" type="button" class="search-result" @click="goToResult(result)">
                        <span class="search-result-head">
                            <strong>{{ result.message.user?.name }}</strong>
                            <time>{{ formatDay(result.message.created_at) }} · {{ formatClock(result.message.created_at) }}</time>
                        </span>
                        <span class="search-result-body">{{ result.snippet }}</span>
                    </button>
                </div>
                <div v-else-if="searchQuery.length >= 2 && !searchBusy" class="search-empty">
                    <i class="pi pi-search" />
                    <p>No messages matched “{{ searchQuery }}”.</p>
                </div>
                <div v-else-if="searchQuery.length < 2" class="search-empty">
                    <i class="pi pi-comments" />
                    <p>Type at least two characters to search this conversation.</p>
                </div>
            </div>
        </Dialog>
    </div>
</template>
