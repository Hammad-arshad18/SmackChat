<script setup>
/**
 * A person beside the list of People: what everyone may know of them, and for whoever may, their
 * month, their work and their documents. The page above it does what the buttons ask for.
 */
import { computed, ref, watch } from 'vue';
import api from '@/api';
import MonthBars from '@/components/attendance/MonthBars.vue';
import MachineAccess from '@/components/MachineAccess.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import { categoryLabel } from '@/lib/documents';
import { EMPLOYMENT_TYPES, labelOf, shortDay } from '@/lib/employees';
import { permissionLabel, permissionsFor } from '@/lib/permissions';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { currentMonth, formatFullDay, formatMonth, minutesLabel } from '@/time';

const props = defineProps({
    person: { type: Object, required: true },
    // How they are said to be today: the words of the list.
    today: { type: String, default: '' },
    // `role`, `access`, `password` or `asking` while that is being changed.
    busy: { type: String, default: '' },
    canManage: { type: Boolean, default: false },
    canRemove: { type: Boolean, default: false },
});
const emit = defineEmits(['close', 'message', 'pay', 'role', 'access', 'reset', 'revoke', 'restore', 'remove']);
const office = useOfficeStore();
const auth = useAuthStore();
const menu = ref(null);
const month = currentMonth();
const days = ref(null);
const record = ref(null);

const me = computed(() => props.person.id === auth.user.id);
const full = computed(() => me.value || office.can('employees.view'));
// What waits for approval is not in the record yet.
const papers = computed(() => (record.value?.documents || []).filter((file) => file.status !== 'waiting'));
const extra = computed(() => permissionsFor(props.person.role, props.person.permissions));
const manager = computed(() => office.members.find((one) => one.id === record.value?.employee.manager_id)?.name);
const worked = computed(() => (days.value || []).reduce((sum, row) => sum + (row.work_minutes || 0), 0));
const role = computed(() => props.person.role.replace(/^\w/, (letter) => letter.toUpperCase()));
const roles = [{ label: 'Member', value: 'member' }, { label: 'Admin', value: 'admin' }];

/** Each part is asked for only by whoever may see it, and an answer that comes late is for someone else. */
watch(() => props.person.id, async (id) => {
    days.value = null;
    record.value = null;
    const mine = (ask, put) => ask.then(({ data }) => { if (id === props.person.id) put(data); }).catch(() => {});
    if (me.value || office.can('attendance.view')) mine(api.get(`/workspaces/${office.slug}/attendance`, { params: { month, user_id: id } }), (data) => { days.value = data.rows; });
    if (full.value) mine(api.get(`/workspaces/${office.slug}/employees/${id}`), (data) => { record.value = data; });
}, { immediate: true });

const items = computed(() => [
    ...(office.workspace.payroll?.enabled && (me.value || office.can('payroll.view')) ? [{ label: 'Pay', icon: 'pi pi-wallet', command: () => emit('pay') }] : []),
    ...(office.isOwner && props.person.role !== 'owner' ? [{ label: extra.value.length ? 'Change extra access' : 'Give extra access', icon: 'pi pi-key', command: () => emit('access') }] : []),
    ...(props.canManage ? [
        { label: 'Reset password', icon: 'pi pi-envelope', command: () => emit('reset') },
        props.person.access_revoked
            ? { label: 'Restore access', icon: 'pi pi-lock-open', command: () => emit('restore') }
            : { label: 'Revoke access', icon: 'pi pi-lock', class: 'menu-danger', command: () => emit('revoke') },
    ] : []),
    ...(props.canRemove ? [{ label: me.value ? 'Leave workspace' : 'Remove from workspace', icon: 'pi pi-sign-out', class: 'menu-danger', command: () => emit('remove') }] : []),
]);
</script>

