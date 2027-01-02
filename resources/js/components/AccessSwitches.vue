<script setup>
import { computed, ref } from 'vue';
import { groupsFor, togglePermission } from '@/lib/permissions';
import { useOfficeStore } from '@/stores/office';

/* The switches for extra access, an area at a time. `name` keeps the ids apart when two places have them. */
const chosen = defineModel({ type: Array, default: () => [] });
const props = defineProps({ name: { type: String, default: 'access' }, role: { type: String, default: 'member' }, words: { type: String, default: '' } });
const office = useOfficeStore();

const count = (group) => group.items.filter((item) => chosen.value.includes(item.key)).length;
/** What someone opened or closed. Until then, an area is open when something of it is given. */
const turned = ref({});
const started = new Set(groupsFor(props.role).filter(count).map((group) => group.label));
const groups = computed(() => {
    const needle = props.words.trim().toLowerCase();
    const all = groupsFor(props.role);

    return all.map((group) => ({
        ...group,
        shown: needle && !group.label.toLowerCase().includes(needle) ? group.items.filter((item) => `${item.label} ${item.help}`.toLowerCase().includes(needle)) : group.items,
        open: Boolean(needle) || (turned.value[group.label] ?? (all.length === 1 || started.has(group.label))),
        off: group.module && !office.workspace?.[group.module]?.enabled,
    })).filter((group) => group.shown.length);
});
const flip = (group) => { turned.value = { ...turned.value, [group.label]: !group.open }; };
function all(group, on) {
    chosen.value = group.items.reduce((list, item) => togglePermission(list, item.key, on), chosen.value);
}
</script>

<template>
    <div v-if="groups.length" class="groups">
        <section v-for="group in groups" :key="group.label">
            <h3>
                <button type="button" :aria-expanded="group.open" :aria-controls="`${name}-${group.label}`" @click="flip(group)">
                    <i class="pi pi-chevron-right" :class="{ open: group.open }" aria-hidden="true" />
                    <span>{{ group.label }}</span>
                    <small v-if="group.off">Turned off in this company</small>
                    <span class="count" :class="{ some: count(group) }">{{ count(group) ? `${count(group)} of ${group.items.length}` : 'None' }}</span>
                </button>
            </h3>
            <div v-if="group.open" :id="`${name}-${group.label}`" class="items">
                <div v-for="item in group.shown" :key="item.key" class="setting">
                    <div class="setting-copy">
                        <label :for="`${name}-${item.key}`">{{ item.label }}</label>
                        <small :id="`${name}-help-${item.key}`">{{ item.help }}</small>
                    </div>
                    <div class="setting-control">
                        <ToggleSwitch
                            :model-value="chosen.includes(item.key)"
                            :input-id="`${name}-${item.key}`"
                            :aria-describedby="`${name}-help-${item.key}`"
                            @update:model-value="chosen = togglePermission(chosen, item.key, $event)"
                        />
                    </div>
                </div>
                <div v-if="group.shown.length === group.items.length && group.items.length > 1" class="all">
                    <Button v-if="count(group) < group.items.length" label="Turn all on" type="button" link :aria-label="`Turn all of ${group.label} on`" @click="all(group, true)" />
                    <Button v-if="count(group)" label="Turn all off" type="button" link :aria-label="`Turn all of ${group.label} off`" @click="all(group, false)" />
                </div>
            </div>
        </section>
    </div>
    <p v-else class="muted">Nothing matches.</p>
</template>

<style scoped>
.groups {
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

section + section { border-top: 1px solid var(--line); }

h3 button {
    display: flex;
    align-items: center;
    gap: 9px;
    width: 100%;
    min-height: 42px;
    padding: 0 16px 0 12px;
    border: 0;
    background: none;
    color: var(--ink);
    font: inherit;
    font-size: var(--type-base);
    font-weight: 500;
    text-align: left;
    cursor: pointer;
    transition: background var(--motion-fast) ease;
}

h3 button:hover { background: var(--hover); }
h3 button[aria-expanded="true"] { background: var(--surface-2); font-weight: 600; }
h3 button:focus-visible { outline-offset: -2px; }
h3 .pi { color: var(--muted); font-size: 14px; transition: transform var(--motion-fast) ease; }
h3 .pi.open { transform: rotate(90deg); }

h3 small,
.count {
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 400;
}

.count { margin-left: auto; white-space: nowrap; }
.count.some { color: var(--primary); font-weight: 500; }

.items {
    padding: 0 16px 0 35px;
    border-top: 1px solid var(--line-soft);
}

.items .setting { padding: 11px 0; }
.items .setting:first-child { border-top: 0; }

.all {
    display: flex;
    gap: 18px;
    padding: 11px 0 13px;
    border-top: 1px solid var(--line-soft);
}

@media (max-width: 700px) {
    .items { padding-left: 16px; }
}
</style>
