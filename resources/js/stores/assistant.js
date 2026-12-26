import { defineStore } from 'pinia';
import api, { ensureCsrf, errorText } from '@/api';
import { ASSISTANT } from '@/lib/assistant';
import { readJsonLines } from '@/lib/jsonLines';

/** Not state: nothing draws these. */
let controller = null;
let stoppedAt = 0;

const pause = (time) => new Promise((resolve) => { setTimeout(resolve, time); });

/** The server hears of a Stop a few seconds later. Until then it says that it is still answering. */
async function postAfterStop(url, body, signal, waits = [1500, 3000, 5000]) {
    try {
        return await post(url, body, signal);
    } catch (error) {
        if (error?.response?.status !== 409 || !waits.length || Date.now() - stoppedAt > 20000) throw error;
        await pause(waits[0]);
        signal.throwIfAborted();

        return postAfterStop(url, body, signal, waits.slice(1));
    }
}

/** Sent with fetch, not axios: the answer has to be read while it is still arriving. */
async function post(url, body, signal, again = true) {
    const token = document.cookie.split('; ').find((part) => part.startsWith('XSRF-TOKEN='))?.slice('XSRF-TOKEN='.length) || '';
    const response = await fetch(`/api${url}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': decodeURIComponent(token) },
        body: JSON.stringify(body),
        signal,
    });

    // The page was open so long that its session token ran out.
    if (response.status === 419 && again) {
        await ensureCsrf();
        return post(url, body, signal, false);
    }
    if (!response.ok) {
        throw { response: { status: response.status, data: await response.json().catch(() => null) } };
    }

    return response;
}

/**
 * The conversations with the company's assistant. An answer goes on arriving while the person looks at
 * another page, so it is kept here and not in the page.
 */
export const useAssistantStore = defineStore('assistant', {
    state: () => ({
        slug: null,
        conversations: [],
        listed: false,
        leftToday: null,
        /** The conversation on the screen: null for a new one. */
        ref: null,
        messages: [],
        /** What is typed and not sent, on the page or in the floating panel. */
        draft: '',
        /** The answer being written: { ref, message }. `ref` is null until the server has named a new conversation. */
        writing: null,
    }),
    getters: {
        /** The answer being written belongs to what is on the screen. */
        writingHere: (state) => Boolean(state.writing && state.writing.ref === state.ref),
        /** Written for another tab, or before this page was loaded again. */
        writtenElsewhere() {
            return !this.writingHere && this.messages.at(-1)?.status === 'writing';
        },
    },
    actions: {
        base() {
            return `/workspaces/${this.slug}/assistant`;
        },
        enter(slug) {
            if (this.slug !== slug) {
                this.reset();
                this.slug = slug;
            }
        },
        async loadList() {
            const { slug } = this;
            const { data } = await api.get(this.base());
            if (slug !== this.slug) return;
            this.conversations = data.conversations;
            this.leftToday = data.left_today;
            this.listed = true;
        },
        startNew() {
            this.ref = null;
            this.messages = [];
        },
        async open(ref) {
            if (this.ref !== ref) {
                this.ref = ref;
                this.messages = [];
            }
            await this.refresh();
        },
        async refresh() {
            const { slug, ref } = this;
            const { data } = await api.get(`${this.base()}/conversations/${ref}`);
            // Another one was opened meanwhile.
            if (slug !== this.slug || ref !== this.ref) return;
            // The one being written is ahead of what the server has saved.
            this.messages = data.messages.map((message) => (this.writingHere && message.id === this.writing.message.id ? this.writing.message : message));
        },
        async remove(ref) {
            await api.delete(`${this.base()}/conversations/${ref}`);
            if (this.writing?.ref === ref) this.stop();
            this.conversations = this.conversations.filter((item) => item.ref !== ref);
            if (this.ref === ref) this.startNew();
        },
        /** Resolves when the answer is there. Rejects when the question was not taken; it is then not in the list either. */
        async ask(text) {
            if (this.writing) return;

            const ref = this.ref;
            const question = { id: `q${Date.now()}`, role: 'user', status: 'done', text, steps: [], actions: [] };
            this.messages.push(question, { id: `a${Date.now()}`, role: 'assistant', status: 'writing', text: '', steps: [], actions: [] });
            // From the list, so that changing it is seen.
            const answer = this.messages.at(-1);
            this.writing = { ref, message: answer };
            const mine = new AbortController();
            controller = mine;
            let taken = false;
            let finished = false;

            try {
                const response = await postAfterStop(`${this.base()}/messages`, { text, conversation: ref }, mine.signal);
                taken = true;
                await readJsonLines(response.body, (event) => {
                    if (controller !== mine) return;
                    if (event.type === 'start') this.started(event, ref, answer);
                    else if (event.type === 'text') answer.text += event.text;
                    else if (event.type === 'step') answer.steps.push(event.label);
                    else if (event.type === 'action') answer.actions.push(event.action);
                    else if (event.type === 'done') {
                        finished = true;
                        Object.assign(answer, event.message, { actions: answer.actions });
                    } else if (event.type === 'error') {
                        finished = true;
                        Object.assign(answer, { status: 'failed', problem: event.message });
                    }
                });
                if (!finished && controller === mine) Object.assign(answer, { status: 'failed', problem: 'The answer broke off. Try again.' });
            } catch (error) {
                if (controller !== mine) return;
                if (mine.signal.aborted) {
                    answer.status = 'stopped';
                } else if (taken) {
                    Object.assign(answer, { status: 'failed', problem: 'The connection was lost. Try again.' });
                } else {
                    if (this.ref === ref) this.messages = this.messages.slice(0, -2);
                    throw new Error(errorText(error, `Could not reach ${ASSISTANT}.`), { cause: error });
                }
            } finally {
                if (controller === mine) {
                    controller = null;
                    this.writing = null;
                }
            }
        },
        started(event, before, answer) {
            const { conversation } = event;
            this.leftToday = event.left_today;
            this.conversations = [conversation, ...this.conversations.filter((item) => item.ref !== conversation.ref)];
            answer.id = event.answer;
            this.writing.ref = conversation.ref;
            // Unless the person is somewhere else by now.
            if (this.ref === before && this.messages.at(-1)?.id === answer.id) this.ref = conversation.ref;
        },
        stop() {
            stoppedAt = Date.now();
            controller?.abort();
        },
        async cancelAction(action) {
            const { data } = await api.post(`${this.base()}/actions/${action.ref}/cancel`);
            Object.assign(action, data.action);
        },
        /** Takes the suggestion on the server first, so that two tabs cannot both do it. */
        async confirmAction(action, run) {
            const { data } = await api.post(`${this.base()}/actions/${action.ref}/confirm`);
            Object.assign(action, data.action);

            let outcome;
            try {
                outcome = { ok: true, message: await run(data.action) };
            } catch (error) {
                outcome = { ok: false, message: errorText(error).slice(0, 300) };
            }
            Object.assign(action, { status: outcome.ok ? 'done' : 'failed', result: outcome.message });
            // Only for the record: what was asked for has happened, or not, whether or not this arrives.
            await api.post(`${this.base()}/actions/${action.ref}/result`, outcome).catch(() => {});
        },
        reset() {
            controller?.abort();
            controller = null;
            this.$reset();
        },
    },
});
