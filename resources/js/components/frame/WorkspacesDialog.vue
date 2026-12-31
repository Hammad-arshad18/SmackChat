<script setup>
/** The person's companies: goes to another one, or makes a new one. */
import { ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const visible = defineModel('visible', { type: Boolean, default: false });
const auth = useAuthStore();
const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const zones = Intl.supportedValuesOf ? Intl.supportedValuesOf('timeZone') : ['UTC', 'Asia/Dubai', 'Europe/London', 'America/New_York'];
const blank = () => ({ name: '', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC' });
const form = ref(blank());
const making = ref(false);
const busy = ref(false);

/* An owner may have added this person to a workspace since the page loaded. */
watch(visible, (open) => {
    if (!open) return;
    making.value = false;
    auth.refreshWorkspaces();
});

function go(slug) {
    visible.value = false;
    router.push(`/w/${slug}`);
}

async function create() {
    busy.value = true;
    try {
        const { data } = await api.post('/workspaces', form.value);
        await auth.fetchMe();
        form.value = blank();
        go(data.slug);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Workspace', detail: errorText(error), life: 3500 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal header="Your workspaces" :style="{ width: '28rem' }" class="smack-dialog">
        <div class="list rows">
            <button v-for="item in auth.user.workspaces" :key="item.slug" type="button" class="row-link" :class="{ 'is-open': item.slug === office.slug }" :aria-current="item.slug === office.slug || undefined" @click="go(item.slug)">
                <img v-if="item.logo_url" :src="item.logo_url" alt="" class="mark"><span v-else class="mark" aria-hidden="true">{{ item.name.slice(0, 1).toUpperCase() }}</span>
                <span class="two-lines"><strong>{{ item.name }}</strong><small class="role">{{ item.role }}</small></span>
                <i v-if="item.slug === office.slug" class="pi pi-check" aria-hidden="true" />
            </button>
        </div>
        <Button v-if="!making" label="New workspace" icon="pi pi-plus" severity="secondary" class="new" @click="making = true" />
        <form v-else class="form-stack new" @submit.prevent="create">
            <div class="field"><label for="workspace-name">Company or team name</label><InputText id="workspace-name" v-model="form.name" maxlength="80" fluid autofocus /></div>
            <div class="field"><label for="workspace-zone">Time zone</label><Select v-model="form.timezone" input-id="workspace-zone" :options="zones" filter fluid /></div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="making = false" />
                <Button type="submit" label="Create workspace" :loading="busy" :disabled="!form.name.trim() || busy" />
            </div>
        </form>
    </Dialog>
</template>

<style scoped>
.list {
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

.mark { font-weight: 600; object-fit: cover; }
.role { text-transform: capitalize; }
.row-link > .pi { color: var(--primary); }
.new { margin-top: 16px; }
</style>
