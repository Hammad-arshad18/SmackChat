<script setup>
/**
 * The front page: what SmackChat is in one sentence, a picture of it, what it does, what it costs and
 * what people ask. It scrolls by itself and has the look of the app. Its title and description for
 * search engines are in router.js.
 */
import { computed, ref } from 'vue';
import { RouterLink } from 'vue-router';
import SampleApp from '@/components/auth/SampleApp.vue';
import BrandMark from '@/components/BrandMark.vue';
import { turnOver } from '@/colorTheme';
import UiLight from '@/components/ui/UiLight.vue';
import UiStat from '@/components/ui/UiStat.vue';
import UiStats from '@/components/ui/UiStats.vue';
import { useAuthStore } from '@/stores/auth';
import { useUiStore } from '@/stores/ui';
import { money } from '@/time';

const auth = useAuthStore();
const ui = useUiStore();
const menu = ref(false);

const retentionDays = 90;
const archivePriceCents = 700;
const archivePrice = money(archivePriceCents);
const tenSeatPrice = money(archivePriceCents * 10);

const signedIn = computed(() => Boolean(auth.user));
const start = computed(() => (signedIn.value ? { to: '/app', label: 'Open workspace' } : { to: '/login?mode=register', label: 'Get started' }));
const enter = computed(() => (signedIn.value ? { to: '/app', label: 'Continue' } : { to: '/login', label: 'Sign in' }));
const themeLabel = computed(() => (ui.isDark ? 'Switch to light theme' : 'Switch to dark theme'));

const places = [['product', 'Product'], ['how', 'How it works'], ['pricing', 'Pricing']];

const facts = [
    ['Message history', `${retentionDays} days`, 'on Standard'],
    ['What people write', 'Encrypted', 'end to end, on the device'],
    ['History forever', archivePrice, 'per person each month'],
    ['A workspace for', '1 company', 'by invite only'],
];

const features = [
    {
        title: 'Talk',
        body: 'Public rooms for the company, private rooms for sensitive work, and direct messages for the short questions. Threads keep #general clean, and long notes stay attached to the right message.',
        points: [
            'Public channels, private rooms, and one-to-one direct messages',
            'Threads that reopen from the address after a refresh',
            'Reactions, edit, delete, copy, and @mentions',
            'Bold, italic, lists, quotes, code, links, emoji and attachments',
            'Drafts are kept on the device until they are sent',
            'Live delivery when Ably is connected, polling otherwise',
        ],
    },
    {
        title: 'Time',
        body: 'Check in, take a break and check out from Today, beside the conversation. Checking out writes the day’s hours into #timesheets, so attendance is not a second spreadsheet.',
        points: [
            'Check in, start a break, end a break, check out',
            'A live timer, and who is in at the moment',
            'Breaks stay out of the worked hours',
            'Monday to Friday, 09:00 to 17:00 to begin with, in the time zone of the workspace',
            'Holidays can repeat each year',
        ],
    },
    {
        title: 'Attendance',
        body: 'Owners and admins see each month, overtime past a standard day, schedules and holidays, and export them to Excel. The record is next to the conversation that made it.',
        points: [
            'Attendance month by month',
            'Overtime past the standard day',
            'Schedules and repeating holidays',
            'Excel export when payroll asks for it',
            'Unread messages, the shift and who is around, on Today',
        ],
    },
    {
        title: 'Privacy',
        body: 'What people write to each other is end to end encrypted. Posts of the server, such as the welcome and the checkout summary, stay readable so that Timesheets can work. Attachments are stored so that they can be served, and the server can read them.',
        points: [
            'Search decrypts and filters in the browser: the words never leave the device',
            'Owner, admin and member roles; the owner runs billing',
            'One workspace for the company, by invite only',
            'Push alerts, and an app that installs from the browser',
            'Light, dark, or the theme of the device',
        ],
    },
];

const steps = [
    ['Open the workspace', 'Register with your work email and enter the six-digit code. SmackChat creates #general and #timesheets for the company.'],
    ['Invite people', 'Send invites from People. New members join the public channels by themselves.'],
    ['Talk and check in', 'Use channels, threads and direct messages through the day. Check in from Today, take breaks, and check out when you leave.'],
    ['Keep the record', `Stay on Standard with the last ${retentionDays} days, or turn on Forever archive when history has to last.`],
];

