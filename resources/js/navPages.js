import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { ASSISTANT } from '@/lib/assistant';
import { parts } from '@/lib/menu';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';

/**
 * The pages of a workspace that this person has, in the order they arranged them (lib/menu.js): some
 * stand above the conversations of the sidebar, the rest under "Workplace" below them.
 */
export function useNavPages() {
    const auth = useAuthStore();
    const office = useOfficeStore();
    const route = useRoute();

    /** `front` stands above the conversations unless the person arranged it themself. Never rename a key: people's own order is kept by it. */
    const links = computed(() => {
        const at = `/w/${office.slug}`;
        const { feed, payroll, assets, supplies, recruitment, assistant } = office.workspace || {};

        return [
            { front: true, key: 'today', label: 'Today', icon: 'pi pi-home', to: at, exact: true },
            // All decisions are there, so the pages that requests come from have no count for them.
            office.approvals.shown && { front: true, key: 'approvals', label: 'Approvals', icon: 'pi pi-verified', to: `${at}/approvals`, count: office.approvals.waiting, countLabel: 'waiting for your answer' },
            feed?.enabled && { front: true, key: 'feed', label: 'Feed', icon: 'pi pi-images', to: `${at}/feed`, count: feed.unseen, countLabel: 'new posts' },
            { key: 'attendance', label: 'Attendance', icon: 'pi pi-stopwatch', to: `${at}/attendance` },
            { key: 'leave', label: 'Leave', icon: 'pi pi-calendar-minus', to: `${at}/leave` },
            { key: 'schedule', label: 'Schedule', icon: 'pi pi-calendar-plus', to: `${at}/hours` },
            { key: 'people', label: 'People', icon: 'pi pi-users', to: `${at}/members` },
            office.hrTabs.length && { key: 'hr', label: 'HR', icon: 'pi pi-id-card', to: `${at}/hr` },
            payroll?.enabled && { key: 'payroll', label: 'Payroll', icon: 'pi pi-wallet', to: `${at}/payroll` },
            // Someone who has nothing of the company's and does not manage it has nothing to see there.
            assets?.enabled && (office.can('assets.view') || assets.mine) && { key: 'assets', label: 'Assets', icon: 'pi pi-box', to: `${at}/assets`, count: assets.waiting, countLabel: 'to look at' },
            supplies?.enabled && { key: 'supplies', label: 'Supplies', icon: 'pi pi-shopping-bag', to: `${at}/supplies`, count: supplies.waiting, countLabel: 'to confirm as received' },
            // For recruiters, and for a colleague while they have someone to interview.
            recruitment?.enabled && (recruitment.sees || recruitment.mine) && { key: 'recruitment', label: 'Recruitment', icon: 'pi pi-briefcase', to: `${at}/recruitment`, count: recruitment.waiting, countLabel: 'interviews waiting for your feedback' },
            assistant?.enabled && { key: 'assistant', label: ASSISTANT, icon: 'tock-icon', to: `${at}/assistant` },
            office.manages && { key: 'plans', label: 'Plans', icon: 'pi pi-receipt', to: `${at}/billing` },
            { key: 'settings', label: 'Settings', icon: 'pi pi-sliders-h', to: `${at}/settings` },
        ].filter(Boolean);
    });
    const menu = computed(() => parts(links.value, auth.user?.menu));
    const isActive = (link) => (link.exact ? route.path === link.to : route.path === link.to || route.path.startsWith(`${link.to}/`));

    return { links, front: computed(() => menu.value.front), workplace: computed(() => menu.value.folded), isActive };
}
