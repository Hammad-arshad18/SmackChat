<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { useAssetRefresh } from '@/assets';
import AssetForm from '@/components/assets/AssetForm.vue';
import AssetPasses from '@/components/assets/AssetPasses.vue';
import AssetProblems from '@/components/assets/AssetProblems.vue';
import GatePassForm from '@/components/assets/GatePassForm.vue';
import ReportProblem from '@/components/assets/ReportProblem.vue';
import { assetStatus, EVENT_ICONS, eventText, problemsOf, RETIRED_REASONS } from '@/lib/assets';
import { expiryOf, shortDay } from '@/lib/employees';
import { payMoney } from '@/lib/payroll';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { isoDateInZone } from '@/time';
import { useToast } from '@/toast';

/** One asset: who has it, what it is, its problems and gate passes, and everything that happened to it. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const asset = ref(null);
const failed = ref('');
const editing = ref(false);
const sending = ref(false);
const reporting = ref(null);
const offices = ref([]);
const picker = ref(null);
const pickKind = ref('photo');
const uploading = ref('');
const base = computed(() => `/workspaces/${office.slug}/assets/${route.params.asset}`);
const can = computed(() => Object.fromEntries(['manage', 'assign', 'passes', 'prices'].map((part) => [part, office.can(`assets.${part}`)])));
const here = computed(() => ['stock', 'in_use'].includes(asset.value?.status));
const photos = computed(() => asset.value.files.filter((file) => file.kind === 'photo'));
const papers = computed(() => asset.value.files.filter((file) => file.kind === 'paper'));
const people = computed(() => office.members.filter((member) => member.id !== asset.value?.holder?.id).map((member) => ({ value: member.id, label: member.name })));
const facts = computed(() => [
    ['Tag number', asset.value.tag],
    ['Type', asset.value.category],
    ['Serial number', asset.value.serial],
    ['Office', asset.value.office],
    ['Supplier', asset.value.supplier],
    ['Bought on', shortDay(asset.value.bought_on)],
    ['Price', asset.value.price === null ? '' : payMoney(asset.value.price, asset.value.currency)],
    ['Spent on repairs', asset.value.spent.map((row) => payMoney(row.amount, row.currency)).join(' + ')],
].filter(([, value]) => value));

useAssetRefresh(load);
watch(() => route.params.asset, (next) => {
    if (!next) return;
    asset.value = null;
    load();
});

async function load() {
    const wanted = route.params.asset;
    try {
        const { data } = await api.get(base.value);
        if (wanted === route.params.asset) {
            asset.value = data.asset;
            failed.value = '';
        }

        return true;
    } catch (error) {
        if (wanted === route.params.asset && !asset.value) failed.value = errorText(error);

        return false;
    }
}

/** The small dialogs: they differ in a field or two. */
const STEPS = {
    give: { title: 'Who gets it?', path: 'give', button: 'Give', done: 'The handover is saved.' },
    back: { title: 'Take it back', path: 'take-back', button: 'Take back', done: 'It is in stock.' },
    retire: { title: 'Retire this asset', path: 'retire', button: 'Retire', done: 'It is retired.' },
    solve: { title: 'The problem is solved', path: 'problem', button: 'Solved', done: 'The problem is closed.' },
};
const step = ref('');
const busy = ref(false);
const form = reactive({ user_id: null, office_id: null, on: '', reason: 'scrapped', note: '' });
async function begin(name) {
    Object.assign(form, { user_id: null, office_id: asset.value.office_id, on: isoDateInZone(office.workspace.timezone), reason: 'scrapped', note: '' });
    step.value = name;
    if (name === 'back' && !offices.value.length) {
        // One office is no choice, and neither is a list that did not load.
        offices.value = (await api.get(`/workspaces/${office.slug}/assets/options`).catch(() => null))?.data.offices || [];
    }
}
async function finish() {
    const { path, done } = STEPS[step.value];
    const body = { on: form.on, note: form.note.trim() || null, user_id: form.user_id, office_id: form.office_id, reason: form.reason };
    await send(() => (step.value === 'solve' ? api.delete(`${base.value}/${path}`, { data: body }) : api.post(`${base.value}/${path}`, body)), done);
}
async function send(request, done) {
    busy.value = true;
    try {
        asset.value = (await request()).data.asset;
        step.value = '';
        // The count in the menu.
        office.refreshMembers().catch(() => {});
        toast.add({ severity: 'success', summary: asset.value.name, detail: done, life: 2600 });
    } catch (error) {
        toast.add({ severity: 'error', summary: asset.value.name, detail: errorText(error), life: 5000 });
        load();
    } finally {
        busy.value = false;
    }
}
function remove() {
    confirm.require({
        header: `Delete ${asset.value.name}?`,
        message: 'It was never used, so it is deleted with its files and cannot be brought back.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: async () => {
            try {
                await api.delete(base.value);
                router.replace(`/w/${office.slug}/assets`);
            } catch (error) {
                toast.add({ severity: 'error', summary: asset.value.name, detail: errorText(error), life: 5000 });
            }
        },
    });
}

