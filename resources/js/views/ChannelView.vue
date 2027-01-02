<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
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
import { plainText, revealMessage, sealDocument, sessionKey } from '@/e2e';
import AiDownloadDialog from '@/components/AiDownloadDialog.vue';
import ChannelDetails from '@/components/chat/ChannelDetails.vue';
import ChatHeader from '@/components/chat/ChatHeader.vue';
import ConversationSearch from '@/components/chat/ConversationSearch.vue';
import ForwardDialog from '@/components/chat/ForwardDialog.vue';
import SummaryCard from '@/components/chat/SummaryCard.vue';
import SummaryPick from '@/components/chat/SummaryPick.vue';
import TimesheetSummary from '@/components/chat/TimesheetSummary.vue';
import ThreadPanel from '@/components/chat/ThreadPanel.vue';
import UiCount from '@/components/ui/UiCount.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import Composer from '@/components/Composer.vue';
import EmojiPicker from '@/components/EmojiPicker.vue';
import MessageReaders from '@/components/MessageReaders.vue';
import MessageRow from '@/components/MessageRow.vue';
import PendingMessage from '@/components/PendingMessage.vue';
import PollComposer from '@/components/PollComposer.vue';
import { dayAfter } from '@/lib/ahead';
import { canForward, forwardOf, withNote } from '@/lib/forward';
import { isEmojiOnlyText } from '@/lib/emojis';
import { reportViewing } from '@/push';
import { createPoll } from '@/lib/poll';
import { receiptLabels } from '@/lib/receipts';
import { recapAsked, recapDays, recapHas, recapMoments } from '@/lib/recap';
import { useHistoryScroll } from '@/lib/scroll';
import { addUpTimesheets, readEntry } from '@/lib/timesheet';
import { discardMessage, retryMessage, sendMessage, usePending } from '@/outbox';
import { usePageName } from '@/page';
import GradualBlur from '@/components/bits/GradualBlur/GradualBlur.vue';
import { publishTyping, realtimeConnected, watchTyping, whenRealtime } from '@/realtime';
import { useAuthStore } from '@/stores/auth';
import { useCallStore } from '@/stores/calls';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { formatDay, isoDate, isoDateInZone, isToday, sameDay } from '@/time';

const props = defineProps({ channel: { type: String, required: true } });
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const ui = useUiStore();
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
const forwardOpen = ref(false);
const forwarding = ref(null);
const detailsOpen = ref(false);
/** The thread that was open last, to bring it back. */
const lastThread = ref(null);
const searchOpen = ref(false);
const focusedId = ref(null);
const reactionTarget = ref(null);
const reactionPop = ref(null);
const readersPop = ref(null);
const readersFor = ref(null);
let readersOpener = null;
const arriving = ref(new Set());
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
let focusTimer;
let channelSummaryRun = 0;
let threadSummaryRun = 0;
const arriveTimers = new Map();

const transcript = useHistoryScroll(scroller, () => chat.roots);
const moving = ref(false);
let stillTimer;

function onScroll() {
    transcript.look();
    moving.value = true;
    clearTimeout(stillTimer);
    stillTimer = setTimeout(() => { moving.value = false; }, 900);
}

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
/** What the top bar says beside the name. A topic it finds by itself. */
usePageName(() => (current.value?.description && !current.value.topic ? { note: current.value.description } : null));

/** Files of the messages that are loaded, the newest first. */
const files = computed(() => messages.value.toReversed().flatMap((message) => (message.attachments || []).map((file) => ({ file, by: message.user?.name || 'Someone', at: message.created_at }))));
/** What the thread button brings: the one that was open, or the newest one here. */
const offeredThread = computed(() => messages.value.find((message) => message.id === lastThread.value) || messages.value.findLast((message) => message.reply_count));

/** Everyone who reads this conversation. */
const readers = computed(() => (current.value ? mentionPeople.value : []));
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
    .filter((item) => !item.system_type)
    .map((item) => ({ name: item.user?.name || 'Someone', text: messagePlainForAi(item) })));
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
    lastThread.value = thread.value?.id || null;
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
        const sealed = await sealDocument(office, current.value, message.forwarded ? withNote(message.forwarded, document) : document);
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
    await showSent();
}

