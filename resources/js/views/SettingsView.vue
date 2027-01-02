<script setup>
/** Settings: a list of sections, and one of them beside it. The hash names it, so a refresh or a link opens the same one. */
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import AssetSettings from '@/components/AssetSettings.vue';
import AssistantSettings from '@/components/AssistantSettings.vue';
import AttendanceSettings from '@/components/AttendanceSettings.vue';
import FeatureSettings from '@/components/FeatureSettings.vue';
import FeedSettings from '@/components/FeedSettings.vue';
import HrSettings from '@/components/HrSettings.vue';
import LeaveSettings from '@/components/LeaveSettings.vue';
import PayrollSettings from '@/components/PayrollSettings.vue';
import RecruitmentSettings from '@/components/RecruitmentSettings.vue';
import StorageSettings from '@/components/StorageSettings.vue';
import SupplySettings from '@/components/SupplySettings.vue';
import AccountSettings from '@/components/settings/AccountSettings.vue';
import AppearanceSettings from '@/components/settings/AppearanceSettings.vue';
import DeviceAiSettings from '@/components/settings/DeviceAiSettings.vue';
import NotificationSettings from '@/components/settings/NotificationSettings.vue';
import ProfileSettings from '@/components/settings/ProfileSettings.vue';
import WorkspaceSettings from '@/components/settings/WorkspaceSettings.vue';
import { ASSISTANT } from '@/lib/assistant';
import { usePageName } from '@/page';
import { useProfileForm } from '@/profileForm';
import { useOfficeStore } from '@/stores/office';

const office = useOfficeStore();
const route = useRoute();
const router = useRouter();
const stage = ref(null);
const profile = useProfileForm();

/** A company that does not use something has no section for it. It is turned on under Features, whose links open one that is off. */
const uses = (key) => () => Boolean(office.workspace?.[key]?.enabled) || route.hash === `#${key}`;
const SETS_UP = ['hr.setup', 'payroll.setup', 'assets.setup', 'supplies.setup', 'recruitment.setup', 'feed.setup'];
const GROUPS = [
    {
        label: 'Personal',
        items: [
            { id: 'profile', label: 'Profile', page: ProfileSettings },
            { id: 'appearance', label: 'Appearance', page: AppearanceSettings },
            { id: 'notifications', label: 'Notifications', page: NotificationSettings },
            { id: 'ai', label: 'On-device AI', page: DeviceAiSettings },
            { id: 'account', label: 'Account', page: AccountSettings },
        ],
    },
    {
        label: 'Company',
        items: [
            { id: 'workspace', label: 'Workspace', page: WorkspaceSettings },
            { id: 'features', label: 'Features', page: FeatureSettings, shown: () => office.manages || SETS_UP.some((key) => office.can(key)) },
            // Its set-up is for the owner and admins. Its button is for everyone, once it is on.
            { id: 'assistant', label: ASSISTANT, page: AssistantSettings, shown: () => office.manages || Boolean(office.workspace?.assistant?.enabled) },
            { id: 'storage', label: 'Storage', page: StorageSettings, owner: true },
        ],
    },
    {
        label: 'Workplace',
        items: [
            { id: 'attendance', label: 'Attendance', page: AttendanceSettings, needs: 'attendance.setup' },
            { id: 'leave', label: 'Leave', page: LeaveSettings, needs: 'leave.manage' },
            { id: 'hr', label: 'HR', page: HrSettings, needs: 'hr.setup', shown: uses('hr') },
            { id: 'payroll', label: 'Payroll', page: PayrollSettings, needs: 'payroll.setup', shown: uses('payroll') },
            { id: 'assets', label: 'Assets', page: AssetSettings, needs: 'assets.setup', shown: uses('assets') },
            { id: 'supplies', label: 'Supplies', page: SupplySettings, needs: 'supplies.setup', shown: uses('supplies') },
            { id: 'recruitment', label: 'Recruitment', page: RecruitmentSettings, needs: 'recruitment.setup', shown: uses('recruitment') },
            { id: 'feed', label: 'Feed', page: FeedSettings, needs: 'feed.setup', shown: uses('feed') },
        ],
    },
];
const groups = computed(() => GROUPS.map((group) => ({
    ...group,
    items: group.items.filter((item) => (!item.needs || office.can(item.needs)) && (!item.owner || office.isOwner) && (!item.shown || item.shown())),
})).filter((group) => group.items.length));
const sections = computed(() => groups.value.flatMap((group) => group.items));
const current = computed(() => sections.value.find((item) => `#${item.id}` === route.hash) || sections.value[0]);
const unsaved = (item) => item.id === 'profile' && profile.dirty;
const place = (id) => ({ query: route.query, hash: `#${id}` });

