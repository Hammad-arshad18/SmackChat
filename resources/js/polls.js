import api from '@/api';
import { deliverMessage } from '@/conversations';
import { revealMessage, sealDocument } from '@/e2e';
import { makeOption } from '@/lib/ballot';

/** The four things people do with a poll that was sent. Each answer goes to the open chats. */
async function absorb(office, userId, { data }) {
    deliverMessage(office, userId, { ...data, message: await revealMessage(office, data.message) }, { own: true });
}

const address = (office, message, what) => `/workspaces/${office.slug}/messages/${message.id}/poll/${what}`;

export async function votePoll(office, userId, message, keys) {
    await absorb(office, userId, await api.put(address(office, message, 'votes'), { options: keys }, { timeout: 30000 }));
}

export async function addPollOption(office, userId, message, text) {
    const channel = office.channels.find((item) => item.id === message.channel_id);
    const { key, document } = makeOption(text);
    const sealed = await sealDocument(office, channel, document);
    await absorb(office, userId, await api.post(address(office, message, 'options'), { key, sealed }, { timeout: 30000 }));
}

export async function closePoll(office, userId, message) {
    await absorb(office, userId, await api.post(address(office, message, 'close')));
}

/** People by option key. */
export async function pollVotes(office, message) {
    return (await api.get(address(office, message, 'votes'))).data.votes;
}
