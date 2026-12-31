<script setup>
/**
 * The pages of a workspace, in the order the person arranged them (lib/menu.js). The ones at the
 * front are always there. The rest is folded under More, or a company that uses everything has no
 * room left for its conversations. The mark behind the open page slides to the next one.
 */
import { Motion } from 'motion-v';
import { computed, useId } from 'vue';
import { useRoute } from 'vue-router';
import MenuOrder from '@/components/MenuOrder.vue';
import { ASSISTANT } from '@/lib/assistant';
import { parts } from '@/lib/menu';
import { SPRING } from '@/lib/motion';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

// Whether the dialog that arranges the menu is open. The account menu opens it too.
const arranging = defineModel('arranging', { type: Boolean, default: false });
const auth = useAuthStore();
const office = useOfficeStore();
const ui = useUiStore();
const route = useRoute();
// The sidebar and the drawer of a narrow screen each have a menu: their marks must not be taken for one.
const mark = `nav-mark-${useId()}`;

/** `front` is always in the menu unless the person arranged it themself. Never rename a key: people's own order is kept by it. */
const links = computed(() => [
    { front: true, key: 'today', label: 'Today', icon: 'pi pi-home', to: `/w/${office.slug}`, exact: true },
    ...(office.workspace.feed?.enabled ? [{ front: true, key: 'feed', label: 'Feed', icon: 'pi pi-images', to: `/w/${office.slug}/feed`, count: office.workspace.feed.unseen, countLabel: 'new posts' }] : []),
    { front: true, key: 'attendance', label: 'Attendance', icon: 'pi pi-stopwatch', to: `/w/${office.slug}/attendance`, live: office.today?.status === 'open' },
    // All decisions are there, so the pages that requests come from have no count for them.
    ...(office.approvals.shown ? [{ front: true, key: 'approvals', label: 'Approvals', icon: 'pi pi-verified', to: `/w/${office.slug}/approvals`, count: office.approvals.waiting }] : []),
    { front: true, key: 'leave', label: 'Leave', icon: 'pi pi-calendar-minus', to: `/w/${office.slug}/leave` },
    ...(office.hrTabs.length ? [{ key: 'hr', label: 'HR', icon: 'pi pi-briefcase', to: `/w/${office.slug}/hr` }] : []),
    ...(office.workspace.payroll?.enabled ? [{ key: 'payroll', label: 'Payroll', icon: 'pi pi-wallet', to: `/w/${office.slug}/payroll` }] : []),
    // Someone who has nothing of the company's and does not manage it has nothing to see there.
    ...(office.workspace.assets?.enabled && (office.can('assets.view') || office.workspace.assets.mine) ? [{ key: 'assets', label: 'Assets', icon: 'pi pi-box', to: `/w/${office.slug}/assets`, count: office.workspace.assets.waiting, countLabel: 'to look at' }] : []),
    ...(office.workspace.supplies?.enabled ? [{ key: 'supplies', label: 'Supplies', icon: 'pi pi-shopping-bag', to: `/w/${office.slug}/supplies`, count: office.workspace.supplies.waiting, countLabel: 'to confirm as received' }] : []),
    // For recruiters, and for a colleague while they have someone to interview.
    ...(office.workspace.recruitment?.enabled && (office.workspace.recruitment.sees || office.workspace.recruitment.mine) ? [{ key: 'recruitment', label: 'Recruitment', icon: 'pi pi-user-plus', to: `/w/${office.slug}/recruitment`, count: office.workspace.recruitment.waiting, countLabel: 'interviews waiting for your feedback' }] : []),
    { key: 'schedule', label: 'Schedule', icon: 'pi pi-calendar', to: `/w/${office.slug}/hours` },
    { key: 'people', label: 'People', icon: 'pi pi-users', to: `/w/${office.slug}/members` },
    ...(office.workspace.assistant?.enabled ? [{ key: 'assistant', label: ASSISTANT, icon: 'tock-icon', to: `/w/${office.slug}/assistant` }] : []),
    ...(office.manages ? [{ key: 'plans', label: 'Plans', icon: 'pi pi-sparkles', to: `/w/${office.slug}/billing` }] : []),
    { key: 'settings', label: 'Settings', icon: 'pi pi-sliders-h', to: `/w/${office.slug}/settings` },
]);

