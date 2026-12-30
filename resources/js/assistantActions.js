import api from '@/api';
import { sendMessage } from '@/outbox';
import { useAuthStore } from '@/stores/auth';

/** Lines of text as the document a chat message is made of. */
function documentFrom(text) {
    return {
        type: 'doc',
        content: text.split(/\r?\n/).map((line) => (line ? { type: 'paragraph', content: [{ type: 'text', text: line }] } : { type: 'paragraph' })),
    };
}

async function openDirect(office, personId) {
    const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: personId });
    if (!office.channels.some((channel) => channel.slug === data.slug)) await office.refreshChannels();

    return data.slug;
}

/** The count in the menu, and a page of that part that is open. */
async function refreshPart(office, event) {
    window.dispatchEvent(new CustomEvent(event));
    await office.refreshMembers().catch(() => {});
}

const PUNCHED = { check_in: 'You are checked in.', break_in: 'Your break has started.', break_out: 'Your break is over.', check_out: 'You are checked out.' };

/**
 * How each suggestion of the assistant is carried out once it is confirmed: with the same requests as
 * the buttons of the app, so every rule about this person applies. Messages are sealed here like any
 * other. A type that is not in this list does nothing.
 *
 * Each returns what to tell the person. `open` goes to a conversation.
 */
const RUNNERS = {
    async suggest_punch(office, { action }) {
        await office.punch(action);

        return PUNCHED[action];
    },
    async suggest_leave_request(office, input) {
        await api.post(`/workspaces/${office.slug}/leave/requests`, input);
        await refreshPart(office, 'smack-leave');

        return 'Your request is sent.';
    },
    async suggest_leave_cancellation(office, input) {
        await api.post(`/workspaces/${office.slug}/leave/requests/${Number(input.request_id)}/cancel`);
        await refreshPart(office, 'smack-leave');

        return 'The leave is cancelled.';
    },
    async suggest_leave_decision(office, { request_id: id, ...decision }) {
        await api.post(`/workspaces/${office.slug}/leave/requests/${Number(id)}/decide`, decision);
        await refreshPart(office, 'smack-leave');

        return decision.approve ? 'The leave is approved. They have been told.' : 'The request is declined. They have been told.';
    },
    async suggest_leave_type(office, input) {
        await api.post(`/workspaces/${office.slug}/leave/types`, input);
        await refreshPart(office, 'smack-leave');

        return `${input.name} is ready. Everyone can ask for it now.`;
    },
    async suggest_leave_quota(office, { person_id: person, leave_type_id: type, ...quota }) {
        await api.put(`/workspaces/${office.slug}/members/${Number(person)}/leave-quotas/${Number(type)}`, quota);
        await refreshPart(office, 'smack-leave');

        return 'The quota is changed.';
    },
    async suggest_status(office, input) {
        await useAuthStore().updateProfile({ status_text: input.status_text, status_emoji: input.status_emoji });

        return 'Your status is updated.';
    },
    async suggest_message(office, input) {
        const slug = input.person_id ? await openDirect(office, input.person_id) : input.channel;
        const channel = office.channels.find((item) => item.slug === slug);
        if (!channel) throw new Error('You can no longer open this conversation.');
        sendMessage({ slug: office.slug, channelId: channel.id, label: channel.label, document: documentFrom(input.text) });

        return `On its way to ${channel.label}.`;
    },
    async suggest_direct_message(office, input, open) {
        open(await openDirect(office, input.person_id));

        return 'The conversation is open.';
    },
    async suggest_channel(office, input) {
        const { data } = await api.post(`/workspaces/${office.slug}/channels`, input);
        // It is there, whether or not the list can be loaded right now.
        await office.refreshChannels().catch(() => {});

        return `#${data.slug} is ready.`;
    },
    async suggest_channel_topic(office, input) {
        await api.patch(`/workspaces/${office.slug}/channels/${encodeURIComponent(input.channel)}`, { topic: input.topic });
        await office.refreshChannels().catch(() => {});

        return 'The topic is changed.';
    },
    async suggest_loan_request(office, input) {
        await api.post(`/workspaces/${office.slug}/payroll/loans`, input);
        await refreshPart(office, 'smack-payroll');

        return 'Your request is sent.';
    },
    async suggest_supplies_request(office, input) {
        const { data } = await api.post(`/workspaces/${office.slug}/supplies`, input);
        await refreshPart(office, 'smack-supplies');

        return `${data.request.number} is sent to ${data.request.approver} for approval.`;
    },
    async suggest_supplies_received(office, input) {
        await api.post(`/workspaces/${office.slug}/supplies/${encodeURIComponent(input.request)}/receive`);
        await refreshPart(office, 'smack-supplies');

        return 'Marked as received.';
    },
    async suggest_supplies_cancellation(office, input) {
        await api.post(`/workspaces/${office.slug}/supplies/${encodeURIComponent(input.request)}/cancel`);
        await refreshPart(office, 'smack-supplies');

        return 'The request is cancelled.';
    },
    async suggest_asset_problem(office, input) {
        await api.post(`/workspaces/${office.slug}/assets/${encodeURIComponent(input.asset)}/problem`, { problem: input.problem });
        await refreshPart(office, 'smack-assets');

        return 'The problem is reported.';
    },
    async suggest_letter_request(office, input) {
        await api.post(`/workspaces/${office.slug}/hr/letters/ask`, input);
        await refreshPart(office, 'smack-hr');

        return 'HR has your request. You are told when it is ready.';
    },
};

export function runAction(office, action, open) {
    if (!Object.hasOwn(RUNNERS, action.type)) throw new Error('This version of SmackChat cannot do that. Reload the page.');

    return RUNNERS[action.type](office, action.input, open);
}
