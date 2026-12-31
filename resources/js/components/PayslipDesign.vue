<script setup>
import { computed, nextTick, onMounted, reactive, ref, useTemplateRef, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import UiState from '@/components/ui/UiState.vue';
import { ASSISTANT } from '@/lib/assistant';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { firstPage, isPdf, PdfError } from '@/lib/pdf';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** The company's letterhead under its payslips: upload it, let the company's AI fit the payslip to it, look, and use it. */
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();

/** Longer side of the picture that is sent: some 200 dots an inch. */
const PAGE = 2339;
const MARGINS = [
    { key: 'top', label: 'Top', max: 150 },
    { key: 'bottom', label: 'Bottom', max: 90 },
    { key: 'left', label: 'Left', max: 45 },
    { key: 'right', label: 'Right', max: 45 },
];
const FONTS = [{ label: 'Modern', value: 'sans' }, { label: 'Classic', value: 'serif' }];
const LOOKS = [{ label: 'Colour', value: 'filled' }, { label: 'Lines', value: 'lined' }, { label: 'Plain', value: 'plain' }];
const TITLES = [{ label: 'Left', value: 'left' }, { label: 'Middle', value: 'center' }, { label: 'Right', value: 'right' }];

const data = ref(null);
const failed = ref('');
const busy = ref('');
const picker = ref(null);
const open = ref(false);
const current = ref(null);
const design = reactive({});
const wish = ref('');
const drawing = ref(false);
const previewProblem = ref('');
const page = useTemplateRef('page');
const url = (path = '') => `/workspaces/${office.slug}/payroll/designs${path}`;
const used = computed(() => data.value?.designs.find((row) => row.active) || null);
const waiting = computed(() => data.value?.designs.find((row) => !row.active) || null);
const ai = computed(() => data.value?.ai);

onMounted(load);
async function load() {
    try {
        data.value = (await api.get(url())).data;
        failed.value = '';
    } catch (error) {
        failed.value = errorText(error);
    }
}

const complain = (error) => toast.add({ severity: 'error', summary: 'Payslip design', detail: (error instanceof PdfError ? error.message : errorText(error)) || 'That did not work. Try again, or use a picture of the page.', life: 6000 });

async function run(key, action) {
    busy.value = key;
    try {
        await action();

        return true;
    } catch (error) {
        complain(error);

        return false;
    } finally {
        busy.value = '';
    }
}

/* ---- the letterhead ---- */

async function pick(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) return;
    if (/\.(docx?|odt|pages)$/i.test(file.name)) {
        toast.add({ severity: 'warn', summary: 'Save it as a PDF first', detail: 'Open the letterhead in the program it was made with, choose Save as or Export, and pick PDF.', life: 7000 });

        return;
    }

    await run('upload', async () => {
        const body = new FormData();
        if (isPdf(file)) {
            const canvas = await firstPage(file, PAGE);
            body.append('letterhead', await new Promise((resolve) => { canvas.toBlob(resolve, 'image/jpeg', 0.92); }), 'letterhead.jpg');
        } else {
            body.append('letterhead', file);
        }
        data.value = (await api.post(url(), body)).data;
        edit(waiting.value);
    });
}

function edit(row) {
    current.value = row;
    Object.assign(design, row.design);
    wish.value = '';
    previewProblem.value = '';
    open.value = true;
    nextTick(draw);
}

/* ---- the preview ---- */

let round = 0;
let timer = null;
watch(design, () => {
    clearTimeout(timer);
    if (open.value) timer = setTimeout(draw, 350);
});

/** The real PDF, drawn here: what is on the screen is what will be printed. */
async function draw() {
    const mine = ++round;
    drawing.value = true;
    try {
        const { data: bytes } = await api.post(url(`/${current.value.id}/preview`), { ...design }, { responseType: 'blob' });
        const canvas = await firstPage(bytes, 1500);
        // Another change came in between, or the window was closed.
        if (mine !== round || !page.value) return;
        page.value.width = canvas.width;
        page.value.height = canvas.height;
        page.value.getContext('2d').drawImage(canvas, 0, 0);
        previewProblem.value = '';
    } catch {
        if (mine === round) previewProblem.value = 'The preview could not be made. Try again in a moment.';
    } finally {
        if (mine === round) drawing.value = false;
    }
}