const plans = [
    {
        name: 'Standard',
        price: 'Free',
        lead: 'For teams that need chat, the clock and attendance today.',
        points: [`${retentionDays} days of message history`, 'Encrypted channels, threads and direct messages', 'Formatting, reactions and search', 'The clock and Timesheets', 'Attendance by month, and Excel', 'Invites, roles, push and the installable app'],
    },
    {
        name: 'Forever archive',
        price: archivePrice,
        per: 'per person each month',
        lead: 'For audits, handovers, and companies that never want an old thread to disappear.',
        points: ['Everything in Standard', 'Every message kept forever', 'Checkout posts never age out', 'The full attendance history', 'Search across the whole record', 'Switch back at any time'],
    },
];

const questions = [
    ['Is Standard really free?', `Yes. Standard includes chat, the clock, attendance, invites, push and the installable app. Message history goes back ${retentionDays} days, and older messages are deleted each night.`],
    ['When should we buy Forever archive?', `When ${retentionDays} days is not enough: audits, long projects, handovers, or a company that never wants old threads to disappear. It is ${archivePrice} per person each month.`],
    ['Can we change plans later?', 'Yes. The owner of the workspace can turn Forever archive on or return to Standard at any time from Billing. After returning to Standard, older messages are deleted each night again.'],
    ['Are messages private?', 'What people write is end to end encrypted. Search runs after decrypting in the browser. Checkout and welcome posts stay readable so that Timesheets can work. Attachments can be read by the server by design.'],
    ['Who can see attendance?', 'Everyone uses the clock. Owners and admins read the attendance of the team, schedules, holidays and the Excel export.'],
    ['What happens when I register?', 'You verify your email with a six-digit code. SmackChat creates the workspace of your company, adds you as its owner, and opens #general and #timesheets so that the team can start right away.'],
];

function go(id) {
    menu.value = false;
    document.getElementById(id)?.scrollIntoView({ behavior: ui.still ? 'instant' : 'smooth', block: 'start' });
}

function toggleTheme(event) {
    turnOver(event, () => ui.setTheme(ui.isDark ? 'light' : 'dark'));
}
</script>

<template>
    <div id="top" class="front">
        <header class="front-bar">
            <a class="name" href="#top" @click.prevent="go('top')"><BrandMark size="sm" alt="" />SmackChat</a>
            <nav aria-label="Primary"><button v-for="[id, label] in places" :key="id" type="button" @click="go(id)">{{ label }}</button></nav>
            <div class="front-do">
                <button type="button" class="icon-btn theme" :aria-label="themeLabel" :title="themeLabel" @click="toggleTheme"><i :class="['pi', ui.isDark ? 'pi-sun' : 'pi-moon']" aria-hidden="true" /></button>
                <Button :as="RouterLink" :to="enter.to" :label="enter.label" severity="secondary" class="enter" />
                <Button :as="RouterLink" :to="start.to" :label="start.label" />
                <button type="button" class="icon-btn menu" aria-label="Menu" :aria-expanded="menu" @click="menu = true"><i class="pi pi-bars" aria-hidden="true" /></button>
            </div>
        </header>

        <Drawer v-model:visible="menu" position="right" header="Menu" block-scroll>
            <div class="menu-list">
                <button v-for="[id, label] in places" :key="id" type="button" class="row-link" @click="go(id)">{{ label }}</button>
                <button type="button" class="row-link" @click="toggleTheme">{{ themeLabel }}</button>
                <Button :as="RouterLink" :to="enter.to" :label="enter.label" severity="secondary" fluid />
                <Button :as="RouterLink" :to="start.to" :label="start.label" fluid />
            </div>
        </Drawer>

        <main>
            <div class="stage">
                <UiLight :rest="0" :scale="0.7" />
            <section class="hero">
                <h1>All your people, hours, and conversations in one workspace</h1>
                <p>Office chat for one company. The team talks in encrypted channels, and a clock files attendance into Timesheets when the day ends.</p>
                <div class="hero-do">
                    <RouterLink :to="start.to" class="punch main">{{ start.label }}</RouterLink>
                    <button type="button" class="punch" @click="go('pricing')">Find your plan</button>
                </div>
            </section>

            <figure>
                <SampleApp />
                <figcaption>An example day. The people are invented.</figcaption>
            </figure>
            </div>

            <UiStats><UiStat v-for="[label, value, note] in facts" :key="label" :label="label" :note="note"><template #value>{{ value }}</template></UiStat></UiStats>

            <div id="product">
                <section v-for="feature in features" :key="feature.title" class="part">
                    <div>
                        <h2>{{ feature.title }}</h2>
                        <p>{{ feature.body }}</p>
                    </div>
                    <ul class="points"><li v-for="point in feature.points" :key="point">{{ point }}</li></ul>
                </section>
            </div>

            <section id="how" class="part">
                <div>
                    <h2>How it works</h2>
                    <p>No long setup. Create the workspace, invite people, and the day can start.</p>
                </div>
                <ol class="steps-list">
                    <li v-for="[title, body] in steps" :key="title"><strong>{{ title }}</strong><p>{{ body }}</p></li>
                </ol>
            </section>

            <section id="pricing" class="part">
                <div>
                    <h2>Pricing</h2>
                    <p>Two plans. Standard has no fee for a seat. Forever archive is {{ archivePrice }} per person each month, {{ tenSeatPrice }} for a team of ten.</p>
                </div>
                <div class="plans">
                    <article v-for="plan in plans" :key="plan.name">
                        <h3>{{ plan.name }}</h3>
                        <p class="price"><strong>{{ plan.price }}</strong> {{ plan.per }}</p>
                        <p>{{ plan.lead }}</p>
                        <ul class="points"><li v-for="point in plan.points" :key="point">{{ point }}</li></ul>
                        <Button :as="RouterLink" :to="start.to" :label="start.label" severity="secondary" fluid />
                    </article>
                </div>
            </section>

            <section class="part">
                <div><h2>Questions before you start</h2></div>
                <div class="questions">
                    <details v-for="([question, answer], index) in questions" :key="question" name="questions" :open="index === 0">
                        <summary>{{ question }}<i class="pi pi-chevron-down" aria-hidden="true" /></summary>
                        <p>{{ answer }}</p>
                    </details>
                </div>
            </section>
        </main>

        <footer>
            <div>
                <span class="name"><BrandMark size="sm" alt="" />SmackChat</span>
                <p>Office chat for one company workspace, with encrypted messages, a clock and attendance.</p>
            </div>
            <nav aria-label="Product">
                <h2>Product</h2>
                <button type="button" @click="go('product')">Features</button>
                <button type="button" @click="go('how')">How it works</button>
                <button type="button" @click="go('pricing')">Pricing</button>
            </nav>
            <nav aria-label="Account">
                <h2>Account</h2>
                <RouterLink :to="enter.to">{{ enter.label }}</RouterLink>
                <RouterLink :to="start.to">{{ start.label }}</RouterLink>
                <button type="button" @click="toggleTheme">{{ ui.isDark ? 'Use light theme' : 'Use dark theme' }}</button>
            </nav>
        </footer>
    </div>