<template>
    <UiPeek :title="person.name" :to="full ? `/w/${office.slug}/members/${person.ref}` : null" @close="emit('close')">
        <div class="peek-part first">
            <div class="record-head"><PersonAvatar :person="person" size="xlarge" /><div><h2>{{ person.name }}</h2><p>{{ person.title || person.email }}</p></div></div>
            <div class="peek-actions">
                <Button v-if="!me" label="Message" severity="secondary" @click="emit('message')" />
                <Button v-if="full" as="router-link" :to="`/w/${office.slug}/members/${person.ref}`" :label="me ? 'My details' : 'Details'" severity="secondary" />
                <Button v-if="items.length" icon="pi pi-ellipsis-h" severity="secondary" :aria-label="`More for ${person.name}`" aria-haspopup="menu" :loading="Boolean(busy) && busy !== 'role'" @click="menu.toggle($event)" />
                <Menu ref="menu" :model="items" popup />
            </div>
            <p v-if="person.access_revoked" class="revoked"><i class="pi pi-lock" aria-hidden="true" />They cannot open this workspace. They are still a member, and everything of theirs is kept.</p>
        </div>

        <section v-if="days" class="peek-part">
            <div class="part-head"><h3>{{ formatMonth(month) }}</h3><span>{{ minutesLabel(worked) }}</span></div>
            <MonthBars :rows="days" :month="month" :work-days="office.workspace.work_days" />
        </section>

        <section class="peek-part">
            <h3>Work</h3>
            <UiFacts :items="[
                { label: 'Today', value: today },
                { label: 'Status', value: [person.status_emoji, person.status_text].filter(Boolean).join(' ') },
                { label: 'Email', value: person.email },
                { label: 'Phone', value: record?.employee.phone },
                { label: 'Department', value: record?.employee.department },
                { label: 'Employee number', value: record?.employee.employee_number },
                { label: 'Type', value: labelOf(EMPLOYMENT_TYPES, record?.employee.employment_type) },
                { label: 'Manager', value: manager },
                { label: 'Employed since', value: shortDay(record?.employee.hired_on) },
                { label: 'Joined SmackChat', value: person.joined_at ? formatFullDay(person.joined_at) : '' },
            ]">
                <div v-if="office.isOwner && person.role !== 'owner'" class="role"><dt><label for="peek-role">Role</label></dt><dd><Select :model-value="person.role" input-id="peek-role" :options="roles" option-label="label" option-value="value" :loading="busy === 'role'" fluid @update:model-value="(value) => emit('role', value)" /></dd></div>
                <div v-else><dt>Role</dt><dd>{{ role }}</dd></div>
                <div v-if="extra.length"><dt>Extra access</dt><dd>{{ extra.map(permissionLabel).join(', ') }}</dd></div>
            </UiFacts>
            <MachineAccess v-if="office.can('attendance.setup')" :key="person.id" :person="person" />
        </section>

        <section v-if="papers.length" class="peek-part">
            <h3>Documents</h3>
            <RouterLink v-for="file in papers.slice(0, 6)" :key="file.id" :to="{ path: `/w/${office.slug}/members/${person.ref}`, hash: '#documents' }" class="paper">
                <i class="pi pi-file" aria-hidden="true" /><span>{{ file.name || categoryLabel(file.category) }}</span><small>{{ file.expires_on ? `Until ${shortDay(file.expires_on)}` : categoryLabel(file.category) }}</small>
            </RouterLink>
        </section>
    </UiPeek>
</template>

<style scoped>
.record-head { margin-bottom: 16px; }

.revoked {
    display: flex;
    gap: 8px;
    margin-top: 14px;
    color: var(--danger-ink);
}

.revoked .pi { margin-top: 1px; }

.part-head {
    display: flex;
    justify-content: space-between;
    margin-bottom: 12px;
}

.part-head h3 { font-size: var(--type-base); }

.role { align-items: center; }
.role dd { flex: 1; }

.paper {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 7px 0;
    text-decoration: none;
}

.paper .pi,
.paper small { color: var(--muted); }

.paper span {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.paper:hover span { text-decoration: underline; text-underline-offset: 2px; }
</style>
