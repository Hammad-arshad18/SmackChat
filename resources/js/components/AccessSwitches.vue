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
    <section v-for="group in groups" :key="group.label" class="access-group">
        <h3>
            <button type="button" :aria-expanded="group.open" :aria-controls="`${name}-${group.label}`" @click="flip(group)">
                <i :class="['pi', group.open ? 'pi-chevron-down' : 'pi-chevron-right']" aria-hidden="true" />
                <span>{{ group.label }}</span>
                <small v-if="group.off">Turned off in this company</small>
                <Tag :value="count(group) ? `${count(group)} of ${group.items.length}` : 'None'" :severity="count(group) ? 'success' : 'secondary'" />
            </button>
        </h3>
        <div v-if="group.open" :id="`${name}-${group.label}`" class="access-items">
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
            <div v-if="group.shown.length === group.items.length && group.items.length > 1" class="access-all">
                <Button v-if="count(group) < group.items.length" label="Turn all on" type="button" size="small" severity="secondary" text :aria-label="`Turn all of ${group.label} on`" @click="all(group, true)" />
                <Button v-if="count(group)" label="Turn all off" type="button" size="small" severity="secondary" text :aria-label="`Turn all of ${group.label} off`" @click="all(group, false)" />
            </div>
        </div>
    </section>
    <p v-if="!groups.length" class="fine">Nothing matches.</p>
</template>
