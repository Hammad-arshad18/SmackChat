<script setup>
/** Joining a workspace from the link in an invite: with a new account, or with the one that is signed in. */
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { ensureCsrf, errorText } from '@/api';
import OutsidePage from '@/components/auth/OutsidePage.vue';
import SamplePane from '@/components/auth/SamplePane.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { isPhone, openInviteLink } from '@/lib/phoneApp';
import { sendFromPlace } from '@/lib/place';
import { useAuthStore } from '@/stores/auth';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();
const invite = ref(null);
const error = ref('');
const loadError = ref('');
const busy = ref(false);
const form = ref({ name: '', password: '', password_confirmation: '' });

const facts = ['Channels, threads, and direct messages', 'A floor clock that files your day', 'Searchable history, end-to-end encrypted'];
const title = computed(() => {
    if (loadError.value) return 'This invite is not available';
    if (!invite.value) return 'You are invited';

    return invite.value.open ? `Join ${invite.value.workspace}` : 'This invite has expired';
});
const appLink = isPhone(window.navigator) ? openInviteLink(window.location.origin, route.params.token) : null;
const roleLabel = computed(() => (invite.value?.role || 'member').replace(/^\w/, (letter) => letter.toUpperCase()));

onMounted(async () => {
    try {
        const { data } = await api.get(`/invitations/${route.params.token}`);
        invite.value = data.invitation;
    } catch (caught) {
        loadError.value = errorText(caught, 'This invite could not be found.');
    }
});

async function accept() {
    error.value = '';
    busy.value = true;
    try {
        await ensureCsrf();
        const payload = auth.user ? {} : form.value;
        const { data } = await sendFromPlace((coords) => api.post(`/invitations/${route.params.token}/accept`, { ...payload, ...coords }));
        const password = auth.user ? null : form.value.password;
        await auth.adopt(data.user, password);
        router.push(`/w/${data.workspace_slug}`);
    } catch (caught) {
        error.value = errorText(caught);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <OutsidePage :title="title">
        <template #lead>
            <p v-if="loadError">{{ loadError }}</p>
            <p v-else-if="!invite">Checking the invite…</p>
            <p v-else-if="!invite.open">Ask the owner or an admin of {{ invite.workspace }} to send a fresh one. They expire after 14 days.</p>
            <p v-else-if="auth.user">You are signed in. Accept the invite to join the workspace.</p>
            <p v-else>Create your account. This invite is tied to the email below. Set a password to finish.</p>
        </template>
        <template #pane><SamplePane :facts="facts" /></template>

        <Button v-if="loadError" label="Go to login" fluid @click="router.push('/login')" />
        <Button v-else-if="invite && !invite.open" label="Back to login" severity="secondary" fluid @click="router.push('/login')" />
        <template v-else-if="invite">
            <UiFacts class="invite" :items="[{ label: 'Invited', value: invite.email }, { label: 'Access', value: roleLabel }, { label: 'Signed in as', value: auth.user?.email }]" />

            <form class="form-stack" @submit.prevent="accept">
                <template v-if="!auth.user">
                    <div class="field"><label for="your-name">Your name</label><InputText id="your-name" v-model="form.name" placeholder="Ada Lovelace" autocomplete="name" fluid /></div>
                    <div class="field"><label for="password">Password</label><Password v-model="form.password" input-id="password" toggle-mask feedback placeholder="At least 8 characters" :input-props="{ autocomplete: 'new-password' }" fluid /></div>
                    <div class="field"><label for="password-again">Confirm password</label><Password v-model="form.password_confirmation" input-id="password-again" toggle-mask :feedback="false" :input-props="{ autocomplete: 'new-password' }" fluid /></div>
                </template>
                <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
                <Button type="submit" label="Join the workspace" :loading="busy" fluid />
            </form>

            <div v-if="!auth.user || appLink" class="after">
                <p v-if="!auth.user">Already have an account? <RouterLink :to="{ path: '/login', query: { next: `/invite/${route.params.token}` } }" class="text-link">Log in first</RouterLink></p>
                <p v-if="appLink">Have the SmackChat app on this phone? <a :href="appLink" class="text-link">Open the invite there</a></p>
            </div>
        </template>
    </OutsidePage>
</template>

<style scoped>
.invite {
    padding-block: 6px;
    border-block: 1px solid var(--line);
}

.after {
    display: grid;
    gap: 4px;
    color: var(--muted);
}
</style>