usePageName(() => ({ title: current.value.label, parent: 'Settings', to: `/w/${office.slug}/settings` }));
watch(() => current.value.id, () => nextTick(() => stage.value?.scrollTo({ top: 0 })));
</script>

<template>
    <div class="settings">
        <nav class="sections" aria-label="Settings sections">
            <section v-for="group in groups" :key="group.label">
                <h2>{{ group.label }}</h2>
                <RouterLink v-for="item in group.items" :key="item.id" :to="place(item.id)" replace class="section-link" :class="{ 'is-active': item.id === current.id }" :aria-current="item.id === current.id ? 'page' : undefined">
                    <span>{{ item.label }}</span>
                    <small v-if="unsaved(item)">Not saved</small>
                </RouterLink>
            </section>
        </nav>

        <div ref="stage" class="stage">
            <div class="body">
                <!-- On a narrow page the list is a field above the section. -->
                <Select
                    class="section-pick"
                    :model-value="current.id"
                    :options="groups"
                    option-label="label"
                    option-value="id"
                    option-group-label="label"
                    option-group-children="items"
                    scroll-height="60vh"
                    aria-label="Settings section"
                    @update:model-value="(id) => router.replace(place(id))"
                >
                    <template #option="{ option }">{{ option.label }}<small v-if="unsaved(option)" class="muted">, not saved</small></template>
                </Select>
                <component :is="current.page" :key="current.id" v-bind="current.id === 'profile' ? { profile } : {}" />
            </div>
        </div>
    </div>
</template>

<style scoped>
.settings {
    display: flex;
    flex: 1;
    min-width: 0;
    min-height: 0;
    container: settings-page / inline-size;
}

.sections {
    position: relative;
    display: grid;
    flex: none;
    align-content: start;
    gap: 16px;
    width: 224px;
    overflow: auto;
    padding: 20px 12px 24px;
    border-right: 1px solid var(--line-soft);
    scrollbar-width: thin;
    scrollbar-color: var(--line-strong) transparent;
}

.sections h2 {
    padding: 0 14px 5px;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
}

.section-link {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    height: 34px;
    padding: 0 14px;
    border-radius: var(--radius-sm);
    color: var(--text);
    text-decoration: none;
}

.section-link:hover { background: var(--hover-strong); }
.section-link:focus-visible { outline-offset: -2px; }

.section-link.is-active {
    background: var(--selected);
    color: var(--ink);
    font-weight: 600;
}

.section-link small {
    color: var(--warn-ink);
    font-weight: 500;
}

.stage {
    position: relative;
    flex: 1;
    min-width: 0;
    overflow: auto;
    scrollbar-width: thin;
    scrollbar-color: var(--line-strong) transparent;
}

.body {
    display: flex;
    flex-direction: column;
    max-width: calc(760px + 2 * 40px);
    min-height: 100%;
    padding: 28px 40px 48px;
    container: settings / inline-size;
}

/* Its sections, down to the foot of the page, where the bar that saves it stands. */
.body > :deep(.parts) {
    display: flex;
    flex: 1 0 auto;
    flex-direction: column;
    gap: 36px;
    min-width: 0;
}

.body :deep(.save-dock) { margin-top: auto; }

.section-pick.p-select { display: none; }

@container settings-page (max-width: 760px) {
    .sections { display: none; }
    .body { padding: 16px var(--edge) 40px; }

    .section-pick.p-select {
        display: inline-flex;
        margin-bottom: 20px;
    }
}
</style>