/* ---- the company's AI ---- */

const ask = () => run('ask', async () => {
    const id = current.value.id;
    const { data: answer } = await api.post(url(`/${id}/ask`), { wish: wish.value.trim() || null });
    if (current.value?.id !== id || !open.value) return;
    Object.assign(design, answer.design);
    wish.value = '';
});

async function use() {
    if (await run('use', async () => { data.value = (await api.post(url(`/${current.value.id}/use`), { ...design })).data; })) {
        open.value = false;
        toast.add({ severity: 'success', summary: 'Payslip design', detail: 'Payslips are on your letterhead now.', life: 3200 });
    }
}

function remove(row) {
    confirm.require({
        header: row.active ? 'Go back to the standard payslip?' : 'Delete this letterhead?',
        message: row.active ? 'Payslips are printed without your letterhead again. The figures stay the same.' : 'It is not in use. The payslips stay as they are.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: row.active ? 'Remove letterhead' : 'Delete', severity: 'danger' },
        accept: () => run('remove', async () => { data.value = (await api.delete(url(`/${row.id}`))).data; }),
    });
}
</script>

<template>
    <SettingsSection title="Payslip design" :about="`Put payslips on your own letterhead. Colours, margins and style are fitted to it${ai?.enabled ? `, by ${ai.provider} if you like` : ''}, and you see it before it is used.`">
        <template #end>
            <input ref="picker" type="file" :accept="`.pdf,.jpg,.jpeg,.png,.doc,.docx,${HEIC_ACCEPT}`" aria-label="Letterhead" hidden @change="pick">
            <Button v-if="data" :label="used ? 'New letterhead' : 'Upload letterhead'" icon="pi pi-upload" size="small" severity="secondary" :loading="busy === 'upload'" @click="picker.click()" />
        </template>
        <SettingsWait v-if="!data" :failed="failed" class="waits" @retry="load" />
        <template v-else>
            <SettingRow :label="used ? 'Your letterhead' : 'Standard payslip'" :help="used ? 'On every payslip, older ones too when they are opened again.' : 'With your logo and company name. A PDF, or a picture of the whole page, works best for a letterhead.'">
                <UiState tone="in">In use</UiState>
                <template v-if="used">
                    <Button label="Change" size="small" severity="secondary" aria-label="Change the payslip design" @click="edit(used)" />
                    <Button label="Remove" size="small" severity="danger" text aria-label="Remove the letterhead" @click="remove(used)" />
                </template>
            </SettingRow>
            <SettingRow v-if="waiting" label="New letterhead" help="Not used yet. Look at it and choose.">
                <UiState tone="warn">Waiting</UiState>
                <Button label="Open" size="small" severity="secondary" aria-label="Open the new letterhead" @click="edit(waiting)" />
                <Button label="Delete" size="small" severity="danger" text aria-label="Delete the new letterhead" @click="remove(waiting)" />
            </SettingRow>
        </template>

        <Dialog v-model:visible="open" modal :style="{ width: '62rem' }" class="smack-dialog" header="Payslip on your letterhead">
            <div class="studio">
                <figure class="preview" :aria-busy="drawing">
                    <canvas ref="page" role="img" aria-label="A made-up payslip on your letterhead" />
                    <i v-if="drawing || busy === 'ask'" class="pi pi-spinner pi-spin" aria-hidden="true" />
                    <figcaption :class="{ 'danger-text': previewProblem }">{{ previewProblem || 'A made-up payslip. The letterhead is on every page.' }}</figcaption>
                </figure>

                <div class="choices">
                    <section class="ask">
                        <template v-if="ai.enabled">
                            <div class="field">
                                <label for="design-wish">Anything it should know? (optional)</label>
                                <Textarea id="design-wish" v-model="wish" maxlength="300" rows="2" auto-resize placeholder="Use the gold from our logo, and keep it simple" fluid />
                            </div>
                            <Button :label="`Design it with ${ai.provider}`" severity="secondary" :loading="busy === 'ask'" @click="ask" />
                            <small>{{ ai.sees ? 'The letterhead' : 'The size of its empty area and its main colour' }} and what you type are sent to {{ ai.company }}, on your own account. No names and no salaries. It counts as one of your {{ ASSISTANT }} messages today.</small>
                        </template>
                        <small v-else>It was fitted to the empty part of your letterhead. To have an AI design it too, turn on {{ ASSISTANT }} in Settings with your own Claude, ChatGPT or OpenCode key.</small>
                    </section>

                    <div class="field"><label id="design-look">Style</label><UiSegment v-model="design.look" :options="LOOKS" size="sm" aria-labelledby="design-look" /></div>
                    <div class="field"><label id="design-font">Letters</label><UiSegment v-model="design.font" :options="FONTS" size="sm" aria-labelledby="design-font" /></div>
                    <div class="field"><label id="design-title">Title</label><UiSegment v-model="design.title" :options="TITLES" size="sm" aria-labelledby="design-title" /></div>
                    <div class="row"><label for="design-accent">Colour</label><input id="design-accent" v-model="design.accent" type="color" class="colour"></div>
                    <div class="row"><label for="design-company">Print the company name</label><ToggleSwitch v-model="design.company" input-id="design-company" /></div>
                    <fieldset class="margins">
                        <legend>Space for the letterhead, in millimetres</legend>
                        <div v-for="side in MARGINS" :key="side.key" class="field">
                            <label :for="`design-${side.key}`">{{ side.label }}</label>
                            <InputNumber :model-value="design[side.key]" :input-id="`design-${side.key}`" :min="8" :max="side.max" show-buttons fluid @update:model-value="design[side.key] = $event ?? 8" />
                        </div>
                    </fieldset>
                </div>
            </div>
            <template #footer>
                <Button label="Cancel" severity="secondary" @click="open = false" />
                <Button :label="current?.active ? 'Save' : 'Use for payslips'" :loading="busy === 'use'" :disabled="busy === 'ask'" @click="use" />
            </template>
        </Dialog>
    </SettingsSection>
