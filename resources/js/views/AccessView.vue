<script setup>
import { computed, ref, watch } from 'vue';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import AccessSwitches from '@/components/AccessSwitches.vue';
import { holds, inOrder, PERMISSION_GROUPS, permissionsFor, PRESETS } from '@/lib/permissions';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** Who may do what: one person at a time, or one permission at a time. For the owner only. */
const route = useRoute();
const router = useRouter();
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();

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
const summary = (person) => (person.role === 'owner' ? 'Everything' : [person.role === 'admin' ? 'Admin' : '', extra(person).length ? `${extra(person).length} extra` : person.role === 'member' ? 'No extra access' : ''].filter(Boolean).join(' · '));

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

/* A set to start from: ready-made, or what someone else has. */
const starts = computed(() => {
    const usable = (keys) => inOrder(permissionsFor(person.value.role, keys));

    return [
        { label: 'Ready-made', items: PRESETS.map((preset) => ({ value: preset.value, label: preset.label, keys: usable(preset.keys) })) },
        { label: 'Same as', items: office.members.filter((one) => one.id !== person.value.id && one.role !== 'owner').map((one) => ({ value: `person-${one.id}`, label: one.name, keys: usable(extra(one)) })) },
    ].map((group) => ({ ...group, items: group.items.filter((item) => item.keys.length) })).filter((group) => group.items.length);
});
const round = ref(0);
function start(value) {
    const from = starts.value.flatMap((group) => group.items).find((item) => item.value === value);
    if (!from) return;
    chosen.value = [...from.keys];
    find.value = '';
    // Drawn anew, so that the areas with something in them are open.
    round.value += 1;
}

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
            rejectProps: { label: 'Stay', severity: 'secondary', text: true },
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
    <div class="page access-page">
        <Button label="People" icon="pi pi-arrow-left" text size="small" severity="secondary" class="employee-back" @click="router.push(`/w/${office.slug}/members`)" />
        <header class="page-head">
            <div>
                <p class="eyebrow">People</p>
                <h1 class="display-title">Access</h1>
                <p class="lede">Who may do what, on top of being a member or an admin.</p>
            </div>
        </header>
        <SelectButton :model-value="view" :options="views" option-label="label" option-value="value" :allow-empty="false" class="payroll-tabs" aria-label="How to look at access" @update:model-value="chooseView" />

        <div v-if="view === 'people'" class="access-layout" :class="{ chosen: person }">
            <section class="panel access-list" aria-label="People">
                <InputText v-model="words" type="search" placeholder="Search people" aria-label="Search people" fluid />
                <ul>
                    <li v-for="one in people" :key="one.id">
                        <button type="button" :class="{ active: one.id === person?.id }" :aria-current="one.id === person?.id ? 'true' : undefined" @click="open(one)">
                            <PersonAvatar :person="one" />
                            <span><strong>{{ one.name }}</strong><small>{{ summary(one) }}</small></span>
                        </button>
                    </li>
                </ul>
                <p v-if="!people.length" class="fine">Nobody matches.</p>
            </section>

            <section v-if="!person" class="panel access-none">
                <i class="pi pi-key" aria-hidden="true" />
                <p>Choose someone to see and change what they may do.</p>
            </section>
            <section v-else class="panel access-one">
                <Button label="Everyone" icon="pi pi-arrow-left" text size="small" severity="secondary" class="access-back" @click="router.push({ query: {} })" />
                <header class="access-person">
                    <PersonAvatar :person="person" size="large" />
                    <div class="setting-copy"><h2>{{ person.name }}</h2><small>{{ [person.title, person.email].filter(Boolean).join(' · ') }}</small></div>
                    <Tag :value="person.role" severity="secondary" />
                </header>
                <p v-if="person.role === 'owner'" class="settings-note"><i class="pi pi-info-circle" aria-hidden="true" /><span>The owner may do everything, and is the only one who can change access, roles and billing.</span></p>
                <template v-else>
                    <p v-if="person.role === 'admin'" class="settings-note"><i class="pi pi-info-circle" aria-hidden="true" /><span>Admins may do everything else already. Only payroll and approving employee documents are up to you. To give someone less, make them a member under People.</span></p>
                    <div class="access-tools">
                        <Select v-if="starts.length" :model-value="null" :options="starts" option-label="label" option-value="value" option-group-label="label" option-group-children="items" placeholder="Start from…" aria-label="Start from a ready-made set or another person" @update:model-value="start" />
                        <InputText v-if="person.role === 'member'" v-model="find" type="search" placeholder="Find a permission" aria-label="Find a permission" />
                    </div>
                    <AccessSwitches :key="`${person.id}-${round}`" v-model="chosen" :role="person.role" :words="find" />
                    <p class="fine access-owner">Billing, roles, office tokens, and the office check-in guard stay with the owner.</p>
                    <div v-if="dirty" class="panel employee-save">
                        <span>Not saved yet.</span>
                        <Button label="Discard" text severity="secondary" :disabled="busy" @click="chosen = [...saved]" />
                        <Button label="Save access" icon="pi pi-check" :loading="busy" @click="save" />
                    </div>
                </template>
            </section>
        </div>

        <template v-else>
            <InputText v-model="words" type="search" class="asset-search" placeholder="Find a permission" aria-label="Find a permission" />
            <section v-for="group in groups" :key="group.label" class="panel">
                <header class="card-head"><h2>{{ group.label }}</h2><Tag v-if="group.off" value="Turned off in this company" severity="secondary" /></header>
                <ul class="access-holders">
                    <li v-for="item in group.items" :key="item.key">
                        <div class="setting-copy"><strong>{{ item.label }}</strong><small>{{ item.help }}</small></div>
                        <div class="access-names">
                            <button v-for="one in item.people" :key="one.id" type="button" :aria-label="`${one.name}: change access`" @click="open(one)"><PersonAvatar :person="one" /><span>{{ one.name }}</span></button>
                            <span v-if="!item.people.length" class="fine">Only the owner</span>
                        </div>
                    </li>
                </ul>
            </section>
            <p v-if="!groups.length" class="fine">Nothing matches.</p>
            <p class="fine">The owner may do all of this and is not listed.</p>
        </template>
    </div>
</template>
