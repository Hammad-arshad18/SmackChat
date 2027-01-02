<script setup>
/** The photos of an asset, and for people who see prices its papers. */
import { computed, ref } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { useChange } from '@/records';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { useToast } from '@/toast';

const props = defineProps({ asset: { type: Object, required: true } });
/** With the asset as it is now, or with nothing when it has to be looked up again. */
const emit = defineEmits(['changed']);
const office = useOfficeStore();
const ui = useUiStore();
const toast = useToast();
const confirm = useConfirm();
const { busy, send } = useChange(() => props.asset.name, (data) => emit('changed', data?.asset ?? null));
const base = computed(() => `/workspaces/${office.slug}/assets/${props.asset.ref}/files`);
const manages = computed(() => office.can('assets.manage'));
const prices = computed(() => office.can('assets.prices'));
const photos = computed(() => props.asset.files.filter((file) => file.kind === 'photo'));
const papers = computed(() => props.asset.files.filter((file) => file.kind === 'paper'));
const picker = ref(null);
const kind = ref('photo');

function choose(what) {
    kind.value = what;
    picker.value.accept = `${what === 'photo' ? 'image/jpeg,image/png,image/webp' : '.pdf,.jpg,.jpeg,.png,.webp'},${HEIC_ACCEPT}`;
    picker.value.click();
}
async function upload(event) {
    const [file] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
    if (!file) return;
    const body = new FormData();
    body.append('kind', kind.value);
    body.append('file', file);
    send(kind.value, () => api.post(base.value, body), kind.value === 'photo' ? 'The photo is added.' : 'The file is added.');
}
function open(list, file) {
    ui.openMediaPreview({
        items: list.map((row) => ({ private: true, path: `${base.value}/${row.ref}`, name: row.name, extension: row.extension, kind: row.extension === 'pdf' ? 'file' : 'image' })),
        index: list.indexOf(file),
    });
}
function remove(file) {
    confirm.require({
        header: `Delete ${file.name}?`,
        message: 'The file is deleted and cannot be brought back.',
        rejectProps: { label: 'Keep it', severity: 'secondary' },
        acceptProps: { label: 'Delete', severity: 'danger' },
        accept: () => send('delete', () => api.delete(`${base.value}/${file.ref}`), 'The file is deleted.'),
    });
}
</script>

<template>
    <div class="asset-files">
        <input ref="picker" type="file" aria-label="File" hidden @change="upload">
        <div v-if="photos.length" class="photos">
            <div v-for="file in photos" :key="file.ref">
                <button type="button" class="photo" :aria-label="`Open ${file.name}`" @click="open(photos, file)"><img :src="`/api${base}/${file.ref}`" alt="" loading="lazy"></button>
                <Button v-if="manages" icon="pi pi-trash" size="small" severity="secondary" class="photo-delete" :aria-label="`Delete ${file.name}`" @click="remove(file)" />
            </div>
        </div>
        <ul v-if="papers.length" class="record-files">
            <li v-for="file in papers" :key="file.ref">
                <i class="pi pi-file" aria-hidden="true" />
                <span class="two-lines"><button type="button" :aria-label="`Open ${file.name}`" @click="open(papers, file)">{{ file.name }}</button></span>
                <Button v-if="manages" icon="pi pi-trash" size="small" text severity="secondary" :aria-label="`Delete ${file.name}`" @click="remove(file)" />
            </li>
        </ul>
        <p v-if="!asset.files.length" class="fine">{{ prices ? 'No files yet. Whoever has the asset can see its photos, but not its papers.' : 'No photos yet.' }}</p>
        <div v-if="manages" class="add">
            <Button label="Add photo" icon="pi pi-camera" size="small" severity="secondary" :loading="busy === 'photo'" @click="choose('photo')" />
            <Button v-if="prices" label="Add invoice" icon="pi pi-file" size="small" severity="secondary" :loading="busy === 'paper'" @click="choose('paper')" />
        </div>
    </div>
</template>

<style scoped>
.asset-files {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 10px;
}

.photos {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(92px, 1fr));
    gap: 8px;
    max-width: 640px;
}

.photos > div { position: relative; }

.photo {
    display: block;
    width: 100%;
    padding: 0;
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    cursor: pointer;
}

.photo img {
    display: block;
    width: 100%;
    aspect-ratio: 1;
    object-fit: cover;
}

.photo-delete.p-button.p-component {
    position: absolute;
    top: 5px;
    right: 5px;
}

@media (hover: hover) {
    .photos > div:not(:hover, :focus-within) .photo-delete { opacity: 0; }
}

.add {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
</style>
