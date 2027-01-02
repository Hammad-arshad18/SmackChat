<script setup>
/** What changed from V1 to V2, for the people who use it. docs/UPGRADE-V2.md is for whoever runs the server. */
import { computed } from 'vue';
import coverUrl from '../../guide/cover.webp';
import guideUrl from '../../guide/SmackChat-employee-guide.pdf';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

const office = useOfficeStore();
const ui = useUiStore();
const at = (path) => `/w/${office.slug}${path}`;

/** The guide for employees comes with the app (docs/employee-guide), so it opens like any other document. */
async function loadGuide() {
    const response = await fetch(guideUrl);
    if (!response.ok) throw new Error('The guide did not load.');
    const blob = await response.blob();

    return { url: URL.createObjectURL(blob), blob };
}
const openGuide = () => ui.openMediaPreview({ items: [{ name: 'SmackChat guide for employees.pdf', extension: 'pdf', kind: 'file', load: loadGuide }], index: 0 });

const SAME = [
    'Your messages, files, hours, leave and payslips',
    'Your password, and who can see what',
    'The phone app, which is an app of its own',
];
const MOVED = [
    { what: 'Check in, breaks and check out', before: 'At the foot of the sidebar', now: 'At the top right of every page, and large on Today' },
    { what: 'Attendance, Leave, People and other pages', before: 'At the top of the sidebar, some under More', now: 'Under Workplace in the sidebar, below your conversations' },
    { what: 'A new channel or direct message', before: 'The plus at the top right', now: 'The plus beside Channels and beside Direct messages' },
    { what: 'Search', before: 'In the middle of the top bar', now: 'At the top of the sidebar, or ⌘K (Ctrl+K on Windows)' },
    { what: 'Filter the conversations', before: 'A field above the channels', now: 'The filter sign beside Channels' },
    { what: 'Light and dark', before: 'The moon at the top right', now: 'Press your name at the foot of the sidebar' },
    { what: 'Reply, react, edit or delete', before: 'A row of signs under each message', now: 'Point at the message, or tap it on a phone' },
    { what: 'Summarize a conversation', before: 'The star above the conversation', now: 'The menu with three dots above the conversation' },
];
const fresh = computed(() => [
    { title: 'Colours', text: 'Light or dark, in seven colours or one of your own. It is only for you, on this device.', action: { label: 'Choose a colour', run: () => { ui.themeOpen = true; } } },
    { title: 'Leave you can follow', text: 'Each request says how far it is: pending until someone decides, waiting until the days come, then used. Next year’s requests are in the list too.', to: at('/leave'), link: 'Open Leave' },
    { title: 'A month that explains itself', text: 'Attendance marks short days, working days without hours, leave, holidays and days off.', to: at('/attendance'), link: 'Open Attendance' },
    { title: 'Summaries by day', text: 'Choose what is new, today, yesterday, the last seven days or any day. In Timesheets the hours of each person are added up.' },
    { title: 'Documents open in the app', text: 'A PDF opens with its pages, and can be made larger, turned and printed.' },
    { title: 'Details beside the list', text: 'A person, a request or an asset opens next to its list, so you keep your place.' },
    { title: 'Reply with a pull', text: 'On a phone, pull a message to the right to answer it in a thread.' },
    office.approvals.shown && { title: 'Decide from Today', text: 'The first requests that wait for you are on Today. All of them are under Approvals.', to: at('/approvals'), link: 'Open Approvals' },
    office.can('attendance.export') && { title: 'Time card', text: 'A second Excel file under Export on the Attendance page: every person and date, with clock in, clock out, late and absent.', to: at('/attendance'), link: 'Open Attendance' },
    office.workspace.assets?.enabled && office.can('assets.view') && { title: 'The story of an asset', text: 'Each asset lists its problems, the repairs they led to, and its gate passes.', to: at('/assets'), link: 'Open Assets' },
].filter(Boolean));
</script>

