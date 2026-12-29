<script setup>
import { computed, ref, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import ApprovalsHint from '@/components/ApprovalsHint.vue';
import LetterAsk from '@/components/hr/LetterAsk.vue';
import LetterWrite from '@/components/hr/LetterWrite.vue';
import { LETTER_STATUS, letterFile } from '@/lib/hr';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { timeAgo } from '@/time';
import { useToast } from '@/toast';

/** Letters from HR: one's own, and everyone's for those who write them. Requests are decided on the Approvals page. */
const office = useOfficeStore();
const ui = useUiStore();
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
        const answer = (await api.get(base.value, { params: { of: tab.value, page: page.value, q: (tab.value === 'all' && words.value.trim()) || undefined } })).data;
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
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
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
const line = (row) => [row.number, row.addressed_to ? `for ${row.addressed_to}` : '', row.purpose, row.decision_note, row.signed_by && row.status === 'issued' ? `issued by ${row.signed_by}` : '', timeAgo(row.decided_at || row.asked_at)].filter(Boolean).join(' · ');
</script>

<template>
    <ApprovalsHint :count="data?.to_decide || 0" />
    <section class="panel asset-panel">
        <div class="asset-filters">
            <SelectButton v-if="writes" v-model="whose" :options="tabs" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="Whose letters" />
            <h2 v-else class="hr-group">My letters</h2>
            <div class="page-tools">
                <Button v-if="tab === 'mine'" label="Ask for a letter" icon="pi pi-plus" size="small" :disabled="!data?.templates.length" @click="asking = true" />
                <Button v-else label="Write a letter" icon="pi pi-plus" size="small" :disabled="!data" @click="writing = true" />
            </div>
        </div>
        <InputText v-if="tab === 'all'" v-model="words" class="asset-search" type="search" placeholder="Person, letter, number or code" aria-label="Search letters" maxlength="120" />
        <template v-if="failed"><p>{{ failed }}</p><Button label="Try again" size="small" severity="secondary" outlined @click="load" /></template>
        <Skeleton v-else-if="!data" height="10rem" border-radius="14px" />
        <ul v-else-if="data.letters.length" class="asset-list">
            <li v-for="row in data.letters" :key="row.ref" class="hr-row">
                <PersonAvatar v-if="tab === 'all'" :person="row.user" />
                <span v-else class="stat-icon"><i class="pi pi-file-edit" aria-hidden="true" /></span>
                <div class="setting-copy">
                    <strong>{{ row.name }}<template v-if="tab === 'all'"> · {{ row.user.name }}</template></strong>
                    <small>{{ line(row) }}</small>
                    <small v-if="tab === 'all' && !row.shared">Not shared with them</small>
                </div>
                <Tag :value="LETTER_STATUS[row.status].label" :severity="LETTER_STATUS[row.status].severity" />
                <span class="approval-actions">
                    <Button v-if="row.can.open" label="Open" size="small" severity="secondary" outlined :aria-label="`Open ${row.name} ${row.number}`" @click="open(row)" />
                    <Button v-if="row.can.cancel" :label="row.status === 'issued' ? 'Withdraw' : 'Cancel'" size="small" severity="secondary" text :aria-label="`${row.status === 'issued' ? 'Withdraw' : 'Cancel'} ${row.name}`" @click="cancel(row)" />
                </span>
            </li>
        </ul>
        <div v-else class="empty-mini"><i class="pi pi-file-edit" /><p>{{ tab === 'all' ? (words ? 'No letters match.' : 'No letters yet.') : data.templates.length ? 'You have no letters yet. Ask for one, such as an employment certificate.' : 'You have no letters yet.' }}</p></div>
        <div v-if="pages > 1" class="asset-pages">
            <Button icon="pi pi-chevron-left" text rounded aria-label="Previous page" :disabled="page <= 1" @click="turn(-1)" />
            <span class="fine">Page {{ page }} of {{ pages }}</span>
            <Button icon="pi pi-chevron-right" text rounded aria-label="Next page" :disabled="page >= pages" @click="turn(1)" />
        </div>
    </section>
    <LetterAsk v-model:visible="asking" :templates="data?.templates || []" @asked="load" />
    <LetterWrite v-model:visible="writing" :templates="data?.templates || []" @done="load" />
</template>
