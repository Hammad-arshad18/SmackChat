<script setup>
import { groupsFor, togglePermission } from '@/lib/permissions';

/* The switches for extra access. `name` keeps the ids apart when two dialogs have them. */
const chosen = defineModel({ type: Array, default: () => [] });
defineProps({ name: { type: String, default: 'access' }, role: { type: String, default: 'member' } });
</script>

<template>
    <section v-for="group in groupsFor(role)" :key="group.label" class="access-group">
        <h3>{{ group.label }}</h3>
        <div v-for="item in group.items" :key="item.key" class="setting">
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
    </section>
</template>