</template>

<style scoped>
.front {
    --wide: 1160px;
    /* From the edge of the window to the column in the middle. */
    --side-room: max(var(--edge), calc((100% - var(--wide)) / 2));
    min-height: 100dvh;
    background: var(--canvas);
    font-size: var(--type-md);
    line-height: 1.55;
}

.front-bar {
    position: sticky;
    top: 0;
    z-index: 5;
    display: flex;
    align-items: center;
    gap: 28px;
    min-height: 68px;
    padding: env(safe-area-inset-top) var(--side-room) 0;
    background: var(--glass);
    backdrop-filter: blur(20px) saturate(1.6);
}

.name {
    display: inline-flex;
    align-items: center;
    gap: 9px;
    color: var(--ink);
    font-size: var(--type-lg);
    font-weight: 600;
    text-decoration: none;
}

.front-bar nav {
    display: flex;
    gap: 20px;
}

:is(.front-bar nav, footer) :is(button, a) {
    width: fit-content;
    padding: 4px 0;
    border: 0;
    background: none;
    color: var(--muted-strong);
    text-decoration: none;
    cursor: pointer;
}

:is(.front-bar nav, footer) :is(button, a):hover { color: var(--ink); }

.front-do {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-left: auto;
}

.icon-btn.menu { display: none; }

.menu-list {
    display: grid;
    gap: 8px;
}

.menu-list .row-link { padding-inline: 0; }

main { padding: 0 var(--side-room); overflow-x: clip; }

/* The first screen is lit pine, from one edge of the window to the other. */
.stage {
    --shade: radial-gradient(70% 60% at 50% 24%, color-mix(in srgb, var(--pine) 86%, transparent), color-mix(in srgb, var(--pine) 25%, transparent));
    position: relative;
    /* Out of the column in the middle, to the edges of the window. */
    margin: 0 calc(50% - 50vw + 12px) 40px;
    padding: 0 calc(50vw - 50% - 12px) 12px;
    overflow: clip;
    border-radius: 32px;
    background: var(--pine);
    color: var(--pine-ink);
    isolation: isolate;
}

