<script setup>
/** Makes a public or a private channel and opens it. */
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import ChannelPosting from '@/components/ChannelPosting.vue';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const visible = defineModel('visible', { type: Boolean, default: false });
const auth = useAuthStore();
const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const blank = () => ({ name: '', description: '', private: false, member_ids: [], posting: 'everyone', poster_ids: [] });
const form = ref(blank());
const busy = ref(false);
const others = computed(() => office.members.filter((person) => person.id !== auth.user.id));

async function create() {
    busy.value = true;
    try {
        const name = form.value.name.trim();
        const { data } = await api.post(`/workspaces/${office.slug}/channels`, form.value);
        visible.value = false;
        form.value = blank();
        await office.refreshChannels();
        router.push(`/w/${office.slug}/c/${data.slug}`);
        toast.add({ severity: 'success', summary: name ? `#${name}` : 'Channel ready', detail: 'The channel is open.', life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Channel', detail: errorText(error), life: 3500 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal header="New channel" :style="{ width: '30rem' }" class="smack-dialog">
        <form class="form-stack" @submit.prevent="create">
            <div class="field"><label for="channel-name">Name</label><InputText id="channel-name" v-model="form.name" fluid autofocus /></div>
            <div class="field"><label for="channel-about">What is it for?</label><Textarea id="channel-about" v-model="form.description" rows="2" auto-resize fluid /></div>
            <div class="switch-row">
                <div><strong>Private channel</strong><small>Only invited people can find and open it.</small></div>
                <ToggleSwitch v-model="form.private" aria-label="Private channel" />
            </div>
            <MultiSelect v-if="form.private" v-model="form.member_ids" :options="others" option-label="name" option-value="id" placeholder="Add people" display="chip" filter fluid>
                <template #option="{ option }"><div class="select-person"><PersonAvatar :person="option" /><span>{{ option.name }}</span></div></template>
            </MultiSelect>
            <ChannelPosting v-if="form.private && office.can('chat.moderate')" v-model:posting="form.posting" v-model:poster-ids="form.poster_ids" :people="office.members.filter((person) => form.member_ids.includes(person.id))" />
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="visible = false" />
                <Button type="submit" label="Create channel" :loading="busy" />
            </div>
        </form>
    </Dialog>
</template>
