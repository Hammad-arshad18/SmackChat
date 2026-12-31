<script setup>
/**
 * One person on the People page: who they are, their role, whether they are around, and the two
 * things done with a colleague most often: a message, and their details. The page decides what
 * happens on each of them.
 */
import { computed } from 'vue';
import { shortDay } from '@/lib/employees';
import { awayLabel } from '@/lib/leave';
import { permissionLabel, permissionsFor } from '@/lib/permissions';
import { isoDate, timeAgo } from '@/time';

const props = defineProps({
    person: { type: Object, required: true },
    // The card of whoever is looking.
    me: { type: Boolean, default: false },
    online: { type: Boolean, default: false },
});

defineEmits(['message', 'details', 'record']);

const SEVERITY = { owner: 'contrast', admin: 'warn' };

// What the owner gave them on top of the role.
const extra = computed(() => permissionsFor(props.person.role, props.person.permissions));
const role = computed(() => (extra.value.length ? `${props.person.role} +${extra.value.length}` : props.person.role));
const joined = computed(() => (props.person.joined_at ? shortDay(isoDate(new Date(props.person.joined_at))) : 'recently'));
const state = computed(() => {
    if (props.person.on_leave) return { kind: 'leave', text: `On leave · ${awayLabel(props.person.on_leave)}` };
    if (props.person.status_text) return { kind: props.online ? 'online' : 'away', text: props.person.status_text };
    if (props.online) return { kind: 'online', text: 'Online now' };

    return { kind: 'away', text: props.person.last_seen_at ? `Last seen ${timeAgo(props.person.last_seen_at)}` : 'Away' };
});
</script>

<template>
    <article class="person" :class="{ me }">
        <div class="person-top">
            <span class="presence-avatar" :class="{ online }">
                <PersonAvatar :person="person" size="large" />
            </span>
            <div class="person-copy">
                <strong>{{ person.name }} <span v-if="me" class="person-you">You</span></strong>
                <small>{{ person.title || person.email }}</small>
            </div>
            <Tag v-if="person.access_revoked" value="No access" icon="pi pi-lock" severity="danger" />
            <Tag v-else v-tooltip.top="extra.map(permissionLabel).join(', ')" :value="role" :severity="SEVERITY[person.role] || 'secondary'" />
        </div>

        <p class="person-state" :class="state.kind">
            <i v-if="state.kind === 'leave'" class="pi pi-calendar-minus" aria-hidden="true" />
            <span v-else class="person-dot" />
            <span>{{ state.text }}</span>
        </p>

        <footer class="person-foot">
            <span>Joined {{ joined }}</span>
            <div>
                <Button v-if="me" label="My details" icon="pi pi-id-card" severity="secondary" text size="small" @click="$emit('record')" />
                <Button v-else label="Message" icon="pi pi-send" severity="secondary" text size="small" @click="$emit('message')" />
                <Button v-tooltip.top="'Details'" icon="pi pi-ellipsis-h" severity="secondary" text rounded size="small" :aria-label="`Details of ${person.name}`" @click="$emit('details')" />
            </div>
        </footer>
    </article>
</template>

<style scoped>
.person {
    display: flex;
    flex-direction: column;
    gap: 10px;
    min-width: 0;
    padding: 16px 16px 10px;
    border: 1px solid var(--line);
    border-radius: 14px;
    background: var(--surface);
    transition: border-color 0.16s ease, box-shadow 0.16s ease;
}

.person:hover,
.person:focus-within {
    border-color: var(--line-strong);
    box-shadow: var(--shadow-sm);
}

.person.me {
    border-color: color-mix(in srgb, var(--primary) 38%, var(--line));
}

.person-top {
    display: flex;
    align-items: center;
    gap: 11px;
    min-width: 0;
}

.person-top :deep(.p-tag) {
    flex: none;
    align-self: flex-start;
    max-width: 40%;
}

.person-copy {
    display: grid;
    flex: 1;
    gap: 1px;
    min-width: 0;
}

.person-copy strong,
.person-copy small {
    overflow: hidden;
    white-space: nowrap;
    text-overflow: ellipsis;
}

.person-copy strong {
    color: var(--ink);
    font-size: 0.92rem;
    font-weight: 650;
}

.person-copy small {
    color: var(--muted);
    font-size: 0.76rem;
}

.person-you {
    margin-left: 3px;
    padding: 1px 6px;
    border-radius: 6px;
    background: var(--primary-soft);
    color: var(--primary-strong);
    font-size: 0.66rem;
    font-weight: 650;
    vertical-align: 1px;
}

.app-dark .person-you {
    color: var(--primary);
}

.person-state {
    display: flex;
    align-items: center;
    gap: 7px;
    min-height: 1.2rem;
    margin: 0;
    color: var(--muted);
    font-size: 0.78rem;
}

.person-state.online {
    color: var(--text);
}

.person-state.leave {
    color: var(--muted-strong);
    font-weight: 600;
}

.person-state i {
    font-size: 0.78rem;
}

.person-dot {
    flex: none;
    width: 7px;
    height: 7px;
    border-radius: 99px;
    background: var(--line-strong);
}

.person-state.online .person-dot {
    background: #34d399;
    box-shadow: 0 0 0 3px color-mix(in srgb, #34d399 22%, transparent);
}

.person-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-top: auto;
    padding-top: 6px;
    border-top: 1px solid var(--line);
}

.person-foot > span {
    min-width: 0;
    overflow: hidden;
    color: var(--muted);
    font-size: 0.72rem;
    white-space: nowrap;
    text-overflow: ellipsis;
}

.person-foot > div {
    display: flex;
    flex: none;
    align-items: center;
    margin-right: -8px;
}

.person-foot :deep(.p-button) {
    color: var(--muted-strong);
    font-size: 0.78rem;
}

.person-foot :deep(.p-button:hover) {
    color: var(--primary);
}
</style>
