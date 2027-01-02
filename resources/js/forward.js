import api, { errorText } from '@/api';
import { makeForward } from '@/lib/forward';
import { sendMessage } from '@/outbox';

/** The conversation of a target. One with a colleague is made when there is none yet. */
async function conversationsOf(office, slug, targets) {
    const opened = [];
    for (const target of targets) {
        if (target.channelId) {
            opened.push({ target, find: (channel) => channel.id === target.channelId });
            continue;
        }

        try {
            const { data } = await api.post(`/workspaces/${slug}/dms`, { user_id: target.person.id });
            opened.push({ target, find: (channel) => channel.slug === data.slug });
        } catch (error) {
            opened.push({ target, error });
        }
    }
    if (targets.some((target) => !target.channelId)) await office.refreshChannels();

    return opened;
}

/**
 * Forwards one message to each target. Its files are copied first, so this needs a connection when
 * there are any; the message itself then goes through the outbox like any other. Answers with the
 * conversations it went to and the targets it did not, each with the reason.
 */
export async function forwardMessage(office, { message, channel, note, targets }) {
    const { slug } = office;
    const document = makeForward({ message, channel, note });
    const sent = [];
    const failed = [];

    for (const { target, find, error } of await conversationsOf(office, slug, targets)) {
        try {
            if (error) throw error;
            const to = office.channels.find(find);
            if (!to) throw new Error('You can no longer open this conversation.');

            const attachments = message.attachments?.length
                ? (await api.post(`/workspaces/${slug}/channels/${to.slug}/attachments/copies`, { message_id: message.id })).data.attachments
                : [];
            sendMessage({ slug, channelId: to.id, label: to.label, document, attachments });
            sent.push(to);
        } catch (problem) {
            failed.push({ target, reason: errorText(problem) });
        }
    }

    return { sent, failed };
}