.stage > :not(.light) { position: relative; z-index: 1; }

.hero {
    display: grid;
    justify-items: center;
    gap: 20px;
    padding: 92px 0 60px;
    text-align: center;
}

/* The one large line of the whole product. */
h1 {
    max-width: 15em;
    color: inherit;
    font-size: clamp(36px, 5.2vw, 68px);
    line-height: 1.03;
    letter-spacing: -0.05em;
    text-wrap: balance;
}

.hero p {
    max-width: 34em;
    color: var(--pine-muted);
    font-size: 18px;
    text-wrap: balance;
}

.hero-do .punch {
    height: 48px;
    padding: 0 24px;
    border-radius: 24px;
    font-size: var(--type-lg);
    text-decoration: none;
}

.hero-do {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding-top: 8px;
}

figure {
    margin: 0 0 16px;
    font-size: var(--type-base);
    line-height: 1.45;
}

figcaption {
    padding-top: 14px;
    color: var(--pine-muted);
    text-align: center;
    font-size: var(--type-sm);
}

/* What it is about on the left, what there is to say on the right, and a line above both. */
.part {
    display: grid;
    grid-template-columns: minmax(0, 5fr) minmax(0, 7fr);
    gap: 20px 64px;
    padding: 48px 0;
    border-bottom: 1px solid var(--line);
    scroll-margin-top: 60px;
}

#product { scroll-margin-top: 60px; }

main > .part:last-child { border-bottom: 0; }

.part h2 {
    margin-bottom: 6px;
    font-size: 32px;
    line-height: 1.12;
    letter-spacing: -0.04em;
}

.part p { color: var(--muted); }

.points {
    margin: 0;
    padding: 0;
    list-style: none;
}

.points li {
    padding: 9px 0;
    border-top: 1px solid var(--line-soft);
}

.points li:first-child {
    padding-top: 0;
    border-top: 0;
}

.steps-list {
    display: grid;
    gap: 20px;
    margin: 0;
    padding: 0;
    counter-reset: step;
    list-style: none;
}

.steps-list li {
    position: relative;
    padding-left: 36px;
    counter-increment: step;
}

.steps-list li::before {
    position: absolute;
    top: 0;
    left: 0;
    display: grid;
    place-items: center;
    width: 22px;
    height: 22px;
    border-radius: 36%;
    background: var(--primary-soft);
    color: var(--primary);
    font-size: var(--type-xs);
    font-weight: 600;
    content: counter(step);
}

.plans {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

.plans article {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 20px;
}

.plans article + article { border-left: 1px solid var(--line); }

.price strong {
    color: var(--ink);
    font-size: var(--type-3xl);
    letter-spacing: -0.02em;
}

.plans .points {
    flex: 1;
    margin: 8px 0 12px;
}

details { border-bottom: 1px solid var(--line-soft); }
details:last-child { border-bottom: 0; }

summary {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    padding: 12px 0;
    color: var(--ink);
    font-weight: 500;
    list-style: none;
    cursor: pointer;
}

summary::-webkit-details-marker { display: none; }
details:first-child summary { padding-top: 0; }

summary .pi {
    color: var(--muted);
    transition: transform var(--motion-base) var(--curve-out);
}

details[open] summary .pi { transform: rotate(180deg); }
.reduce-motion summary .pi { transition: none; }
details p { padding-bottom: 14px; }

footer {
    display: grid;
    grid-template-columns: minmax(0, 5fr) minmax(0, 3.5fr) minmax(0, 3.5fr);
    gap: 24px;
    padding: 32px var(--side-room) calc(40px + env(safe-area-inset-bottom));
    background: var(--ground);
}

footer p {
    max-width: 24em;
    margin-top: 8px;
    color: var(--muted);
}

footer nav {
    display: grid;
    align-content: start;
}

footer h2 {
    padding: 4px 0;
    font-size: var(--type-md);
}

@media (max-width: 860px) {
    .front-bar nav,
    .theme,
    .enter { display: none; }

    .icon-btn.menu { display: grid; }

    .hero { padding: 56px 0 36px; }
    .stage { border-radius: 24px; }

    .part {
        grid-template-columns: minmax(0, 1fr);
        padding: 32px 0;
    }
}

@media (max-width: 560px) {
    .plans { grid-template-columns: minmax(0, 1fr); }

    .plans article + article {
        border-top: 1px solid var(--line);
        border-left: 0;
    }

    footer { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    footer > div { grid-column: 1 / -1; }
}
</style>
