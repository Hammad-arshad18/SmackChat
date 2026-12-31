import { computed, reactive, ref, watch } from 'vue';
import { errorText } from '@/api';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/**
 * The person's own profile while Settings is open. It is held by the page and not by its section, so
 * what is typed stays while someone looks at another section, and the list can say it is not saved.
 */
export function useProfileForm() {
    const auth = useAuthStore();
    const office = useOfficeStore();
    const toast = useToast();
    const busy = ref(false);
    const form = reactive({ name: '', title: '', status_emoji: '', status_text: '', timezone: 'UTC' });

    const saved = () => ({
        name: auth.user?.name || '',
        title: auth.user?.title || '',
        status_emoji: auth.user?.status_emoji || '',
        status_text: auth.user?.status_text || '',
        timezone: auth.user?.timezone || Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
    });
    const dirty = computed(() => Object.entries(saved()).some(([key, value]) => (form[key] || '') !== value));
    const reset = () => Object.assign(form, saved());
    watch(() => auth.user, reset, { immediate: true });

    async function save() {
        busy.value = true;
        try {
            await auth.updateProfile({ ...form });
            await office.refreshMembers();
            toast.add({ severity: 'success', summary: 'Profile saved', detail: 'Your teammates will see the update.', life: 2500 });
        } catch (error) {
            toast.add({ severity: 'error', summary: 'Profile', detail: errorText(error), life: 3500 });
        } finally {
            busy.value = false;
        }
    }

    return reactive({ form, busy, dirty, reset, save });
}
