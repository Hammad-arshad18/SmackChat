<script setup>
/** Who is signed in, at the foot of the sidebar, with the menu of their own things and logging out. */
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import { unsentCount } from '@/outbox';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

const emit = defineEmits(['arrange', 'command']);
const auth = useAuthStore();
const office = useOfficeStore();
const router = useRouter();
const confirm = useConfirm();
const menu = ref(null);

const items = computed(() => [
    { label: 'Profile & settings', icon: 'pi pi-user', command: () => router.push(`/w/${office.slug}/settings`) },
    { label: 'Arrange menu', icon: 'pi pi-sort-alt', command: () => emit('arrange') },
    { label: 'Open command palette', icon: 'pi pi-search', command: () => emit('command') },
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
        icon: 'pi pi-sign-out',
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
    <div class="user-chip">
        <span class="presence-avatar online">
            <PersonAvatar :person="auth.user" />
        </span>
        <span class="user-copy">
            <strong>{{ auth.user.name }}</strong>
            <small>{{ auth.user.status_text || auth.user.title || 'Available' }}</small>
        </span>
        <button type="button" class="icon-btn ghost" aria-label="Your account" @click="menu.toggle($event)">
            <i class="pi pi-ellipsis-h" aria-hidden="true" />
        </button>
        <Menu ref="menu" :model="items" popup />
    </div>
</template>

<style scoped>
.user-chip {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 8px 6px 2px;
    border-top: 1px solid var(--sidebar-line);
    margin-top: 2px;
}

.user-chip .presence-avatar.online::after {
    box-shadow: 0 0 0 2px var(--sidebar);
}

.user-copy {
    flex: 1;
    min-width: 0;
    display: grid;
    gap: 1px;
}

.user-copy strong {
    font-size: 0.78rem;
    font-weight: 600;
    color: var(--sidebar-text);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.user-copy small {
    color: var(--sidebar-muted);
    font-size: 0.67rem;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
</style>
