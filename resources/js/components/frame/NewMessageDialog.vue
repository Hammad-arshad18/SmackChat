<script setup>
/** Opens the conversation with one colleague, and makes it when there is none yet. */
import { computed, ref } from 'vue';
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
const person = ref(null);
const others = computed(() => office.members.filter((one) => one.id !== auth.user.id));

async function start() {
    if (!person.value) return;

    try {
        const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: person.value });
        visible.value = false;
        person.value = null;
        await office.refreshChannels();
        router.push(`/w/${office.slug}/c/${data.slug}`);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Direct message', detail: errorText(error), life: 3500 });
    }
}
</script>

<template>
    <Dialog v-model:visible="visible" modal header="New direct message" :style="{ width: '26rem' }" class="smack-dialog">
        <form class="form-stack" @submit.prevent="start">
            <div class="field">
                <label for="dm-person">To</label>
                <Select v-model="person" input-id="dm-person" :options="others" option-label="name" option-value="id" placeholder="Choose a colleague" filter fluid>
                    <template #option="{ option }">
                        <div class="select-person">
                            <span class="presence-avatar" :class="{ online: option.online }"><PersonAvatar :person="option" /></span>
                            <span><strong>{{ option.name }}</strong><small>{{ option.title || option.email }}</small></span>
                        </div>
                    </template>
                </Select>
                <small>Only the two of you can read it.</small>
            </div>
            <div class="dialog-actions">
                <Button label="Cancel" severity="secondary" type="button" @click="visible = false" />
                <Button type="submit" label="Open conversation" :disabled="!person" />
            </div>
        </form>
    </Dialog>
</template>