async function showSent() {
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

function toggleThread() {
    if (thread.value) closeThread();
    else if (offeredThread.value) openThread(offeredThread.value);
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

/** What is not needed often is by its name in one menu, not as one more picture on every message. */
const moreMenu = ref(null);
const moreFor = ref(null);
/** On a touch screen: the message whose tools are out. */
const toolsOf = ref(null);
const moreItems = computed(() => {
    const message = moreFor.value;
    if (!message) return [];
    const own = message.user?.id === auth.user.id && !message.system_type;
    const row = document.getElementById(`msg-${message.id}`);

    // The press in the menu has to end first, or the list of readers takes it for one beside it and closes.
    return [
        canForward(message) && { label: 'Forward', icon: 'pi pi-forward', command: () => startForward(message) },
        { label: 'Copy text', icon: 'pi pi-copy', command: () => copyMessage(message) },
        canPost.value && own && !message.poll && !message.parent_id && { label: 'Edit', icon: 'pi pi-pencil', command: () => startEdit(message) },
        listsReaders.value && own && !message.parent_id && { label: 'Who has seen it', icon: 'pi pi-eye', command: () => setTimeout(() => openReaders({ currentTarget: row?.querySelector('.msg-content') }, message)) },
        canDelete(message) && { separator: true },
        canDelete(message) && { label: 'Delete', icon: 'pi pi-trash', class: 'menu-danger', command: () => remove(message) },
    ].filter(Boolean);
});

function openMore(event, message) {
    moreFor.value = message;
    moreMenu.value.toggle(event);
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
        rejectProps: { label: 'Cancel', severity: 'secondary' },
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

function startForward(message) {
    forwarding.value = message;
    forwardOpen.value = true;
}

/** It went to this conversation as well, where it is at the end. */
function forwarded(channelIds) {
    if (channelIds.includes(current.value?.id)) showSent();
}

/** Of a forward only the words above it can be changed: `forwarded` keeps the rest until it is saved. */
function startEdit(message) {
    closeThread();
    const forward = forwardOf(message.document);
    const words = forward ? forward.note || { type: 'doc', content: [{ type: 'paragraph' }] } : message.document;
    editing.value = { ...message, document: unsaved(message) || words, forwarded: forward ? message.document : null };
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

function dayName(iso) {
    if (isToday(iso)) return 'Today';
    const yesterday = new Date();
    yesterday.setDate(yesterday.getDate() - 1);

    return sameDay(iso, yesterday) ? 'Yesterday' : formatDay(iso);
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
    clearTimeout(focusTimer);
    clearTimeout(stillTimer);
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
        <div class="chat-main">
            <ChatHeader
                v-if="current"
                :channel="current"
                :people="readers"
                :call="channelCall"
                :can-call="canHuddle"
                :call-noun="callNoun"
                :ai="aiReady || isTimesheets"
                :ai-note="isTimesheets ? 'Added up, without AI' : aiBadgeLabel || ''"
                :summing="channelSummaryBusy"
                :thread-open="Boolean(thread)"
                :has-thread="Boolean(thread || offeredThread)"
                @call="startHuddle"
                @summarize="askSummary()"
                @search="searchOpen = true"
                @details="detailsOpen = true"
                @thread="toggleThread"
            />

            <div class="chat-body">
                <section ref="scroller" class="transcript" :class="{ moving }" @scroll.passive="onScroll">
                    <div class="transcript-inner">
                        <div v-if="history.hasOlder && history.ready" class="history-edge">
                            <Button v-if="history.olderFailed" label="Load earlier messages" size="small" severity="secondary" @click="chat.roots.older()" />
                            <i v-else class="pi pi-spin pi-spinner" role="status" aria-label="Loading earlier messages" />
                        </div>

                        <SummaryCard
                            v-if="channelSummaryBusy || channelSummary || timesheet"
                            v-model:open="channelSummaryOpen"
                            :title="channelSummaryTitle"
                            :icon="isTimesheets ? 'pi pi-clock' : undefined"
                            :note="channelSummaryNote"
                            :html="channelSummary ? formatAiMarkdown(channelSummary) : ''"
                            :busy="channelSummaryBusy"
                            :waiting="isTimesheets ? 'Adding up the check-outs.' : 'Reading the messages.'"
                            :can-pick="!channelSummaryBusy"
                            @pick="askSummary()"
                            @close="dismissChannelSummary"
                        >
                            <template v-if="timesheet" #default><TimesheetSummary :sheet="timesheet" :attendance="`/w/${office.slug}/attendance`" /></template>
                        </SummaryCard>

                        <!-- The shape of a conversation while there is none yet. -->
                        <div v-if="!history.ready && !history.failed" class="ghosts" aria-hidden="true">
                            <div v-for="(lines, index) in [[62], [88, 46], [38], [74, 80, 30], [54]]" :key="index">
                                <i /><span><b />
                                    <b v-for="(width, line) in lines" :key="line" :style="{ width: `${width}%` }" />
                                </span>
                            </div>
                        </div>

                        <UiEmpty v-else-if="!history.ready" kind="state" icon="pi pi-exclamation-circle" title="This conversation did not load" role="alert">
                            Check your connection, then try again.
                            <template #action><Button label="Try again" severity="secondary" @click="load().catch(() => {})" /></template>
                        </UiEmpty>

                        <UiEmpty v-else-if="!messages.length && !pending.length" kind="state" icon="pi pi-comments" :title="isDm ? `No messages with ${current?.label} yet` : 'No messages yet'">
                            {{ current?.description || (canPost ? 'Write the first one below.' : 'Nothing has been said here yet.') }}
                            <template v-if="canPost" #action>
                                <div class="starts">
                                    <Button label="Share an update" size="small" severity="secondary" @click="prompt('Hey team, here is what I am working on today: ')" />
                                    <Button label="Ask a question" size="small" severity="secondary" @click="prompt('Quick question: ')" />
                                    <Button label="Say hello" size="small" severity="secondary" @click="prompt('Hello!')" />
                                </div>
                            </template>
                        </UiEmpty>

                        <template v-for="(message, index) in messages" :key="message.id">
                            <div v-if="showDay(message, index, messages)" class="line-across day"><span>{{ dayName(message.created_at) }}</span></div>
                            <div v-if="message.id === unreadFrom" class="line-across unread-divider" role="separator"><span>New</span></div>

                            <p v-if="message.system_type === 'attendance'" :id="`msg-${message.id}`" class="system-row">
                                <i class="pi pi-clock" aria-hidden="true" />{{ message.text }}
                            </p>
                            <MessageRow
                                v-else
                                :message="message"
                                :stacked="message.id !== unreadFrom && stacked(message, index, messages)"
                                :focused="focusedId === message.id"
                                :arriving="arriving.has(message.id)"
                                :emoji-only="isEmojiOnly(message)"
                                :can-post="canPost"
                                :open="toolsOf === message.id"
                                :receipt="receipts[message.id]"
                                :has-readers="listsReaders && message.user?.id === auth.user.id && !message.system_type"
                                @readers="openReaders($event, message)"
                                @react="react(message, $event); toolsOf = null"
                                @pick-reaction="openReactions($event, message)"
                                @thread="openThread(message)"
                                @more="openMore($event, message)"
                                @tap="toolsOf = toolsOf === message.id ? null : message.id"
                            />
                        </template>

                        <div v-if="history.hasNewer" class="history-edge">
                            <Button v-if="history.newerFailed" label="Load later messages" size="small" severity="secondary" @click="chat.roots.newer()" />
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
                </section>

                <!-- Words that go on under the field lose their focus there. At the end there is nothing under it. -->
                <GradualBlur v-if="!transcript.atEnd.value && !ui.still" height="56px" :strength="1.1" :layers="5" :z-index="4" />

                <Transition name="jump">
                    <button
                        v-if="(!transcript.atEnd.value || history.hasNewer) && messages.length"
                        type="button"
                        class="jump-latest"
                        :aria-label="fresh ? `Jump to latest, ${fresh} new` : 'Jump to latest'"
                        @click="jumpToLatest"
                    >
                        <i class="pi pi-arrow-down" aria-hidden="true" />
                        <span v-if="fresh"><UiCount :value="fresh" /> new</span>
                    </button>
                </Transition>
            </div>

            <footer class="composer-dock">
                <div v-if="editing" class="editing-line">
                    <i class="pi pi-pencil" aria-hidden="true" />
                    <span>Editing a message</span>
                    <button type="button" class="text-link" @click="cancelEdit">Cancel</button>
                </div>
                <p v-if="!canPost" class="composer-locked"><i class="pi pi-lock" aria-hidden="true" /><span>{{ cannotPost }}</span></p>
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
                    :allow-empty="Boolean(editing?.forwarded)"
                    :submit-label="composerSubmit"
                    :draft-key="editing ? '' : `channel-${office.slug}-${props.channel}`"
                    :context-messages="channelAiMessages"
                    @send="send"
                    @poll="pollOpen = true"
                    @summarize="askSummary"
                    @typing="current && publishTyping(office.workspace.id, current.id, { user_id: auth.user.id, name: auth.user.name })"
                />
                <p v-if="typing && !thread" class="typing-line"><strong>{{ typing }}</strong> is typing</p>
            </footer>
        </div>

        <ThreadPanel v-if="thread" :title="current?.label || 'Conversation'" @close="closeThread">
            <div ref="threadScroller" class="thread-scroll" @scroll.passive="threadScroll.look">
                <div class="thread-inner">
                    <SummaryCard
                        v-if="showThreadSummaryCard"
                        v-model:open="threadSummaryOpen"
                        class="thread-summary"
                        title="This thread in short"
                        :note="threadSummary && !threadSummaryBusy ? `${threadSummaryFromCache ? 'Saved on this device' : 'Just made'}. It stays until a new reply.` : ''"
                        :html="threadSummary ? formatAiMarkdown(threadSummary) : ''"
                        :busy="threadSummaryBusy"
                        waiting="Reading the replies."
                        :can-refresh="Boolean(threadSummary) && !threadSummaryBusy"
                        @refresh="summarizeThread({ force: true })"
                        @close="dismissThreadSummary"
                    />

                    <MessageRow
                        :id="`thread-${thread.id}`"
                        :message="thread"
                        :emoji-only="isEmojiOnly(thread)"
                        :can-post="canPost"
                        :open="toolsOf === `parent-${thread.id}`"
                        reply
                        @react="react(thread, $event); toolsOf = null"
                        @pick-reaction="openReactions($event, thread)"
                        @more="openMore($event, thread)"
                        @tap="toolsOf = toolsOf === `parent-${thread.id}` ? null : `parent-${thread.id}`"
                    />

                    <p v-if="threadHistory && !threadHistory.ready && !threadHistory.failed" class="thread-empty" role="status">Loading replies…</p>
                    <div v-else-if="threadHistory?.failed && !replies.length" class="thread-empty" role="alert">
                        <p>The replies did not load.</p>
                        <Button label="Try again" size="small" severity="secondary" @click="openThread(thread, { history: 'replace' })" />
                    </div>
                    <p v-else-if="!replies.length && !pendingReplies.length" class="thread-empty">No replies yet.</p>
                    <div v-else class="thread-count">
                        <span><UiCount :value="replyCount" /> {{ replyCount === 1 ? 'reply' : 'replies' }}</span>
                        <button v-if="showThreadSummarizeCta" type="button" class="text-link" @click="summarizeThread()">{{ threadSummaryHidden && threadSummary ? 'Show summary' : 'Summarize' }}</button>
                    </div>

                    <div v-if="threadHistory?.hasOlder" class="history-edge">
                        <Button v-if="threadHistory.olderFailed" label="Load earlier replies" size="small" severity="secondary" @click="chat.state.thread.timeline.older()" />
                        <i v-else class="pi pi-spin pi-spinner" role="status" aria-label="Loading earlier replies" />
                    </div>

                    <MessageRow
                        v-for="(message, index) in replies"
                        :key="message.id"
                        :message="message"
                        :stacked="stacked(message, index, replies)"
                        :focused="focusedId === message.id"
                        :arriving="arriving.has(message.id)"
                        :emoji-only="isEmojiOnly(message)"
                        :can-post="canPost"
                        :open="toolsOf === message.id"
                        reply
                        @react="react(message, $event); toolsOf = null"
                        @pick-reaction="openReactions($event, message)"
                        @more="openMore($event, message)"
                        @tap="toolsOf = toolsOf === message.id ? null : message.id"
                    />

                    <div v-if="threadHistory?.hasNewer" class="history-edge">
                        <Button v-if="threadHistory.newerFailed" label="Load later replies" size="small" severity="secondary" @click="chat.state.thread.timeline.newer()" />
                        <i v-else class="pi pi-spin pi-spinner" role="status" aria-label="Loading later replies" />
                    </div>

                    <PendingMessage
                        v-for="(item, index) in pendingReplies"
                        :key="item.id"
                        :item="item"
                        narrow
                        :stacked="stackedPending(item, index, pendingReplies, replies.at(-1))"
                        :emoji-only="isEmojiOnly(item)"
                        @retry="retryMessage(item.id)"
                        @discard="discardMessage(item)"
                    />
                </div>
            </div>

            <template #composer>
                <p v-if="!canPost" class="composer-locked"><i class="pi pi-lock" aria-hidden="true" /><span>{{ cannotPost }}</span></p>
                <Composer
                    v-else
                    ref="threadComposerRef"
                    :key="`reply-${thread.id}`"
                    placeholder="Reply"
                    submit-label="Reply"
                    compact
                    :members="mentionPeople"
                    :channel="props.channel"
                    :draft-key="`reply-${office.slug}-${thread.id}`"
                    :context-messages="threadContextMessages"
                    @send="sendReply"
                    @summarize="summarizeThread()"
                    @typing="current && publishTyping(office.workspace.id, current.id, { user_id: auth.user.id, name: auth.user.name })"
                />
                <p v-if="typing" class="typing-line"><strong>{{ typing }}</strong> is typing</p>
            </template>
        </ThreadPanel>

        <Menu ref="moreMenu" :model="moreItems" popup />

        <Popover ref="reactionPop">
            <EmojiPicker for-reactions @select="pickReaction" />
        </Popover>

        <Popover ref="readersPop" aria-label="Who has seen this" @hide="closedReaders">
            <MessageReaders v-if="readersFor" :receipts="chat.state.receipts" :message-id="readersFor" />
        </Popover>

        <PollComposer v-model:visible="pollOpen" :channel="current?.label" @send="post" />
        <ForwardDialog v-model:visible="forwardOpen" :message="forwarding" :channel="current" @sent="forwarded" />
        <ChannelDetails v-model:visible="detailsOpen" :channel="current" :can-post="canPost" :files="files" />
        <ConversationSearch v-model:visible="searchOpen" :channel="props.channel" @open="goToResult" />
        <SummaryPick v-if="current" v-model:visible="summaryPick" :label="current.label" :today="recapToday()" :has-new="Boolean(newFrom)" :newest="newestDay" :things="isTimesheets ? 'check-outs' : 'messages'" :note="isTimesheets ? 'Adds up the hours people worked' : 'It is made on this device and sent nowhere'" @pick="summarizeChannel" />
        <AiDownloadDialog v-model:visible="downloadConfirm" :busy="downloadBusy" @confirm="confirmDownload" @cancel="cancelDownload" />
    </div>
</template>

<style scoped>
.chat {
    display: flex;
    flex: 1;
    min-width: 0;
    min-height: 0;
}

.chat-main {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
}

.chat-body {
    position: relative;
    display: flex;
    flex: 1;
    min-width: 0;
    min-height: 0;
}

/* A short conversation stands at the bottom, over the field. */
.transcript {
    position: relative;
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
    /* A message that is pulled aside does not make the page wider. */
    overflow: hidden auto;
    overflow-anchor: auto;
    scrollbar-width: thin;
    scrollbar-color: var(--line-strong) transparent;
}

.transcript-inner {
    flex: none;
    margin-top: auto;
    padding: 12px 0 10px;
}

.transcript-inner:has(> .empty-state) { margin-block: auto; }

.history-edge {
    display: grid;
    place-items: center;
    min-height: 32px;
    margin: 4px 0;
    color: var(--muted);
}

/* The day, and where reading stopped: a hairline with the word in the middle. */
.line-across {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 6px var(--edge);
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
    pointer-events: none;
}

.line-across::before,
.line-across::after {
    flex: 1;
    height: 1px;
    background: linear-gradient(90deg, transparent, var(--line));
    content: "";
}

.line-across::after { transform: scaleX(-1); }

.unread-divider { color: var(--primary); }

.unread-divider::before,
.unread-divider::after { background: var(--primary); }

/* While someone scrolls, the day they are in stays at the top, without its line. It goes when they stop. */
@supports (container-type: scroll-state) {
    .day {
        position: sticky;
        top: 4px;
        z-index: 5;
        container-type: scroll-state;
    }

    .day span { transition: opacity var(--motion-base) ease; }

    @container scroll-state(stuck: top) {
        .day::before,
        .day::after { opacity: 0; }

        /* As high as without it: a label that changes the height of the list moves what is being read. */
        .day span {
            margin: -3px -10px;
            padding: 3px 10px;
            border: 0;
            border-radius: 14px;
            background: var(--glass);
            box-shadow: var(--float);
            backdrop-filter: blur(14px) saturate(1.6);
        }

        .transcript:not(.moving) .day span { opacity: 0; }
    }
}

.system-row {
    display: flex;
    gap: 12px;
    padding: 6px var(--edge);
    color: var(--muted);
    line-height: 1.55;
}

.system-row .pi {
    width: 34px;
    padding-left: 9px;
    line-height: 20px;
}

.ghosts > div {
    display: flex;
    gap: 12px;
    padding: 8px var(--edge);
    animation: ghost 1.6s ease-in-out infinite;
}

.ghosts i {
    flex: none;
    width: 34px;
    height: 34px;
    border-radius: 36%;
    background: var(--surface-3);
}

.ghosts span {
    display: grid;
    flex: 1;
    gap: 9px;
    max-width: 620px;
    padding-top: 4px;
}

.ghosts b {
    height: 11px;
    border-radius: var(--radius-xs);
    background: var(--surface-3);
}

.ghosts b:first-child { width: 110px; }

@keyframes ghost {
    50% { opacity: 0.5; }
}

.starts {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 8px;
}

.jump-latest {
    position: absolute;
    right: var(--edge);
    bottom: 10px;
    z-index: 5;
    display: flex;
    align-items: center;
    gap: 6px;
    justify-content: center;
    min-width: 38px;
    height: 38px;
    padding: 0 11px;
    border: 0;
    border-radius: 19px;
    background: var(--glass);
    backdrop-filter: blur(14px) saturate(1.6);
    box-shadow: var(--float);
    color: var(--ink);
    font-weight: 500;
    cursor: pointer;
}

.jump-latest:hover { background: var(--surface); }
.jump-latest span { color: var(--primary); }

.jump-enter-active,
.jump-leave-active { transition: opacity var(--motion-fast) ease, scale var(--motion-base) var(--curve-spring); }
.jump-enter-from,
.jump-leave-to { opacity: 0; scale: 0.7; }

.composer-dock {
    position: relative;
    flex: none;
    padding: 0 var(--edge) 20px;
}

/* In the room under the field, so that nothing moves when someone begins to type. */
.typing-line {
    position: absolute;
    right: var(--edge);
    bottom: 1px;
    left: calc(var(--edge) + 1px);
    overflow: hidden;
    color: var(--muted);
    font-size: var(--type-sm);
    text-overflow: ellipsis;
    white-space: nowrap;
}

.typing-line strong { color: var(--text); font-weight: 500; }

.editing-line {
    display: flex;
    align-items: center;
    gap: 8px;
    padding-bottom: 8px;
    color: var(--muted);
}

.editing-line button { margin-left: auto; }

.composer-locked {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 11px 14px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface-2);
    color: var(--muted);
}

.thread-scroll {
    position: relative;
    min-width: 0;
    overflow: hidden auto;
    scrollbar-width: thin;
    scrollbar-color: var(--line-strong) transparent;
}

.thread-inner { padding: 8px 0 14px; }
.thread-summary { margin-inline: 12px; }

.thread-count {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 4px 18px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.thread-count::after {
    flex: 1;
    order: 1;
    height: 1px;
    background: var(--line);
    content: "";
}

.thread-count button { order: 2; }

.thread-empty {
    display: grid;
    justify-items: start;
    gap: 10px;
    padding: 8px 18px;
    color: var(--muted);
}

@media (max-width: 1080px) {
    .with-thread .composer-dock { display: none; }
    .composer-dock { padding-bottom: calc(20px + env(safe-area-inset-bottom)); }
}

.reduce-motion .ghosts > div { animation: none; }
@media (prefers-reduced-motion: reduce) { .ghosts > div { animation: none; } }
</style>
