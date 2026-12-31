<script setup>
/**
 * Who is around: the people online, one press from a message, then who is on leave, and the rest
 * as faces at the foot. Today passes the people in. This only shows them.
 */
import { computed } from 'vue';
import UiEmpty from '@/components/ui/UiEmpty.vue';
import { awayLabel } from '@/lib/leave';

const props = defineProps({
    online: { type: Array, required: true },
    onLeave: { type: Array, required: true },
    // Everyone else in the company, online or not.
    others: { type: Array, required: true },
    slug: { type: String, required: true },
});

defineEmits(['message']);

const offline = computed(() => props.others.filter((person) => !props.online.some((here) => here.id === person.id)));
const faces = computed(() => offline.value.slice(0, 6));
</script>

<template>
    <section class="pulse">
        <header class="card-head">
            <div>
                <p class="card-kicker">Team pulse</p>
                <h2>{{ online.length }} online now</h2>
            </div>
            <RouterLink :to="`/w/${slug}/members`" class="text-link">Directory <i class="pi pi-arrow-right" aria-hidden="true" /></RouterLink>
        </header>

        <ul v-if="online.length" class="pulse-list">
            <li v-for="person in online.slice(0, 5)" :key="person.id">
                <button type="button" class="pulse-row" :aria-label="`Message ${person.name}`" @click="$emit('message', person)">
                    <span class="presence-avatar online">
                        <PersonAvatar :person="person" />
                    </span>
                    <span class="pulse-copy">
                        <strong>{{ person.name }}</strong>
                        <small>{{ person.status_text || person.title || 'Available' }}</small>
                    </span>
                    <span class="pulse-go"><i class="pi pi-send" aria-hidden="true" /> Message</span>
                </button>
            </li>
        </ul>
        <UiEmpty v-else icon="pi pi-moon">The floor is quiet. Everyone is away right now.</UiEmpty>

        <RouterLink v-if="onLeave.length" :to="`/w/${slug}/leave`" class="pulse-leave">
            <i class="pi pi-calendar-minus" aria-hidden="true" />
            <span>
                <template v-if="onLeave.length === 1">{{ onLeave[0].name }} is on leave · {{ awayLabel(onLeave[0].on_leave) }}</template>
                <template v-else>{{ onLeave.length }} people are on leave today</template>
            </span>
        </RouterLink>

        <p v-if="offline.length" class="pulse-rest">
            <span class="pulse-faces" aria-hidden="true">
                <PersonAvatar v-for="person in faces" :key="person.id" :person="person" />
            </span>
            <span>{{ offline.length }} offline</span>
        </p>
    </section>
</template>

<style scoped>
.pulse {
    display: flex;
    flex-direction: column;
}

.pulse-list {
    display: grid;
    gap: 2px;
    margin: 0 -8px;
    padding: 0;
    list-style: none;
}

.pulse-row {
    display: flex;
    align-items: center;
    gap: 10px;
    width: 100%;
    padding: 7px 8px;
    border: 0;
    border-radius: 12px;
    background: transparent;
    color: var(--text);
    text-align: left;
    cursor: pointer;
    transition: background 0.16s ease;
}

.pulse-row:hover,
.pulse-row:focus-visible {
    background: color-mix(in srgb, var(--primary) 6%, var(--surface));
}

.pulse-copy {
    display: grid;
    flex: 1;
    gap: 1px;
    min-width: 0;
}

.pulse-copy strong {
    color: var(--ink);
    font-size: 0.84rem;
    font-weight: 600;
}

.pulse-copy small {
    overflow: hidden;
    color: var(--muted);
    font-size: 0.74rem;
    white-space: nowrap;
    text-overflow: ellipsis;
}

/* What pressing the row does, said when the pointer is on it. A finger has no hover, so there it stays. */
.pulse-go {
    display: inline-flex;
    flex: none;
    align-items: center;
    gap: 5px;
    color: var(--primary);
    font-size: 0.74rem;
    font-weight: 600;
    opacity: 0;
    transition: opacity 0.16s ease;
}

.pulse-go i {
    font-size: 0.7rem;
}

.pulse-row:is(:hover, :focus-visible) .pulse-go {
    opacity: 1;
}

@media (hover: none) {
    .pulse-go {
        opacity: 1;
    }
}

.pulse-leave {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-top: 10px;
    color: var(--muted-strong);
    font-size: 0.78rem;
    line-height: 1.4;
    text-decoration: none;
}

.pulse-leave:hover {
    color: var(--primary);
}

.pulse-rest {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: auto 0 0;
    padding-top: 12px;
    color: var(--muted);
    font-size: 0.76rem;
}

.pulse-list + .pulse-rest,
.pulse-leave + .pulse-rest,
.pulse :deep(.empty-mini) + .pulse-rest {
    margin-top: 12px;
    border-top: 1px solid var(--line);
}

/* Faces that overlap a little, and are quieter than the people who are here. */
.pulse-faces {
    display: flex;
    padding-left: 6px;
}

.pulse-faces :deep(.p-avatar) {
    width: 24px;
    height: 24px;
    margin-left: -6px;
    box-shadow: 0 0 0 2px var(--surface);
    font-size: 0.68rem;
    filter: grayscale(0.6);
    opacity: 0.75;
}
</style>
