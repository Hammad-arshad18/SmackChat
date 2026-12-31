<script setup>
/**
 * The person's own shift, in the top bar of every page but Today, which has all of it: the day so far as
 * a row of ticks, what it comes to, and its buttons. On a phone only the button that is meant is left.
 */
import UiTicks from '@/components/ui/UiTicks.vue';
import { useShift } from '@/shift';
import { useOfficeStore } from '@/stores/office';

const office = useOfficeStore();
const shift = useShift();
</script>

<template>
    <div class="island" :class="{ bare: !shift.actions.value.length }">
        <RouterLink :to="`/w/${office.slug}/attendance`" class="island-state" v-tooltip.bottom="shift.note.value || undefined">
            <UiTicks v-if="shift.worked.value" :amount="shift.progress.value" :whole="100" :most="12" />
            <span v-else class="lamp" aria-hidden="true" />
            <span class="says" :class="`is-${shift.tone.value}`">{{ shift.said.value }}</span>
        </RouterLink>
        <button
            v-for="action in shift.actions.value"
            :key="action.punch"
            type="button"
            class="punch"
            :class="{ main: action.main, 'is-leaving': action.punch === 'check_out' }"
            :aria-busy="shift.busy.value === action.punch || undefined"
            :disabled="Boolean(shift.busy.value)"
            @click="shift.punch(action.punch)"
        >
            <i v-if="shift.busy.value === action.punch" class="pi pi-spin pi-spinner" aria-hidden="true" />{{ action.label }}
        </button>
    </div>
</template>

<style scoped>
.island {
    --tick: var(--lumen);
    --tick-rest: var(--pine-dim);
    --tick-width: 2.5px;
    display: flex;
    flex: none;
    align-items: center;
    gap: 4px;
    height: 40px;
    padding: 4px;
    border-radius: 20px;
    background: radial-gradient(120% 200% at 0% -40%, rgba(64, 214, 160, 0.42), transparent 60%), var(--pine);
    box-shadow: inset 0 0 0 1px var(--pine-line), 0 8px 20px -10px rgba(4, 50, 36, 0.7);
    color: var(--pine-ink);
}

.island-state {
    display: inline-flex;
    align-items: center;
    gap: 11px;
    height: 32px;
    padding: 0 12px 0 13px;
    border-radius: 16px;
    color: inherit;
    font-weight: 500;
    text-decoration: none;
    white-space: nowrap;
}

.island-state:focus-visible { outline-color: var(--lumen); outline-offset: -2px; }
.says.is-warn { color: #ffd48a; }

.lamp {
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--pine-muted);
}

.punch { height: 32px; padding: 0 14px; border-radius: 16px; }

@media (max-width: 640px) {
    .is-leaving,
    .island:not(.bare) .island-state { display: none; }
    .island { padding: 3px; }
    .punch { height: 34px; }
    .says { max-width: 40vw; overflow: hidden; text-overflow: ellipsis; }
}
</style>