<template>
    <div class="page narrow guide">
        <p class="lead">V2 is a new design of the same SmackChat. There is nothing to set up. This page says what moved and what is new, and stays in the menu under your name.</p>

        <UiPanel class="book">
            <img :src="coverUrl" alt="" width="480" height="679">
            <div>
                <h2>Guide for employees</h2>
                <p>What you use every day, with pictures: checking in, leave, messages, calls, your phone, and what to do when something doesn’t work. Read it here or download it.</p>
                <Button label="Open the guide" icon="pi pi-book" @click="openGuide" />
            </div>
        </UiPanel>

        <UiPanel title="What stays the same">
            <ul class="same"><li v-for="item in SAME" :key="item"><i class="pi pi-check" aria-hidden="true" />{{ item }}</li></ul>
        </UiPanel>

        <UiPanel title="Where things are now">
            <table class="plain-table moved">
                <thead><tr><th scope="col">What</th><th scope="col">In V1</th><th scope="col">In V2</th></tr></thead>
                <tbody>
                    <tr v-for="row in MOVED" :key="row.what">
                        <th scope="row">{{ row.what }}</th>
                        <td data-label="In V1">{{ row.before }}</td>
                        <td data-label="In V2" class="now">{{ row.now }}</td>
                    </tr>
                </tbody>
            </table>
            <p class="fine after">On a phone, the sidebar opens with the three lines at the top left. You can put its pages in your own order: Arrange menu, beside Workplace.</p>
        </UiPanel>

        <UiPanel title="What is new">
            <dl>
                <div v-for="item in fresh" :key="item.title">
                    <dt>{{ item.title }}</dt>
                    <dd>{{ item.text }} <RouterLink v-if="item.to" class="text-link" :to="item.to">{{ item.link }}</RouterLink><button v-else-if="item.action" type="button" class="text-link" @click="item.action.run">{{ item.action.label }}</button></dd>
                </div>
            </dl>
        </UiPanel>

        <UiPanel v-if="office.manages" title="For owners and admins">
            <ul class="plain">
                <li>Roles, access, features, offices, attendance machines and your plan are as you left them.</li>
                <li>Everyone sees a short welcome once, the first time they open V2. It leads to this page.</li>
                <li>Each person chooses a colour for themself. There is none for the whole company.</li>
            </ul>
        </UiPanel>

        <UiPanel title="When something looks wrong">
            <ul class="plain">
                <li>Still the old look? Reload the page. If SmackChat is installed on your device, close it completely and open it again.</li>
                <li>The AI on your device can ask to download a newer model once, about 760 MB on a computer. Nothing you write with it leaves your device.</li>
            </ul>
            <UiNotice class="ask">Something missing or not working? Tell the owner or an admin of {{ office.workspace.name }}.</UiNotice>
        </UiPanel>
    </div>
</template>

<style scoped>
.lead {
    margin-bottom: 20px;
    color: var(--text);
    font-size: var(--type-md);
    line-height: 1.55;
}

.guide > .ui-panel { margin-bottom: 16px; }

.book {
    display: flex;
    align-items: center;
    gap: 22px;
}

.book img {
    flex: none;
    width: 124px;
    height: auto;
    border-radius: var(--radius-sm);
    box-shadow: var(--float);
}

.book p { margin: 6px 0 14px; color: var(--muted); line-height: 1.5; }

ul {
    display: grid;
    gap: 9px;
    margin: 0;
    padding: 0;
    line-height: 1.5;
}

.same { list-style: none; }

.same li {
    display: flex;
    align-items: baseline;
    gap: 10px;
}

.same .pi { flex: none; color: var(--primary); font-size: 13px; }
.plain { padding-left: 18px; }

.moved :is(th, td) { padding-block: 9px; line-height: 1.45; }
.moved tbody th { width: 32%; color: var(--ink); font-weight: 500; }
.moved tbody td { color: var(--muted); }
.moved tbody .now { color: var(--text); }
.after { margin-top: 12px; }

dl {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 18px 32px;
    margin: 0;
}

dt { color: var(--ink); font-weight: 550; }

dd {
    margin: 2px 0 0;
    color: var(--muted);
    line-height: 1.5;
}

.ask { margin-top: 16px; }

@media (max-width: 700px) {
    .book { align-items: flex-start; gap: 16px; }
    .book img { width: 84px; }

    dl { grid-template-columns: minmax(0, 1fr); }

    /* Three columns have no room: each thing is a few lines under each other. */
    .moved thead { display: none; }
    .moved :is(tbody, tr, th, td) { display: block; height: auto; }
    .moved tbody th { width: auto; }
    .moved tr { padding: 10px 0; border-bottom: 1px solid var(--line-soft); }
    .moved tr:last-child { border-bottom: 0; }
    .moved :is(th, td) { padding: 1px 0; border: 0; }
    .moved tbody tr:hover > * { background: none; }
    .moved td::before { color: var(--muted); content: attr(data-label) ": "; }
}
</style>
