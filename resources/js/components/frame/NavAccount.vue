<script setup>
/** Who is signed in, at the foot of the sidebar: pressing it opens the menu of their own things. Settings is one press away. */
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { turnOver } from '@/colorTheme';
import { unsentCount } from '@/outbox';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

const emit = defineEmits(['arrange', 'shortcuts']);
const auth = useAuthStore();
const office = useOfficeStore();
const ui = useUiStore();
const router = useRouter();
const confirm = useConfirm();
const menu = ref(null);

const items = computed(() => [
    { label: 'Profile and settings', icon: 'pi pi-user', command: () => router.push(`/w/${office.slug}/settings`) },
    { label: ui.isDark ? 'Light theme' : 'Dark theme', icon: ui.isDark ? 'pi pi-sun' : 'pi pi-moon', command: ({ originalEvent }) => turnOver(originalEvent, () => ui.toggleTheme()) },
    { label: 'Theme and colours', icon: 'pi pi-palette', command: () => { ui.themeOpen = true; } },
    { label: 'Arrange menu', icon: 'pi pi-sort-alt', command: () => emit('arrange') },
    { label: 'What is new in V2', icon: 'pi pi-book', command: () => router.push(`/w/${office.slug}/guide`) },
    { label: 'Keyboard shortcuts', icon: 'pi pi-key', command: () => emit('shortcuts') },
    { separator: true },
    { label: 'Log out', icon: 'pi pi-sign-out', command: logout },
]);

/** What was written and not sent yet is on this device only: logging out deletes it, so it asks first. */
function logout() {
    const waiting = unsentCount();
    if (!waiting) {
        signOut();
        return;
    }

    confirm.require({
        message: `${waiting === 1 ? 'A message has' : `${waiting} messages have`} not been sent yet. Logging out deletes ${waiting === 1 ? 'it' : 'them'} from this device.`,
        header: 'Log out',
        rejectProps: { label: 'Stay', severity: 'secondary', text: true },
        acceptProps: { label: 'Log out', severity: 'danger' },
        accept: signOut,
    });
}

async function signOut() {
    await auth.logout().catch(() => {});
    office.reset();
    router.push('/login');
}
</script>

<template>
    <div class="account">
        <button type="button" class="me" aria-label="Your account" aria-haspopup="menu" @click="menu.toggle($event)">
            <PersonAvatar :person="auth.user" />
            <span class="two-lines"><strong>{{ auth.user.name }}</strong><small>{{ auth.user.status_text || auth.user.title || 'Available' }}</small></span>
        </button>
        <RouterLink :to="`/w/${office.slug}/settings`" class="icon-btn" aria-label="Settings" v-tooltip.top="'Settings'"><i class="pi pi-sliders-h" aria-hidden="true" /></RouterLink>
        <Menu ref="menu" :model="items" popup />
    </div>
</template>

<style scoped>
.account {
    display: flex;
    flex: none;
    align-items: center;
    gap: 4px;
    margin-top: 6px;
    padding: 5px;
    border-radius: 14px;
    background: var(--glass);
    box-shadow: var(--sheet);
}

.me {
    display: flex;
    flex: 1;
    align-items: center;
    gap: 9px;
    min-width: 0;
    padding: 4px 4px 4px 8px;
    border: 0;
    border-radius: var(--radius-sm);
    background: transparent;
    color: var(--ink);
    text-align: left;
    cursor: pointer;
}

.me:hover { background: var(--hover-strong); }
.me strong { font-weight: 600; }
</style>
