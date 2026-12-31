<script setup>
import UiBar from '@/components/ui/UiBar.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import UiState from '@/components/ui/UiState.vue';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import HrWait from '@/components/hr/HrWait.vue';
import LetterAsk from '@/components/hr/LetterAsk.vue';
import LetterPeek from '@/components/hr/LetterPeek.vue';
import LetterWrite from '@/components/hr/LetterWrite.vue';
import { shortDay } from '@/lib/employees';
import { LETTER_STATUS, LETTER_TONES, letterFile } from '@/lib/hr';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useRefresh } from '@/refresh';
import { isoDate } from '@/time';
import { useToast } from '@/toast';
import { openBeside } from '@/page';

/** Letters from HR: one's own, and everyone's for those who write them. Requests are decided on the Approvals page. */
const office = useOfficeStore();
const ui = useUiStore();
const route = useRoute();
const router = useRouter();
const toast = useToast();
const confirm = useConfirm();
const writes = computed(() => office.can('hr.letters'));
const whose = ref(writes.value ? 'all' : 'mine');
const tab = computed(() => (writes.value ? whose.value : 'mine'));
const tabs = [{ value: 'all', label: 'Everyone' }, { value: 'mine', label: 'My letters' }];
const data = ref(null);
const failed = ref('');
const page = ref(1);
const words = ref('');
const asking = ref(false);
const writing = ref(false);
const pages = computed(() => Math.max(1, Math.ceil((data.value?.total || 0) / (data.value?.per_page || 1))));
const base = computed(() => `/workspaces/${office.slug}/hr/letters`);

useRefresh('smack-hr', load);
watch(tab, () => {
    data.value = null;
    page.value = 1;
    load();
});
let typing = null;
watch(words, () => {
    clearTimeout(typing);
    typing = setTimeout(() => {
        page.value = 1;
        load();
    }, 250);
});
let asked = 0;
async function load() {
    const mine = ++asked;
    try {
        const answer = (await api.get(base.value, { params: { of: tab.value, page: page.value, q: (tab.value === 'all' && words.value.trim().slice(0, 120)) || undefined } })).data;
        if (mine !== asked) return true;
        data.value = answer;
        failed.value = '';

        return true;
    } catch (error) {
        if (mine === asked && !data.value) failed.value = errorText(error);

        return false;
    }
}
function turn(by) {
    page.value += by;
    load();
}
const open = (row) => ui.openMediaPreview({ items: [{ private: true, path: `${base.value}/${row.ref}/pdf`, name: letterFile(row.number), extension: 'pdf', kind: 'file' }], index: 0 });
function cancel(row) {
    const issued = row.status === 'issued';
    confirm.require({
        header: issued ? `Withdraw ${row.number}?` : 'Cancel this request?',
        message: issued ? 'The letter is marked as no longer valid. Copies that were printed or sent stay as they are. This cannot be undone.' : 'HR no longer has to write it.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: issued ? 'Withdraw' : 'Cancel request', severity: 'danger' },
        accept: async () => {
            try {
                await api.post(`${base.value}/${row.ref}/cancel`);
                toast.add({ severity: 'success', summary: row.name, detail: issued ? 'Withdrawn.' : 'Request cancelled.', life: 2600 });
            } catch (error) {
                toast.add({ severity: 'error', summary: row.name, detail: errorText(error), life: 5000 });
            } finally {
                load();
            }
        },
    });
}
const dayOf = (time) => shortDay(isoDate(new Date(time)));
/** Which one is open beside the list. It is in the address, so going back and a refresh return to it. */
const selected = computed(() => data.value?.letters.find((row) => row.ref === route.query.letter) || null);
const select = (row) => openBeside(router, route, 'letter', row?.ref);
</script>

<template>
    <Teleport to="#hr-do" defer>
        <Button v-if="tab === 'mine'" label="Ask for a letter" icon="pi pi-plus" :disabled="!data?.templates.length" @click="asking = true" />
        <Button v-else label="Write a letter" icon="pi pi-plus" :disabled="!data" @click="writing = true" />
    </Teleport>
    <UiBar v-if="writes">
        <UiSegment v-model="whose" :options="tabs" aria-label="Whose letters" />
        <UiSearch v-if="tab === 'all'" v-model="words" placeholder="Person, letter, number or code" class="wide" />
        <span v-if="data" class="count-note">{{ data.total === 1 ? '1 letter' : `${data.total} letters` }}</span>
    </UiBar>
    <div v-if="data?.to_decide" class="hint"><ApprovalsHint :count="data.to_decide" /></div>

    <HrWait v-if="!data" :failed="failed" @again="load" />
    <div v-else class="table-wrap">
        <DataTable :value="data.letters" data-key="ref" class="opens" :table-style="{ minWidth: tab === 'all' ? '660px' : '480px' }" :row-class="(row) => ({ 'is-open': row.ref === selected?.ref })" @row-click="({ data: row }) => select(row)">
            <Column header="Letter">
                <template #body="{ data: row }"><button type="button" class="who letter" :aria-label="`Show ${row.name} ${row.number || ''}`" @click.stop="select(row)"><span class="two-lines"><strong>{{ row.name }}</strong><small>{{ row.number || 'No number yet' }}</small></span></button></template>
            </Column>
            <Column v-if="tab === 'all'" header="Person">
                <template #body="{ data: row }"><span class="who person"><PersonAvatar :person="row.user" /><span class="two-lines"><span>{{ row.user.name }}</span><small v-if="!row.shared">Not shared with them</small></span></span></template>
            </Column>
            <Column header="Addressed to" class="roomy" header-class="roomy"><template #body="{ data: row }"><span class="to">{{ row.addressed_to }}</span></template></Column>
            <Column header="Date" class="roomy" header-class="roomy"><template #body="{ data: row }"><span class="on">{{ dayOf(row.decided_at || row.asked_at) }}</span></template></Column>
            <Column header="State"><template #body="{ data: row }"><UiState :tone="LETTER_TONES[row.status]">{{ LETTER_STATUS[row.status].label }}</UiState></template></Column>
            <template #empty>{{ tab === 'all' ? (words ? 'No letters match.' : 'No letters yet.') : data.templates.length ? 'You have no letters yet. Ask for one, such as an employment certificate.' : 'You have no letters yet.' }}</template>
        </DataTable>
    </div>
    <div v-if="pages > 1" class="pages">
        <Button icon="pi pi-chevron-left" text severity="secondary" aria-label="Previous page" :disabled="page <= 1" @click="turn(-1)" />
        <span class="muted">Page {{ page }} of {{ pages }}</span>
        <Button icon="pi pi-chevron-right" text severity="secondary" aria-label="Next page" :disabled="page >= pages" @click="turn(1)" />
    </div>

    <Teleport to="#hr-peek" defer>
        <LetterPeek v-if="selected" :key="`${selected.ref}-${selected.status}`" :letter="selected" :path="`${base}/${selected.ref}/pdf`" @close="select(null)" @open="open(selected)" @cancel="cancel(selected)" />
    </Teleport>
    <LetterAsk v-model:visible="asking" :templates="data?.templates || []" @asked="load" />
    <LetterWrite v-model:visible="writing" :templates="data?.templates || []" @done="load" />
</template>

<style scoped>
.wide.find { flex-basis: 280px; }
.letter { min-width: 158px; }
.person { min-width: 146px; }

@media (max-width: 700px) {
    .letter,
    .person { min-width: 0; }
}

.on { white-space: nowrap; }
.hint { padding: 0 var(--edge) 14px; }

.to {
    display: block;
    max-width: 176px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.pages {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding-top: 12px;
}
</style>
