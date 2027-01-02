import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import { useAuthStore } from '@/stores/auth';

/** What each step of signing in says. */
const WORDS = {
    login: { title: 'Log in to your workspace', action: 'Log in', icon: 'pi pi-sign-in' },
    register: { title: 'Open a workspace', action: 'Send verification code', icon: 'pi pi-envelope' },
    verify: { title: 'Check your email', action: 'Verify and open workspace', icon: 'pi pi-shield' },
    forgot: { title: 'Send a reset link', action: 'Email me a link', icon: 'pi pi-envelope' },
    reset: { title: 'Set a new password', action: 'Save new password', icon: 'pi pi-key' },
};

/**
 * The form of the sign-in page: logging in, opening a workspace with an email code, and a forgotten
 * password. What is typed lives here while the page is open. Who is signed in lives in the auth store.
 */
export function useSignIn() {
    const auth = useAuthStore();
    const router = useRouter();
    const route = useRoute();
    const queryMode = typeof route.query.mode === 'string' ? route.query.mode : '';
    const mode = ref(['register', 'forgot', 'reset'].includes(queryMode) ? queryMode : 'login');
    const step = ref('form');
    const error = ref('');
    const notice = ref('');
    const busy = ref(false);
    const resending = ref(false);
    const otp = ref('');
    const pendingEmail = ref('');
    const resetToken = ref(typeof route.query.token === 'string' ? route.query.token : '');
    const resetEmail = ref(typeof route.query.email === 'string' ? route.query.email : '');
    const form = ref({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
        workspace_name: '',
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    });
    const isRegister = computed(() => mode.value === 'register');
    const isRecovery = computed(() => mode.value === 'forgot' || mode.value === 'reset');
    const verifying = computed(() => isRegister.value && step.value === 'verify');
    const code = computed(() => String(otp.value || '').replace(/\D/g, '').slice(0, 6));
    const words = computed(() => WORDS[verifying.value ? 'verify' : mode.value]);

    function switchMode(next) {
        mode.value = next;
        step.value = 'form';
        error.value = '';
        notice.value = '';
        otp.value = '';
        pendingEmail.value = '';
    }

    async function submit() {
        error.value = '';
        notice.value = '';
        busy.value = true;
        try {
            if (mode.value === 'forgot') {
                const { data } = await api.post('/forgot-password', { email: form.value.email });
                notice.value = data.message || 'If that email belongs to an account, a reset link is on its way.';
                return;
            }

            if (mode.value === 'reset') {
                await api.post('/reset-password', {
                    token: resetToken.value,
                    email: resetEmail.value || form.value.email,
                    password: form.value.password,
                    password_confirmation: form.value.password_confirmation,
                });
                mode.value = 'login';
                form.value.password = '';
                form.value.password_confirmation = '';
                notice.value = 'Password updated. Log in with the new one.';
                router.replace({ path: '/login' });
                return;
            }

            if (mode.value === 'login') {
                await auth.login({ email: form.value.email, password: form.value.password });
                router.push(route.query.next || '/app');
                return;
            }

            if (verifying.value) {
                const slug = await auth.verifyRegistration({
                    email: pendingEmail.value || form.value.email,
                    code: code.value,
                    password: form.value.password,
                });
                router.push(`/w/${slug}`);
                return;
            }

            const result = await auth.register(form.value);
            pendingEmail.value = result.email || form.value.email;
            notice.value = result.message || `A six-digit code is on its way to ${pendingEmail.value}.`;
            step.value = 'verify';
            otp.value = '';
        } catch (caught) {
            error.value = errorText(caught, 'Check the form and try again.');
        } finally {
            busy.value = false;
        }
    }

    async function resend() {
        error.value = '';
        resending.value = true;
        try {
            const result = await auth.resendRegistrationCode(pendingEmail.value || form.value.email);
            notice.value = result.message || 'A fresh code is on its way.';
        } catch (caught) {
            error.value = errorText(caught, 'Could not resend the code.');
        } finally {
            resending.value = false;
        }
    }

    /** One of the seed accounts, on a developer's machine only. */
    function demo(email) {
        switchMode('login');
        form.value.email = email;
        form.value.password = 'password';
        submit();
    }

    function otherEmail() {
        step.value = 'form';
    }

    return {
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
    };
}
