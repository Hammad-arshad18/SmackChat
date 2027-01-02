<script setup>
import { computed, reactive, ref, watch } from 'vue';
import api, { errorText } from '@/api';
import SettingsSave from '@/components/settings/SettingsSave.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Where the company is and how to reach it, for the head of what it prints. */
const office = useOfficeStore();
const toast = useToast();
const busy = ref(false);
const KEYS = ['address', 'phone', 'email', 'website', 'registration'];
const form = reactive({});
const saved = computed(() => office.workspace.paper || {});
const changed = computed(() => KEYS.some((key) => (form[key] || '').trim() !== (saved.value[key] || '')));
watch(saved, (paper) => KEYS.forEach((key) => { form[key] = paper[key] || ''; }), { immediate: true });

async function save() {
    busy.value = true;
    try {
        const { data } = await api.put(`/workspaces/${office.slug}/paper`, Object.fromEntries(KEYS.map((key) => [key, form[key].trim() || null])));
        office.workspace = { ...office.workspace, paper: data.workspace.paper };
        toast.add({ severity: 'success', summary: 'Printed papers', detail: 'Saved. Everything you print has it from now on.', life: 2800 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Printed papers', detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <SettingsSection title="On printed papers" about="The head of letters, gate passes and supplies forms, beside your logo.">
        <form class="form-stack" @submit.prevent="save">
            <div class="field"><label for="paper-address">Address</label><Textarea id="paper-address" v-model="form.address" rows="2" maxlength="240" auto-resize fluid /></div>
            <div class="form-grid two">
                <div class="field"><label for="paper-phone">Phone</label><InputText id="paper-phone" v-model="form.phone" type="tel" maxlength="40" fluid /></div>
                <div class="field"><label for="paper-email">Email</label><InputText id="paper-email" v-model="form.email" type="email" maxlength="120" fluid /></div>
                <div class="field"><label for="paper-website">Website</label><InputText id="paper-website" v-model="form.website" maxlength="120" fluid /></div>
                <div class="field"><label for="paper-registration">Licence or tax number</label><InputText id="paper-registration" v-model="form.registration" maxlength="80" fluid /></div>
            </div>
            <SettingsSave :changed="changed" :busy="busy" />
        </form>
    </SettingsSection>
</template>