const photoUrl = (file) => `/api${base.value}/files/${file.ref}`;
function choose(kind) {
    pickKind.value = kind;
    picker.value.accept = `${kind === 'photo' ? 'image/jpeg,image/png,image/webp' : '.pdf,.jpg,.jpeg,.png,.webp'},${HEIC_ACCEPT}`;
    picker.value.click();
}
async function upload(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) return;
    uploading.value = pickKind.value;
    const body = new FormData();
    body.append('kind', pickKind.value);
    body.append('file', file);
    await send(() => api.post(`${base.value}/files`, body), pickKind.value === 'photo' ? 'The photo is added.' : 'The file is added.');
    uploading.value = '';
}
function openFile(list, file) {
    ui.openMediaPreview({
        items: list.map((row) => ({ private: true, path: `${base.value}/files/${row.ref}`, name: row.name, extension: row.extension, kind: row.extension === 'pdf' ? 'file' : 'image' })),
        index: list.indexOf(file),
    });
}
function removeFile(file) {
    confirm.require({
        header: `Delete ${file.name}?`,
        message: 'The file is deleted and cannot be brought back.',
        rejectProps: { label: 'Keep it', severity: 'secondary', text: true },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => send(() => api.delete(`${base.value}/files/${file.ref}`), 'The file is deleted.'),
    });
}
</script>

