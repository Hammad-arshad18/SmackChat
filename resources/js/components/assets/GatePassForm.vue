<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import SuggestField from '@/components/assets/SuggestField.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import { PASS_REASONS } from '@/lib/assets';
import { useOfficeStore } from '@/stores/office';
import { isoDateInZone } from '@/time';
import { useToast } from '@/toast';

/** A new gate pass: what leaves, why, where to, and when it is back. */
const visible = defineModel('visible', { type: Boolean, default: false });
const props = defineProps({ asset: { type: Object, default: null } });
const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const options = ref(null);
const busy = ref(false);
const chosen = ref([]);
const words = ref('');
const found = ref([]);
const form = reactive({ reason: 'repair', destination: '', to_office_id: null, contact: '', phone: '', carried_by: '', note: '', issued_on: '', comes_back: true, expected_on: '' });

const comesBack = computed(() => PASS_REASONS.find((row) => row.value === form.reason).back ?? form.comes_back);
const transfer = computed(() => form.reason === 'transfer');
const reasons = computed(() => PASS_REASONS.filter((row) => row.value !== 'transfer' || (options.value?.offices.length || 0) > 1));
const people = computed(() => office.members.map((member) => member.name));
const ready = computed(() => chosen.value.length && String(form.carried_by || '').trim() && form.issued_on && (transfer.value ? form.to_office_id : String(form.destination || '').trim()));
const offered = computed(() => found.value.filter((row) => !chosen.value.some((one) => one.ref === row.ref)).slice(0, 6));

watch(visible, async (open) => {
    if (!open) return;
    const today = isoDateInZone(office.workspace.timezone);
    Object.assign(form, { reason: 'repair', destination: '', to_office_id: null, contact: '', phone: '', carried_by: '', note: props.asset?.problem || '', issued_on: today, comes_back: true, expected_on: '' });
    chosen.value = props.asset ? [props.asset] : [];
    words.value = '';
    search();
    try {
        options.value = (await api.get(`/workspaces/${office.slug}/assets/options`)).data;
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Gate pass', detail: errorText(error), life: 4500 });
    }
});
// A place things went to before brings its contact.
watch(() => form.destination, (name) => {
    const place = options.value?.places.find((row) => row.destination === name);
    if (place) Object.assign(form, { contact: place.contact || '', phone: place.phone || '' });
});

