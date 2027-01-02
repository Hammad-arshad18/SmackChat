<script setup>
import UiBar from '@/components/ui/UiBar.vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiSaveBar from '@/components/ui/UiSaveBar.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import { computed, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import AccessSwitches from '@/components/AccessSwitches.vue';
import { holds, inOrder, PERMISSION_GROUPS, permissionsFor, PRESETS } from '@/lib/permissions';
import { usePageName } from '@/page';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Who may do what: one person at a time, or one permission at a time. For the owner only. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
usePageName(() => ({ title: 'Access', parent: 'People', to: `/w/${office.slug}/members` }));

const views = [{ value: 'people', label: 'By person' }, { value: 'permissions', label: 'By permission' }];
const view = computed(() => (route.query.by === 'permission' ? 'permissions' : 'people'));
const chooseView = (value) => router.push({ query: value === 'permissions' ? { by: 'permission' } : {} });

const words = ref('');
const extra = (person) => permissionsFor(person.role, person.permissions);
const RANK = { owner: 0, admin: 1, member: 2 };
/* Whoever has something first. The rest is the whole company. */
const people = computed(() => {
    const needle = words.value.trim().toLowerCase();

    return office.members
        .filter((person) => !needle || `${person.name} ${person.email} ${person.title || ''}`.toLowerCase().includes(needle))
        .sort((a, b) => RANK[a.role] - RANK[b.role] || Boolean(extra(b).length) - Boolean(extra(a).length) || a.name.localeCompare(b.name));
});
const summary = (person) => (person.role === 'owner' ? 'Everything' : [person.role === 'admin' ? 'Admin' : '', extra(person).length ? `${extra(person).length} extra` : person.role === 'member' ? 'No extra access' : ''].filter(Boolean).join(', '));

const person = computed(() => office.members.find((member) => member.ref === route.query.person) || null);
const saved = computed(() => (person.value ? inOrder(extra(person.value)) : []));
const chosen = ref([]);
const find = ref('');
const busy = ref(false);
const dirty = computed(() => Boolean(person.value) && String(inOrder(chosen.value)) !== String(saved.value));
// Another person, or the same one changed elsewhere. What is not saved yet stays.
let basedOn = '';
watch([() => person.value?.id, () => String(saved.value)], ([id, now], [before] = []) => {
    if (id !== before) find.value = '';
    if (id !== before || String(inOrder(chosen.value)) === basedOn) chosen.value = [...saved.value];
    basedOn = now;
}, { immediate: true });

const open = (one) => router.push({ query: { person: one.ref } });

/* A set to start from: ready-made for a job, or what someone else has. */
const usable = (list) => list.map((item) => ({ ...item, keys: inOrder(permissionsFor(person.value.role, item.keys)) })).filter((item) => item.keys.length);
const presets = computed(() => usable(PRESETS));
const others = computed(() => usable(office.members.filter((one) => one.id !== person.value.id && one.role !== 'owner').map((one) => ({ value: one.id, label: one.name, keys: extra(one) }))));
const round = ref(0);
function start(from) {
    if (!from) return;
    chosen.value = [...from.keys];
    find.value = '';
    // Drawn anew, so that the areas with something in them are open.
    round.value += 1;
}
const changed = computed(() => {
    const [now, before] = [new Set(chosen.value), new Set(saved.value)];

    return [...now].filter((key) => !before.has(key)).length + [...before].filter((key) => !now.has(key)).length;
});

async function save() {
    busy.value = true;
    const { id, name } = person.value;
    try {
        const { data } = await api.put(`/workspaces/${office.slug}/members/${id}/permissions`, { permissions: chosen.value });
        const member = office.members.find((one) => one.id === id);
        if (member) member.permissions = data.member.permissions;
        chosen.value = [...data.member.permissions];
        toast.add({ severity: 'success', summary: name, detail: data.member.permissions.length ? 'Access saved.' : 'No extra access now.', life: 2600 });
        office.refreshMembers().catch(() => {});
    } catch (error) {
        toast.add({ severity: 'error', summary: name, detail: errorText(error), life: 5000 });
    } finally {
        busy.value = false;
    }
}

const groups = computed(() => {
    const needle = words.value.trim().toLowerCase();

    return PERMISSION_GROUPS.map((group) => ({
        ...group,
        off: group.module && !office.workspace?.[group.module]?.enabled,
        items: group.items
            .filter((item) => !needle || `${group.label} ${item.label} ${item.help}`.toLowerCase().includes(needle))
            .map((item) => ({ ...item, people: office.members.filter((one) => one.role !== 'owner' && holds(one, item.key)) })),
    })).filter((group) => group.items.length);
});

function keepChoice() {
    if (!dirty.value) return true;

    return new Promise((resolve) => {
        confirm.require({
            header: 'Leave without saving?',
            message: `What you changed for ${person.value.name} is not saved.`,
            rejectProps: { label: 'Stay', severity: 'secondary' },
            acceptProps: { label: 'Leave', severity: 'danger' },
            accept: () => resolve(true),
            reject: () => resolve(false),
            onHide: () => resolve(false),
        });
    });
}
onBeforeRouteLeave(keepChoice);
onBeforeRouteUpdate(keepChoice);
</script>

<template>
    <div class="access">
        <UiBar>
            <UiSegment :model-value="view" :options="views" aria-label="How to look at access" @update:model-value="chooseView" />
            <template #end><UiSearch v-if="view === 'permissions'" v-model="words" placeholder="Find a permission" /></template>
        </UiBar>

        <div v-if="view === 'people'" class="panes" :class="{ chosen: person }">
            <section class="people" aria-label="People">
                <div class="find-one"><UiSearch v-model="words" placeholder="Find a person" /></div>
                <ul class="rows">
                    <li v-for="one in people" :key="one.id">
                        <button type="button" class="row-link" :class="{ 'is-open': one.id === person?.id }" :aria-current="one.id === person?.id ? 'true' : undefined" @click="open(one)">
                            <PersonAvatar :person="one" />
                            <span class="two-lines"><strong>{{ one.name }}</strong><small>{{ summary(one) }}</small></span>
                        </button>
                    </li>
                </ul>
                <UiEmpty v-if="!people.length" icon="pi pi-users">Nobody matches.</UiEmpty>
            </section>

            <section v-if="!person" class="one none">
                <UiEmpty kind="state" icon="pi pi-key" title="Choose someone">What they may do is shown here, and you can change it.</UiEmpty>
            </section>
            <section v-else :key="person.id" class="one" :aria-label="`Access of ${person.name}`">
                <div class="inner">
                    <Button label="Everyone" icon="pi pi-arrow-left" link class="back" @click="router.push({ query: {} })" />
                    <header class="record-head">
                        <PersonAvatar :person="person" size="xlarge" />
                        <div><h2>{{ person.name }}</h2><p>{{ [person.title, person.email].filter(Boolean).join(', ') }}</p></div>
                        <Tag :value="person.role" severity="secondary" class="role" />
                    </header>
                    <UiNotice v-if="person.role === 'owner'">The owner may do everything, and is the only one who can change access, roles and billing.</UiNotice>
                    <template v-else>
                        <UiNotice v-if="person.role === 'admin'">Admins may do everything else already. Only payroll, approving employee documents and offer amounts are up to you. To give someone less, make them a member under People.</UiNotice>
                        <div class="tools">
                            <template v-if="presets.length || others.length">
                                <span class="muted">Start from</span>
                                <Button v-for="preset in presets" :key="preset.value" :label="preset.label" size="small" severity="secondary" :aria-label="`Start from the set for ${preset.label}`" @click="start(preset)" />
                                <Select v-if="others.length" :model-value="null" :options="others" option-label="label" placeholder="Same as someone" aria-label="Start from what someone else has" size="small" :filter="others.length > 8" class="same" @update:model-value="start" />
                            </template>
                            <UiSearch v-if="person.role === 'member'" v-model="find" placeholder="Find a permission" class="to-end" />
                        </div>
                        <AccessSwitches :key="`${person.id}-${round}`" v-model="chosen" :role="person.role" :words="find" />
                        <p class="fine">Billing, roles, office tokens, and the office check-in guard stay with the owner.</p>
                    </template>
                </div>
                <UiSaveBar :shown="dirty" :count="changed" label="Save access" :busy="busy" @save="save" @discard="chosen = [...saved]" />
            </section>
        </div>

        <div v-else class="table-wrap by">
            <table v-if="groups.length" class="plain-table">
                <thead><tr><th scope="col">Permission</th><th scope="col">Who has it</th></tr></thead>
                <tbody v-for="group in groups" :key="group.label">
                    <tr class="group"><th scope="rowgroup" colspan="2">{{ group.label }}<small v-if="group.off">Turned off in this company</small></th></tr>
                    <tr v-for="item in group.items" :key="item.key">
                        <th scope="row"><strong>{{ item.label }}</strong><small>{{ item.help }}</small></th>
                        <td>
                            <div class="holders">
                                <button v-for="one in item.people" :key="one.id" type="button" :aria-label="`${one.name}: change access`" @click="open(one)"><PersonAvatar :person="one" />{{ one.name }}</button>
                                <span v-if="!item.people.length" class="muted">Only the owner</span>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <UiEmpty v-else kind="state" icon="pi pi-key" title="Nothing matches" />
            <p class="fine">The owner may do all of this and is not listed.</p>
        </div>
    </div>
</template>

<style scoped>
.access {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-width: 0;
    min-height: 0;
}

/* The people at the left and the one who is chosen, each with its own scrolling. */
.panes {
    display: flex;
    flex: 1;
    min-height: 0;
    border-top: 1px solid var(--line);
}

.people,
.one,
.by {
    position: relative;
    min-width: 0;
    overflow: auto;
    scrollbar-width: thin;
    scrollbar-color: var(--line-strong) transparent;
}

.people {
    flex: none;
    width: 300px;
    border-right: 1px solid var(--line);
}

.find-one {
    position: sticky;
    top: 0;
    z-index: 1;
    padding: 12px 12px 12px var(--edge);
    border-bottom: 1px solid var(--line-soft);
    background: var(--canvas);
}

ul {
    margin: 0;
    padding: 0;
    list-style: none;
}

.people .row-link { padding: 8px 12px 8px var(--edge); }
.one { flex: 1; }

.inner {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
    max-width: 880px;
    padding: 18px var(--edge) 72px;
}

.role { flex: none; text-transform: capitalize; }

.tools {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
}

.same.p-select.p-component { min-height: var(--control-sm); }
.to-end { margin-left: auto; }
.back.p-button.p-component { display: none; }

/* ---- By permission. */

.by {
    flex: 1;
    padding-bottom: 40px;
}

.by :is(th, td):first-child { padding-left: var(--edge); }
.by :is(th, td):last-child { padding-right: var(--edge); }
.by thead th { position: sticky; top: 0; z-index: 1; }
.by th[scope="row"] { width: 46%; padding-block: 9px; vertical-align: top; }
.by td { padding-block: 7px; }

.by .group > th {
    height: 38px;
    border-bottom-color: var(--line);
    background: var(--canvas);
    color: var(--ink);
    font-weight: 600;
}

.by tr:not(:first-child) + .group > th,
.by tbody + tbody .group > th { padding-top: 16px; }

.by strong {
    display: block;
    font-weight: 500;
}

.by small {
    color: var(--muted);
    font-size: var(--type-sm);
    line-height: 1.45;
}

.by .group small { margin-left: 10px; font-weight: 400; }
.by > .fine { padding: 12px var(--edge) 0; }

.holders {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}

.holders button {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    max-width: 100%;
    height: var(--control-sm);
    padding: 0 9px 0 4px;
    border: 1px solid var(--line-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    color: var(--text);
    font: inherit;
    cursor: pointer;
}

.holders button:hover { background: var(--hover-strong); }

.holders :deep(.p-avatar) {
    width: 20px;
    height: 20px;
    font-size: 9px;
}

@media (max-width: 900px) {
    /* One at a time: the list, or the person who was chosen from it. */
    .people { flex: 1; width: auto; border-right: 0; }
    .panes.chosen .people,
    .one.none { display: none; }
    .find-one { padding-right: var(--edge); }
    .find-one > * { max-width: none; flex: 1; }

    .back.p-button.p-component { display: inline-flex; justify-self: start; }
    .to-end { flex: 1 1 100%; margin-left: 0; }

    .by :is(table, thead, tbody, tr, th, td) { display: block; }
    .by thead { display: none; }
    .by th[scope="row"] { width: auto; height: auto; padding: 10px var(--edge) 0; border-bottom: 0; }
    .by td { height: auto; padding: 6px var(--edge) 10px; }
}
</style>