<template>
    <div class="page asset-page asset-one">
        <Button label="Assets" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push(`/w/${office.slug}/assets`)" />
        <section v-if="failed" class="panel"><p>{{ failed }}</p></section>
        <Skeleton v-else-if="!asset" height="16rem" border-radius="22px" />
        <template v-else>
            <section class="panel asset-head">
                <div class="asset-title">
                    <h1>{{ asset.name }}</h1>
                    <Tag :value="assetStatus(asset).label" :severity="assetStatus(asset).severity" />
                </div>
                <div v-if="asset.holder" class="asset-now">
                    <PersonAvatar :person="asset.holder" />
                    <div class="setting-copy">
                        <strong>{{ asset.holder.name }}</strong>
                        <small>{{ asset.holder.here ? `Has it${asset.held_since ? ` since ${shortDay(asset.held_since)}` : ''}` : 'Left the company and still has to return it' }}</small>
                    </div>
                </div>
                <p v-if="asset.out" class="settings-note">
                    <i class="pi pi-sign-out" aria-hidden="true" />
                    <span>At {{ asset.out.destination }}{{ asset.out.expected_on ? `, expected back on ${shortDay(asset.out.expected_on)}` : '' }}. <RouterLink class="text-link" :to="`/w/${office.slug}/assets/passes/${asset.out.ref}`">Open {{ asset.out.number }}</RouterLink></span>
                </p>
                <div v-if="asset.problem && here" class="settings-note asset-trouble">
                    <i class="pi pi-exclamation-triangle" aria-hidden="true" />
                    <span><strong>{{ asset.problem }}</strong></span>
                    <Button v-if="can.manage" label="Solved" size="small" severity="secondary" text @click="begin('solve')" />
                </div>
                <div v-if="can.manage || can.assign || can.passes" class="asset-actions">
                    <template v-if="here">
                        <Button v-if="can.assign" :label="asset.holder ? 'Give to someone else' : 'Give to someone'" icon="pi pi-user" size="small" @click="begin('give')" />
                        <Button v-if="can.assign && asset.holder" label="Take back" icon="pi pi-replay" size="small" severity="secondary" outlined @click="begin('back')" />
                        <Button v-if="can.passes" label="Gate pass" icon="pi pi-sign-out" size="small" severity="secondary" outlined @click="sending = true" />
                        <Button v-if="can.manage && !asset.problem" label="Report a problem" size="small" severity="secondary" text @click="reporting = asset" />
                    </template>
                    <Button v-if="can.manage && asset.status === 'retired'" label="Put back in stock" icon="pi pi-undo" size="small" severity="secondary" outlined :loading="busy" @click="send(() => api.post(`${base}/restore`), 'It is in stock.')" />
                    <Button v-if="can.manage" label="Edit details" size="small" severity="secondary" text @click="editing = true" />
                    <Button v-if="can.manage && here" label="Retire" size="small" severity="secondary" text @click="begin('retire')" />
                    <Button v-if="can.manage && asset.can_delete" label="Delete" size="small" severity="danger" text @click="remove" />
                </div>
            </section>

            <div class="asset-columns">
                <section class="panel">
                    <header class="card-head"><h2>History</h2></header>
                    <ol class="asset-events">
                        <li v-for="event in asset.events" :key="event.id">
                            <span class="asset-event-icon"><i :class="['pi', EVENT_ICONS[event.type] || 'pi-circle']" aria-hidden="true" /></span>
                            <div class="setting-copy">
                                <strong>{{ eventText(event) }}</strong>
                                <small v-if="event.note" class="asset-said">{{ event.note }}</small>
                                <small>{{ shortDay(event.on) }} · by {{ event.by }}<template v-if="event.pass"> · <RouterLink class="text-link" :to="`/w/${office.slug}/assets/passes/${event.pass.ref}`">{{ event.pass.number }}</RouterLink></template></small>
                            </div>
                        </li>
                    </ol>
                </section>
                <div class="asset-side">
                    <section class="panel">
                        <header class="card-head"><h2>Details</h2></header>
                        <div class="detail-rows">
                            <div v-for="[name, value] in facts" :key="name"><span>{{ name }}</span><strong>{{ value }}</strong></div>
                            <div v-if="asset.warranty_until"><span>Warranty until</span><strong>{{ shortDay(asset.warranty_until) }} <Tag v-if="expiryOf(asset.warranty_until)" :value="expiryOf(asset.warranty_until).label" :severity="expiryOf(asset.warranty_until).severity === 'danger' ? 'secondary' : 'warn'" /></strong></div>
                        </div>
                        <p v-if="asset.note" class="leave-reason asset-note">{{ asset.note }}</p>
                    </section>
                    <section class="panel">
                        <header class="card-head"><h2>Problems</h2></header>
                        <AssetProblems :problems="problemsOf(asset.events)" />
                    </section>
                    <section class="panel">
                        <header class="card-head"><h2>Gate passes</h2></header>
                        <AssetPasses :passes="asset.passes" />
                    </section>
                    <section class="panel">
                        <header class="card-head"><h2>{{ can.prices ? 'Photos and papers' : 'Photos' }}</h2></header>
                        <input ref="picker" type="file" aria-label="File" hidden @change="upload">
                        <div v-if="photos.length" class="asset-photos">
                            <div v-for="file in photos" :key="file.ref">
                                <button type="button" :aria-label="`Open ${file.name}`" @click="openFile(photos, file)"><img :src="photoUrl(file)" alt="" loading="lazy"></button>
                                <Button v-if="can.manage" icon="pi pi-trash" rounded size="small" severity="secondary" :aria-label="`Delete ${file.name}`" @click="removeFile(file)" />
                            </div>
                        </div>
                        <ul v-if="papers.length" class="asset-list">
                            <li v-for="file in papers" :key="file.ref">
                                <div class="setting-copy"><strong>{{ file.name }}</strong></div>
                                <Button label="Open" size="small" severity="secondary" outlined :aria-label="`Open ${file.name}`" @click="openFile(papers, file)" />
                                <Button v-if="can.manage" icon="pi pi-trash" size="small" text rounded severity="danger" :aria-label="`Delete ${file.name}`" @click="removeFile(file)" />
                            </li>
                        </ul>
                        <p v-if="!asset.files.length" class="fine">{{ can.prices ? 'No files yet. Whoever has the asset can see its photos, but not its papers.' : 'No photos yet.' }}</p>
                        <div v-if="can.manage" class="asset-actions">
                            <Button label="Add photo" icon="pi pi-camera" size="small" severity="secondary" outlined :loading="uploading === 'photo'" @click="choose('photo')" />
                            <Button v-if="can.prices" label="Add invoice" icon="pi pi-file" size="small" severity="secondary" outlined :loading="uploading === 'paper'" @click="choose('paper')" />
                        </div>
                    </section>
                </div>
            </div>
        </template>

        <AssetForm v-model:visible="editing" :asset="asset" @saved="(saved) => { asset = saved; }" />
        <GatePassForm v-model:visible="sending" :asset="asset" />
        <ReportProblem v-model:asset="reporting" @reported="load" />
        <Dialog :visible="!!step" modal :style="{ width: '28rem' }" class="smack-dialog" :header="STEPS[step]?.title" @update:visible="step = ''">
            <form v-if="step" class="form-stack" @submit.prevent="finish">
                <div v-if="step === 'give'" class="field"><label id="step-person">Person</label><Select v-model="form.user_id" :options="people" option-label="label" option-value="value" filter placeholder="Choose someone" aria-labelledby="step-person" fluid /></div>
                <div v-if="step === 'back' && offices.length > 1" class="field"><label id="step-office">Kept at</label><Select v-model="form.office_id" :options="offices" option-label="name" option-value="id" aria-labelledby="step-office" fluid /></div>
                <div v-if="step === 'retire'" class="field"><span id="step-reason" class="form-label">Why?</span><SelectButton v-model="form.reason" :options="RETIRED_REASONS" option-label="label" option-value="value" :allow-empty="false" aria-labelledby="step-reason" /></div>
                <div v-if="step !== 'solve'" class="field"><label for="step-date">Date</label><DateField v-model="form.on" input-id="step-date" required /></div>
                <div class="field"><label for="step-note">Note (optional)</label><InputText id="step-note" v-model="form.note" maxlength="500" :placeholder="step === 'give' ? 'With charger and bag' : ''" autocomplete="off" fluid /></div>
                <div class="dialog-actions">
                    <Button label="Cancel" type="button" text severity="secondary" @click="step = ''" />
                    <Button :label="STEPS[step].button" type="submit" :loading="busy" :disabled="(step === 'give' && !form.user_id) || (step !== 'solve' && !form.on)" />
                </div>
            </form>
        </Dialog>
    </div>
</template>