const menu = computed(() => parts(links.value, auth.user?.menu));
const open = computed(() => ui.preferences.menuOpen);
/** Where the person is, and what waits for them, is never hidden. */
const shown = computed(() => [
    ...menu.value.front,
    ...(open.value ? menu.value.folded : menu.value.folded.filter((link) => isActive(link) || link.count)),
]);

function isActive(link) {
    return link.exact ? route.path === link.to : route.path.startsWith(link.to);
}
</script>

<template>
    <nav class="side-nav" aria-label="Workspace">
        <RouterLink
            v-for="link in shown"
            :key="link.key"
            :to="link.to"
            class="side-link"
            :class="{ 'is-active': isActive(link) }"
            :aria-current="isActive(link) ? 'page' : undefined"
        >
            <Motion v-if="isActive(link)" as="span" class="side-mark" :layout-id="mark" :transition="SPRING" aria-hidden="true" />
            <i :class="link.icon" aria-hidden="true" />
            <span class="side-label">{{ link.label }}</span>
            <span v-if="link.live" class="live-pill">Live</span>
            <span v-if="link.count" class="unread-count side-count" :aria-label="`${link.count} ${link.countLabel || 'waiting for your answer'}`">{{ link.count }}</span>
        </RouterLink>
        <button v-if="open || !menu.folded.length" type="button" class="side-link side-more" @click="arranging = true">
            <i class="pi pi-sort-alt" aria-hidden="true" />
            <span class="side-label">Arrange menu</span>
        </button>
        <button v-if="menu.folded.length" type="button" class="side-link side-more" :aria-expanded="open" @click="ui.setPreference('menuOpen', !open)">
            <i :class="open ? 'pi pi-chevron-up' : 'pi pi-ellipsis-h'" aria-hidden="true" />
            <span class="side-label">{{ open ? 'Show less' : 'More' }}</span>
        </button>
        <MenuOrder v-model:visible="arranging" :links="links" />
    </nav>
</template>

<style scoped>
.side-nav {
    display: grid;
    gap: 2px;
    padding: 4px 0 8px;
    border-bottom: 1px solid var(--sidebar-line);
    margin-bottom: 4px;
}

.side-link {
    position: relative;
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 8px 11px;
    border-radius: 11px;
    color: var(--sidebar-muted);
    text-decoration: none;
    font-size: 0.84rem;
    font-weight: 550;
    transition: background 0.16s ease, color 0.16s ease;
}

.side-more {
    width: 100%;
    border: 0;
    background: transparent;
    font-family: inherit;
    text-align: left;
    cursor: pointer;
}

.side-link i {
    font-size: 0.92rem;
    width: 18px;
    text-align: center;
}

.side-link:hover {
    background: rgba(255, 255, 255, 0.055);
    color: var(--sidebar-text);
}

/* The colour of the open page is the mark's: it is what slides to the next page. */
.side-link.is-active,
.side-link.is-active:hover {
    background: transparent;
    color: var(--lime);
}

.side-link.is-active i {
    color: var(--lime);
}

.side-mark {
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: rgba(215, 241, 113, 0.12);
}

.side-link > :not(.side-mark) {
    position: relative;
}

.live-pill {
    margin-left: auto;
    font-size: 0.62rem;
    font-weight: 800;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    color: var(--lime);
    background: rgba(215, 241, 113, 0.12);
    border-radius: 999px;
    padding: 2px 6px;
}

.side-count {
    margin-left: auto;
}
</style>
