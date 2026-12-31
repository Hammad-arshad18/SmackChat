import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/**
 * One record of a page: loaded with `ask(id)`, and again when one of `events` says that something changed.
 * An answer that comes after another record was opened is dropped.
 */
export function useRecord(events, id, ask) {
    const record = ref(null);
    const failed = ref('');

    async function load() {
        const wanted = id();
        try {
            const found = await ask(wanted);
            if (wanted === id()) {
                record.value = found;
                failed.value = '';
            }

            return true;
        } catch (error) {
            if (wanted === id() && !record.value) failed.value = errorText(error);

            return false;
        }
    }

    useRefresh(events, load);
    watch(id, (next) => {
        if (!next) return;
        record.value = null;
        failed.value = '';
        load();
    });

    return { record, failed, load };
}

/**
 * A list that the server searches, filters and pages (UiRecords.vue shows it). `path` and `params` are
 * asked each time, `key` is where the rows are in the answer. Another filter clears the rows, so that they
 * never stand under its name, and starts at the first page; `words` waits until the typing stops.
 */
export function useRecords(events, { path, params = () => ({}), key }) {
    const data = ref(null);
    const failed = ref('');
    const words = ref('');
    const page = ref(1);
    const stale = ref(false);
    let asked = 0;
    let typing = null;

    async function load() {
        const mine = ++asked;
        try {
            const { data: answer } = await api.get(path(), { params: { ...params(), q: words.value.trim().slice(0, 120) || undefined, page: page.value > 1 ? page.value : undefined } });
            // Something else was typed or chosen meanwhile.
            if (mine !== asked) return true;
            data.value = answer;
            stale.value = false;
            failed.value = '';

            return true;
        } catch (error) {
            if (mine === asked && (stale.value || !data.value)) failed.value = errorText(error);

            return false;
        }
    }
    function turn(to) {
        page.value = to;

        return load();
    }

    useRefresh(events, load);
    watch(words, () => {
        clearTimeout(typing);
        typing = setTimeout(() => turn(1), 250);
    });
    watch(() => JSON.stringify(params()), () => {
        stale.value = true;
        failed.value = '';
        turn(1);
    });

    return reactive({
        data, failed, words, page, load, turn,
        rows: computed(() => (stale.value ? null : data.value?.[key] ?? null)),
        total: computed(() => data.value?.total ?? data.value?.[key]?.length ?? 0),
        perPage: computed(() => data.value?.per_page ?? Math.max(data.value?.[key]?.length ?? 0, 1)),
    });
}

/** What stands behind a coloured word (`severity` in the lists of lib/) as the dot of UiState. */
export const toneOf = (severity) => ({ success: 'in', info: 'leave', warn: 'warn', danger: 'danger' })[severity] ?? 'off';

/**
 * Sends a change of a record and says how it went. `take` gets the answer, or null when it did not work:
 * then someone else may have changed it, and the page looks again. `counts` is for what the menu counts.
 */
export function useChange(title, take, { counts = true } = {}) {
    const office = useOfficeStore();
    const toast = useToast();
    const busy = ref('');

    async function send(key, request, done = '') {
        busy.value = key;
        try {
            const { data } = await request();
            take(data);
            if (counts) office.refreshMembers().catch(() => {});
            if (done) toast.add({ severity: 'success', summary: title(), detail: done, life: 2800 });

            return data;
        } catch (error) {
            toast.add({ severity: 'error', summary: title(), detail: errorText(error), life: 5000 });
            take(null);

            return null;
        } finally {
            busy.value = '';
        }
    }

    return { busy, send };
}
