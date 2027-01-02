<script setup>
/**
 * Signing in, opening a workspace with an email code, and a forgotten password: one form with a day of
 * the product beside it. What the form does is in signIn.js. This is how it looks.
 */
import { computed, ref } from 'vue';
import DemoAccess from '@/components/auth/DemoAccess.vue';
import OutsidePage from '@/components/auth/OutsidePage.vue';
import SamplePane from '@/components/auth/SamplePane.vue';
import QrDialog from '@/components/QrDialog.vue';
import { companyAddress, isPhone, openAppLink } from '@/lib/phoneApp';
import { useSignIn } from '@/signIn';

const {
    mode,
    form,
    otp,
    code,
    error,
    notice,
    busy,
    resending,
    pendingEmail,
    resetEmail,
    isRegister,
    isRecovery,
    verifying,
    words,
    switchMode,
    submit,
    resend,
    demo,
    otherEmail,
} = useSignIn();

const modes = [
    { label: 'Log in', value: 'login' },
    { label: 'New workspace', value: 'register' },
];
const meter = { promptLabel: 'Add a password', weakLabel: 'Keep going', mediumLabel: 'Good', strongLabel: 'Strong' };
/** A password that is new is typed twice, and says how strong it is. */
const choosing = computed(() => isRegister.value || mode.value === 'reset');
const isDev = import.meta.env.DEV;
const origin = window.location.origin;
const onPhone = isPhone(window.navigator);
const qrOpen = ref(false);
</script>

<template>
    <OutsidePage :title="words.title" home>
        <template #lead>
            <p v-if="verifying">Enter the six-digit code we sent to <strong>{{ pendingEmail }}</strong> to finish creating the workspace.</p>
            <p v-else-if="mode === 'forgot'">Tell us the email on the account and we’ll send a link to choose a new password.</p>
            <p v-else-if="mode === 'reset'">Pick a new password for <strong>{{ resetEmail }}</strong>. Every other device will be signed out.</p>
            <p v-else-if="isRegister">A company, a floor clock, and a place for the team to talk. We’ll verify your email before the workspace opens.</p>
            <p v-else>Pick up the conversation, the hours, and the day.</p>
        </template>
        <template #pane><SamplePane /></template>

        <UiSegment v-if="!verifying && !isRecovery" :model-value="mode" :options="modes" aria-label="Log in or open a workspace" @update:model-value="switchMode" />

        <form class="form-stack" @submit.prevent="submit">
            <div v-if="verifying" class="field">
                <span id="code-label" class="form-label">Verification code</span>
                <InputOtp v-model="otp" integer-only :length="6" role="group" aria-labelledby="code-label" />
                <small>Codes expire in 10 minutes.</small>
            </div>
            <template v-else>
                <div v-if="isRegister" class="form-grid two">
                    <div class="field"><label for="your-name">Your name</label><InputText id="your-name" v-model="form.name" placeholder="Ada Lovelace" autocomplete="name" fluid /></div>
                    <div class="field"><label for="company">Company</label><InputText id="company" v-model="form.workspace_name" placeholder="Northwind Studio" autocomplete="organization" fluid /></div>
                </div>
                <div v-if="mode !== 'reset'" class="field">
                    <label for="email">Work email</label>
                    <InputText id="email" v-model="form.email" type="email" placeholder="you@company.com" autocomplete="username" fluid />
                </div>
                <div v-if="mode !== 'forgot'" class="field">
                    <label for="password">{{ mode === 'reset' ? 'New password' : 'Password' }}</label>
                    <Password v-model="form.password" input-id="password" toggle-mask :feedback="choosing" :placeholder="choosing ? 'At least 8 characters' : 'Your password'" :input-props="{ autocomplete: choosing ? 'new-password' : 'current-password' }" v-bind="meter" fluid />
                </div>
                <div v-if="choosing" class="field">
                    <label for="password-again">Confirm password</label>
                    <Password v-model="form.password_confirmation" input-id="password-again" toggle-mask :feedback="false" placeholder="Repeat it" :input-props="{ autocomplete: 'new-password' }" fluid />
                </div>
            </template>

            <Message v-if="notice" severity="success" :closable="false">{{ notice }}</Message>
            <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

            <Button type="submit" :label="words.action" :loading="busy" :disabled="verifying && code.length !== 6" fluid />

            <div v-if="verifying" class="ways">
                <button type="button" class="text-link" @click="otherEmail">Use a different email</button>
                <button type="button" class="text-link" :disabled="resending" @click="resend">{{ resending ? 'Sending…' : 'Resend code' }}</button>
            </div>
            <div v-else-if="!isRegister" class="ways">
                <button v-if="isRecovery" type="button" class="text-link" @click="switchMode('login')">Back to log in</button>
                <button v-else type="button" class="text-link" @click="switchMode('forgot')">Forgot password?</button>
            </div>
        </form>

        <DemoAccess v-if="isDev && !verifying && !isRecovery" @pick="demo" />

        <div class="after">
            <p v-if="mode === 'login' && onPhone">Have the SmackChat app on this phone? <a :href="openAppLink(origin)" class="text-link">Open it there</a></p>
            <p v-else-if="mode === 'login'">Using the SmackChat app? <button type="button" class="text-link" @click="qrOpen = true">Show the QR code</button></p>
            <p>By continuing you agree to keep the workspace a decent place to work.</p>
        </div>

        <QrDialog v-model:visible="qrOpen" :value="companyAddress(origin)" title="Connect your phone" detail="In the SmackChat app, choose Scan QR code." :caption="origin">
            <p class="fine">You scan it once. Then you sign in with your own email and password.</p>
        </QrDialog>
    </OutsidePage>
</template>

<style scoped>
.ways {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 4px 12px;
}

.after {
    display: grid;
    gap: 4px;
    color: var(--muted);
    font-size: var(--type-sm);
    line-height: 1.5;
}

@media (pointer: coarse) {
    .text-link { min-height: 32px; }
}
</style>
