<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import BrandMark from '@/components/BrandMark.vue';
import { useAuthStore } from '@/stores/auth';

const auth = useAuthStore();
const router = useRouter();
// Signed in, but in no workspace. /login would send them straight back here, so say so instead.
const stranded = ref(false);
const closed = computed(() => auth.user?.revoked_workspaces || []);
const creating = ref(false);
const busy = ref('');
const error = ref('');
const name = ref('');

async function open() {
    const slug = auth.user?.current_workspace?.slug || auth.user?.workspaces?.[0]?.slug;

    if (slug) {
        await router.replace(`/w/${slug}`);
    } else if (auth.user) {
        stranded.value = true;
    } else {
        await router.replace('/login');
    }
}

onMounted(async () => {
    if (!auth.ready) {
        await auth.fetchMe();
    }

    await open();
});

async function checkAgain() {
    busy.value = 'check';
    error.value = '';
    try {
        const { data } = await api.get('/me');
        auth.user = data.user;
        await open();
        if (stranded.value && !auth.user.workspaces.length) {
            error.value = closed.value.length ? 'Your access is still turned off.' : 'Still no workspace on this account.';
        }
    } catch (caught) {
        error.value = errorText(caught);
    } finally {
        busy.value = '';
    }
}

async function create() {
    busy.value = 'create';
    error.value = '';
    try {
        const { data } = await api.post('/workspaces', {
            name: name.value.trim(),
            timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
        });
        await auth.fetchMe();
        await router.replace(`/w/${data.slug}`);
    } catch (caught) {
        error.value = errorText(caught);
    } finally {
        busy.value = '';
    }
}

async function signOut() {
    busy.value = 'out';
    error.value = '';
    try {
        await auth.logout();
        await router.replace('/login');
    } catch (caught) {
        error.value = errorText(caught);
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <div v-if="stranded" class="invite-card-wrap no-workspace">
        <div class="invite-card">
            <BrandMark size="lg" />
            <div class="auth-card-head">
                <h2>{{ closed.length ? 'Your access was turned off' : 'You are not in a workspace' }}</h2>
                <p v-if="closed.length">
                    You are signed in as <strong>{{ auth.user?.email }}</strong>, but {{ closed.join(' and ') }} is closed to
                    this account for now. Ask the owner or an admin to turn your access on again.
                </p>
                <p v-else>
                    You are signed in as <strong>{{ auth.user?.email }}</strong>, but this account does not belong to a
                    workspace. Ask the owner or an admin to invite this email, or sign in with another account.
                </p>
            </div>

            <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

            <form v-if="creating" class="auth-form" @submit.prevent="create">
                <div class="field">
                    <label for="new-workspace">Company or team name</label>
                    <InputText id="new-workspace" v-model="name" maxlength="80" autofocus fluid />
                </div>
                <Button type="submit" label="Create workspace" icon="pi pi-plus" :loading="busy === 'create'" :disabled="!name.trim() || Boolean(busy)" fluid />
            </form>
            <template v-else>
                <Button label="Sign in with another account" icon="pi pi-sign-out" :loading="busy === 'out'" :disabled="Boolean(busy)" fluid @click="signOut" />
                <Button label="Check again" icon="pi pi-refresh" severity="secondary" outlined :loading="busy === 'check'" :disabled="Boolean(busy)" fluid @click="checkAgain" />
            </template>
            <Button :label="creating ? 'Back' : 'Open a new workspace instead'" severity="secondary" text size="small" :disabled="Boolean(busy)" @click="creating = !creating; error = ''" />
        </div>
    </div>
    <div v-else class="boot-screen">
        <BrandMark size="boot" />
        <strong>Opening your workspace</strong>
        <span>Finding the conversation…</span>
    </div>
</template>