let typing = null;
let asked = 0;
watch(words, () => {
    clearTimeout(typing);
    typing = setTimeout(search, 250);
});
async function search() {
    const mine = ++asked;
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/assets`, { params: { show: 'here', q: words.value.trim() || undefined } });
        if (mine === asked) found.value = data.assets;
    } catch {
        if (mine === asked) found.value = [];
    }
}
function add(row) {
    chosen.value = [...chosen.value, row];
    if (!form.note && row.problem && form.reason === 'repair') form.note = row.problem;
    words.value = '';
}

const clean = (value) => String(value || '').trim() || null;
async function save() {
    busy.value = true;
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/gate-passes`, {
            assets: chosen.value.map((row) => row.ref),
            reason: form.reason,
            destination: transfer.value ? null : clean(form.destination),
            to_office_id: transfer.value ? form.to_office_id : null,
            contact: clean(form.contact),
            phone: clean(form.phone),
            carried_by: clean(form.carried_by),
            note: clean(form.note),
            issued_on: form.issued_on,
            comes_back: comesBack.value,
            expected_on: comesBack.value ? form.expected_on || null : null,
        });
        visible.value = false;
        office.refreshMembers().catch(() => {});
        toast.add({ severity: 'success', summary: data.pass.number, detail: 'The gate pass is ready to print.', life: 3200 });
        router.push(`/w/${office.slug}/assets/passes/${data.pass.ref}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Gate pass', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '38rem' }" class="smack-dialog" header="New gate pass">
        <form class="form-stack" @submit.prevent="save">
            <div class="field">
                <label for="pass-search">What is leaving?</label>
                <ul v-if="chosen.length" class="chosen">
                    <li v-for="row in chosen" :key="row.ref">
                        <span><strong>{{ row.name }}</strong> <small>{{ row.tag }}</small></span>
                        <Button icon="pi pi-times" type="button" text size="small" severity="secondary" :aria-label="`Take ${row.name} off the gate pass`" @click="chosen = chosen.filter((one) => one.ref !== row.ref)" />
                    </li>
                </ul>
                <InputText id="pass-search" v-model="words" type="search" :placeholder="chosen.length ? 'Add another' : 'Name, tag, serial number or person'" autocomplete="off" fluid @keydown.enter.prevent="offered.length === 1 && add(offered[0])" />
                <ul v-if="offered.length && (words || !chosen.length)" class="offered">
                    <li v-for="row in offered" :key="row.ref">
                        <button type="button" @click="add(row)"><span><strong>{{ row.name }}</strong><small>{{ [row.tag, row.holder?.name || 'In stock'].join(', ') }}</small></span><i class="pi pi-plus" aria-hidden="true" /></button>
                    </li>
                </ul>
                <p v-else-if="words && !offered.length" class="fine">Nothing in the office matches.</p>
            </div>
            <div class="form-grid two">
                <div class="field"><label id="pass-reason">Reason</label><Select v-model="form.reason" :options="reasons" option-label="label" option-value="value" aria-labelledby="pass-reason" fluid /></div>
                <div v-if="transfer" class="field"><label id="pass-office">To which office?</label><Select v-model="form.to_office_id" :options="options.offices" option-label="name" option-value="id" aria-labelledby="pass-office" fluid /></div>
                <div v-else class="field"><label for="pass-destination">Going to</label><SuggestField v-model="form.destination" input-id="pass-destination" :suggestions="options?.places.map((row) => row.destination)" :placeholder="form.reason === 'repair' ? 'Repair shop' : undefined" /></div>
                <div class="field"><label for="pass-contact">Contact there</label><InputText id="pass-contact" v-model="form.contact" maxlength="120" autocomplete="off" fluid /></div>
                <div class="field"><label for="pass-phone">Phone</label><InputText id="pass-phone" v-model="form.phone" type="tel" maxlength="40" autocomplete="off" fluid /></div>
                <div class="field"><label for="pass-carrier">Carried by</label><SuggestField v-model="form.carried_by" input-id="pass-carrier" :suggestions="people" placeholder="Employee or driver" /></div>
                <div class="field"><label for="pass-date">Leaves on</label><DateField v-model="form.issued_on" input-id="pass-date" required /></div>
            </div>
            <div v-if="form.reason === 'other'" class="switch-row"><label for="pass-back">It comes back</label><ToggleSwitch v-model="form.comes_back" input-id="pass-back" /></div>
            <div v-if="comesBack" class="field"><label for="pass-expected">Expected back (optional)</label><DateField v-model="form.expected_on" input-id="pass-expected" /><p class="fine">You are reminded when this day has passed.</p></div>
            <UiNotice v-else>These assets will not come back, so they are retired now. Their history is kept.</UiNotice>
            <div class="field"><label for="pass-note">{{ form.reason === 'repair' ? 'What has to be repaired?' : 'Note' }}</label><Textarea id="pass-note" v-model="form.note" rows="2" maxlength="1000" auto-resize fluid /><p class="fine">Printed on the gate pass.</p></div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="visible = false" />
                <Button label="Make gate pass" type="submit" :loading="busy" :disabled="!ready" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.chosen,
.offered {
    margin: 0;
    padding: 0;
    list-style: none;
}

.chosen {
    display: grid;
    gap: 6px;
}

.chosen li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    min-height: var(--control);
    padding: 1px 2px 1px 10px;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface-2);
}

.chosen small,
.offered small { color: var(--muted); }

.offered {
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
}

.offered li + li { border-top: 1px solid var(--line-soft); }

.offered button {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    width: 100%;
    padding: 6px 10px;
    border: 0;
    background: none;
    color: var(--text);
    font: inherit;
    text-align: left;
    cursor: pointer;
}

.offered button:hover { background: var(--hover); }
.offered .pi { color: var(--muted); }

.offered span {
    display: grid;
    min-width: 0;
    overflow-wrap: anywhere;
}
</style>
