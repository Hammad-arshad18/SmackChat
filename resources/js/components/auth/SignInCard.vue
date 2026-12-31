<script setup>
/** The form of the sign-in page. What it does is in signIn.js. This is how it looks. */
import { ref } from 'vue';
import DemoAccess from '@/components/auth/DemoAccess.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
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
const isDev = import.meta.env.DEV;
const origin = window.location.origin;
const onPhone = isPhone(window.navigator);
const qrOpen = ref(false);
</script>

<template>
    <UiPanel as="div" tone="lifted" pad="lg" class="signin-card">
        <template #title>
            <h2>{{ words.title }}</h2>
            <p v-if="verifying">
                Enter the six-digit code we sent to <strong>{{ pendingEmail }}</strong> to finish creating the workspace.
            </p>
            <p v-else-if="mode === 'forgot'">
                Tell us the email on the account and we’ll send a link to choose a new password.
            </p>
            <p v-else-if="mode === 'reset'">
                Pick a new password for <strong>{{ resetEmail }}</strong>. Every other device will be signed out.
            </p>
            <p v-else-if="isRegister">
                A company, a floor clock, and a place for the team to talk. We’ll verify your email before the workspace opens.
            </p>
            <p v-else>Pick up the conversation, the hours, and the day.</p>
        </template>

        <SelectButton
            v-if="!verifying && !isRecovery"
            :model-value="mode"
            :options="modes"
            option-label="label"
            option-value="value"
            :allow-empty="false"
            class="auth-mode"
            @update:model-value="switchMode"
        />

        <form class="auth-form" @submit.prevent="submit">
            <template v-if="verifying">
                <div class="field otp-field">
                    <label>Verification code</label>
                    <InputOtp v-model="otp" integer-only :length="6" class="auth-otp" />
                    <small class="fine">Codes expire in 10 minutes.</small>
                </div>
            </template>

            <template v-else-if="mode === 'forgot'">
                <div class="field">
                    <label>Work email</label>
                    <IconField>
                        <InputIcon class="pi pi-envelope" />
                        <InputText v-model="form.email" type="email" placeholder="you@company.com" autocomplete="username" fluid />
                    </IconField>
                </div>
            </template>

            <template v-else-if="mode === 'reset'">
                <div class="field">
                    <label>New password</label>
                    <Password
                        v-model="form.password"
                        :feedback="true"
                        toggle-mask
                        placeholder="At least 8 characters"
                        autocomplete="new-password"
                        prompt-label="Add a password"
                        weak-label="Keep going"
                        medium-label="Good"
                        strong-label="Strong"
                        input-class="auth-password-input"
                        fluid
                    />
                </div>

                <div class="field">
                    <label>Confirm password</label>
                    <Password
                        v-model="form.password_confirmation"
                        toggle-mask
                        :feedback="false"
                        placeholder="Repeat it"
                        autocomplete="new-password"
                        input-class="auth-password-input"
                        fluid
                    />
                </div>
            </template>

            <template v-else>
                <div v-if="isRegister" class="form-grid two">
                    <div class="field">
                        <label>Your name</label>
                        <InputText v-model="form.name" placeholder="Ada Lovelace" autocomplete="name" fluid />
                    </div>
                    <div class="field">
                        <label>Company</label>
                        <InputText v-model="form.workspace_name" placeholder="Northwind Studio" autocomplete="organization" fluid />
                    </div>
                </div>

                <div class="field">
                    <label>Work email</label>
                    <IconField>
                        <InputIcon class="pi pi-envelope" />
                        <InputText v-model="form.email" type="email" placeholder="you@company.com" autocomplete="username" fluid />
                    </IconField>
                </div>

                <div class="field">
                    <label>Password</label>
                    <Password
                        v-model="form.password"
                        :feedback="isRegister"
                        toggle-mask
                        :placeholder="isRegister ? 'At least 8 characters' : 'Your password'"
                        :autocomplete="isRegister ? 'new-password' : 'current-password'"
                        prompt-label="Add a password"
                        weak-label="Keep going"
                        medium-label="Good"
                        strong-label="Strong"
                        input-class="auth-password-input"
                        fluid
                    />
                </div>

                <div v-if="isRegister" class="field">
                    <label>Confirm password</label>
                    <Password
                        v-model="form.password_confirmation"
                        toggle-mask
                        :feedback="false"
                        placeholder="Repeat it"
                        autocomplete="new-password"
                        input-class="auth-password-input"
                        fluid
                    />
                </div>
            </template>

            <Message v-if="notice" severity="success" :closable="false">{{ notice }}</Message>
            <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>

            <Button
                type="submit"
                :label="words.action"
                :icon="words.icon"
                :loading="busy"
                :disabled="verifying && code.length !== 6"
                fluid
                class="auth-submit"
            />

            <div v-if="mode === 'login' && !verifying" class="otp-actions">
                <Button type="button" label="Forgot password?" text severity="secondary" @click="switchMode('forgot')" />
            </div>

            <div v-if="isRecovery" class="otp-actions">
                <Button type="button" label="Back to log in" text severity="secondary" @click="switchMode('login')" />
            </div>

            <div v-if="verifying" class="otp-actions">
                <Button type="button" label="Use a different email" text severity="secondary" @click="otherEmail" />
                <Button type="button" label="Resend code" text :loading="resending" @click="resend" />
            </div>
        </form>

        <DemoAccess v-if="isDev && !verifying && !isRecovery" @pick="demo" />

        <p v-if="mode === 'login'" class="auth-app">
            <template v-if="onPhone">
                <span>Have the SmackChat app on this phone?</span>
                <a :href="openAppLink(origin)">Open it there</a>
            </template>
            <template v-else>
                <span>Using the SmackChat app?</span>
                <button type="button" @click="qrOpen = true">Show the QR code</button>
            </template>
        </p>

        <p class="auth-legal">By continuing you agree to keep the workspace a decent place to work.</p>

        <QrDialog
            v-model:visible="qrOpen"
            :value="companyAddress(origin)"
            title="Connect your phone"
            detail="In the SmackChat app, choose Scan QR code."
            :caption="origin"
        >
            <p class="fine">You scan it once. Then you sign in with your own email and password.</p>
        </QrDialog>
    </UiPanel>
</template>

<style scoped>
.signin-card {
    width: min(430px, 100%);
}

.signin-card :deep(.ui-panel-title strong) {
    color: var(--text);
    font-weight: 600;
}
</style>
