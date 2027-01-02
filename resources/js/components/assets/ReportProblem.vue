<script setup>
import { ref, watch } from 'vue';
import api, { errorText } from '@/api';
import { HEIC_ACCEPT, withoutHeicToast } from '@/lib/heic';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Says what is wrong with an asset, with a photo when that says it better. */
const asset = defineModel('asset', { type: Object, default: null });
const emit = defineEmits(['reported']);
const office = useOfficeStore();
const toast = useToast();
const problem = ref('');
const photo = ref(null);
const picker = ref(null);
const busy = ref(false);

watch(asset, () => { problem.value = ''; photo.value = null; });

async function pick(event) {
    [photo.value = null] = await withoutHeicToast([event.target.files?.[0]], toast);
    event.target.value = '';
}
async function send() {
    busy.value = true;
    const body = new FormData();
    body.append('problem', problem.value.trim());
    if (photo.value) body.append('file', photo.value);
    try {
        await api.post(`/workspaces/${office.slug}/assets/${asset.value.ref}/problem`, body);
        toast.add({ severity: 'success', summary: asset.value.name, detail: 'The problem is reported.', life: 2600 });
        asset.value = null;
        office.refreshMembers().catch(() => {});
        emit('reported');
    } catch (error) {
        toast.add({ severity: 'error', summary: asset.value.name, detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog :visible="!!asset" modal :style="{ width: '28rem' }" class="smack-dialog" :header="`Problem with ${asset?.name || ''}`" @update:visible="asset = null">
        <form class="form-stack" @submit.prevent="send">
            <div class="field">
                <label for="asset-problem">What is wrong?</label>
                <Textarea id="asset-problem" v-model="problem" rows="3" maxlength="500" auto-resize fluid autofocus />
            </div>
            <div class="photo-pick">
                <input ref="picker" type="file" :accept="`image/jpeg,image/png,image/webp,${HEIC_ACCEPT}`" aria-label="Photo of the problem" hidden @change="pick">
                <Button :label="photo ? 'Change photo' : 'Add a photo'" icon="pi pi-camera" type="button" size="small" severity="secondary" @click="picker?.click()" />
                <span v-if="photo" class="fine">{{ photo.name }}</span>
            </div>
            <div class="dialog-actions">
                <Button label="Cancel" type="button" severity="secondary" @click="asset = null" />
                <Button label="Report" type="submit" :loading="busy" :disabled="!problem.trim()" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.photo-pick {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
}
</style>
