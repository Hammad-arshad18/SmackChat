<script setup>
/** Today as an admin sees it, on the example day of SampleTeam.vue: the one picture of the front page. Nothing in it can be pressed. */
import SampleTeam from '@/components/auth/SampleTeam.vue';
import DayRuler from '@/components/today/DayRuler.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import UiTicks from '@/components/ui/UiTicks.vue';

const pages = [['pi-calendar', 'Today'], ['pi-check-circle', 'Approvals'], ['pi-clock', 'Attendance'], ['pi-users', 'People']];
const channels = [['pi-hashtag', 'general'], ['pi-hashtag', 'design-review', 4], ['pi-hashtag', 'timesheets'], ['pi-lock', 'finance']];
const people = [{ id: 6, name: 'Ada Lovell', count: 1 }, { id: 2, name: 'Grace Holm' }, { id: 3, name: 'Omar Farid' }];
const figures = [['This week', '30 h 48 min', 30.8, 40], ['Annual leave left', '9 of 24 days', 9, 24]];
const unread = [
    { name: 'design-review', says: 'Grace: The lobby drawings are in.', count: 4 },
    { id: 6, name: 'Ada Lovell', says: 'Can you join at three?', count: 1 },
];
</script>

<template>
    <div class="app" role="img" aria-label="An example of the Today page: channels on the left, who is in today with their hours, a request to decide on and unread messages">
        <div class="side" inert>
            <strong class="company"><span>N</span>Northwind Studio</strong>
            <div v-for="([icon, name], index) in pages" :key="name" class="link" :class="{ open: !index }"><i class="pi" :class="icon" />{{ name }}</div>
            <p>Channels</p>
            <div v-for="[icon, name, count] in channels" :key="name" class="link" :class="{ new: count }"><i class="pi" :class="icon" />{{ name }}<span v-if="count">{{ count }}</span></div>
            <p>Direct messages</p>
            <div v-for="person in people" :key="person.id" class="link" :class="{ new: person.count }"><PersonAvatar :person="person" />{{ person.name }}<span v-if="person.count">{{ person.count }}</span></div>
        </div>
        <div class="main" inert>
            <div class="top"><strong>Today</strong><span class="muted">Thursday 31 December</span></div>
            <div class="body">
                <div class="column">
                    <div class="shift">
                        <div class="figures">
                            <div class="hours"><span>Checked in at 9:00</span><strong>5<small>h</small> 36<small>m</small></strong></div>
                            <div v-for="[label, value, amount, whole] in figures" :key="label"><span>{{ label }}</span><strong>{{ value }}</strong><UiTicks :amount="amount" :whole="whole" :most="20" /></div>
                        </div>
                        <DayRuler :axis="{ from: 480, to: 1080 }" :worked="[[540, 720], [750, 876]]" :breaks="[[720, 750]]" :now="876" live />
                    </div>
                    <SampleTeam :most="8" />
                </div>
                <div class="column beside">
                    <UiPanel flush as="div" title="Waiting for your decision">
                        <div class="ask">
                            <PersonAvatar :person="{ id: 3, name: 'Omar Farid' }" />
                            <div>
                                <strong>Omar Farid</strong>
                                <p>Leave 5 to 7 January, 11 days left</p>
                                <Button label="Approve" size="small" /><Button label="Decline" severity="secondary" size="small" />
                            </div>
                        </div>
                    </UiPanel>
                    <UiPanel flush as="div" title="Unread">
                        <div class="rows">
                            <div v-for="row in unread" :key="row.name" class="row">
                                <PersonAvatar v-if="row.id" :person="row" /><span v-else class="mark"><i class="pi pi-hashtag" /></span>
                                <span class="two-lines"><strong>{{ row.name }}</strong><small>{{ row.says }}</small></span>
                                <span class="unread-count">{{ row.count }}</span>
                            </div>
                        </div>
                    </UiPanel>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.app {
    display: flex;
    overflow: hidden;
    border-radius: 24px;
    background: radial-gradient(50rem 26rem at -6% -10%, var(--glow-1), transparent 70%), var(--ground);
    box-shadow: 0 0 0 1px var(--pine-line), 0 60px 120px -40px rgba(0, 0, 0, 0.7);
    color: var(--text);
    text-align: left;
    user-select: none;
}

.side {
    flex: none;
    width: 210px;
    padding: 0 10px 16px;
}

.company {
    display: flex;
    align-items: center;
    gap: 9px;
    height: var(--bar-height);
    padding: 0 8px;
    color: var(--ink);
}

.company span {
    display: grid;
    place-items: center;
    width: 24px;
    height: 24px;
    border-radius: var(--radius-sm);
    background: var(--primary);
    color: var(--on-primary);
}

.side p {
    padding: 16px 8px 6px;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
}

.link {
    display: flex;
    align-items: center;
    gap: 9px;
    height: 30px;
    padding: 0 8px;
    border-radius: var(--radius-sm);
    color: var(--ink);
    white-space: nowrap;
}

.link .pi { color: var(--muted); }
.link > span:last-child:not(.p-avatar) { margin-left: auto; }
.link :deep(.p-avatar.p-component) { width: 20px; height: 20px; font-size: 9px; }
.link.new { font-weight: 600; }

.link.open {
    background: var(--tile);
    box-shadow: var(--lift);
    font-weight: 600;
}

.link.open .pi { color: var(--primary); }

.main {
    flex: 1;
    min-width: 0;
}

.top {
    display: flex;
    align-items: center;
    gap: 8px;
    height: var(--bar-height);
    padding: 0 4px;
    white-space: nowrap;
}

.top > strong {
    color: var(--ink);
    font-size: 20px;
    letter-spacing: -0.03em;
}

.body {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 0 12px 12px 0;
}

.column {
    display: grid;
    flex: 1;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    min-width: 0;
}

.beside { flex: 0 0 270px; }

.column :deep(.ui-panel) { border-color: transparent; border-radius: 20px; box-shadow: var(--sheet); }

.shift {
    --tick: var(--lumen);
    --tick-rest: var(--pine-dim);
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 22px;
    padding: 22px 24px 18px;
    border-radius: 20px;
    background: radial-gradient(60% 120% at 82% -10%, rgba(64, 214, 160, 0.34), transparent 70%), linear-gradient(160deg, var(--pine-2), var(--pine) 62%);
    color: var(--pine-ink);
}

.figures { display: flex; gap: 32px; }
.figures > div { min-width: 140px; }
.figures .hours { margin-right: auto; }

.figures span:not(.ticks) {
    display: block;
    color: var(--pine-muted);
}

.figures strong {
    display: block;
    margin-bottom: 6px;
    font-size: var(--type-xl);
    font-weight: 550;
    letter-spacing: -0.025em;
    white-space: nowrap;
}

.hours strong { font-size: 42px; font-weight: 500; line-height: 1.15; letter-spacing: -0.045em; }
.hours small { margin: 0 3px; color: var(--pine-muted); font-size: 18px; font-weight: 400; }

.ask,
.row {
    display: flex;
    gap: 10px;
    padding: 12px 16px;
}

.row { align-items: center; }

.ask p {
    margin-bottom: 8px;
    color: var(--muted);
}

.ask .p-button + .p-button { margin-left: 6px; }

@media (max-width: 1080px) {
    .beside { display: none; }
}

/* On a phone the picture is the list alone: a small app inside a phone would be too small to read. */
@media (max-width: 760px) {
    .side,
    .top,
    .figures > :not(.hours) { display: none; }

    .app {
        background: none;
        box-shadow: none;
    }

    .body { padding: 0; }
}
</style>