</template>

<style scoped>
.waits { margin-top: 14px; }

.studio {
    display: grid;
    grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr);
    align-items: start;
    gap: 24px;
}

.preview {
    position: sticky;
    top: 0;
    margin: 0;
}

.preview canvas {
    display: block;
    width: 100%;
    /* The shape of a page while there is none yet. */
    aspect-ratio: 210 / 297;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface-2);
}

.preview[aria-busy="true"] canvas { opacity: 0.55; }

.preview .pi-spinner {
    position: absolute;
    top: 38%;
    left: calc(50% - 12px);
    color: var(--primary);
    font-size: 24px;
}

.preview figcaption {
    margin-top: 8px;
    color: var(--muted);
    font-size: var(--type-sm);
    text-align: center;
}

.choices {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
}

.ask {
    display: grid;
    justify-items: start;
    gap: 10px;
    padding-bottom: 16px;
    border-bottom: 1px solid var(--line);
}

.ask > .field { width: 100%; }

.ask small {
    color: var(--muted);
    line-height: 1.45;
}

.row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    font-weight: 500;
}

.colour {
    width: 54px;
    height: var(--control);
    padding: 2px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    cursor: pointer;
}

.margins {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 10px 12px;
    margin: 0;
    padding: 0;
    border: 0;
}

.margins legend {
    margin-bottom: 8px;
    padding: 0;
    color: var(--muted-strong);
    font-weight: 500;
}

@media (max-width: 760px) {
    .studio { grid-template-columns: minmax(0, 1fr); }
    .preview { position: static; }
}
</style>
