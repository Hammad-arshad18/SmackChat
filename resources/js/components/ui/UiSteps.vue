<script setup>
/**
 * How far something is on its way, as numbered steps: a payroll, a supplies request, a gate pass.
 * `steps` are the words in their order, `at` the index of the one it is at now. All before it are done.
 */
defineProps({
    steps: { type: Array, required: true },
    at: { type: Number, required: true },
    // The last step was reached: it is done as well, not still going on.
    finished: { type: Boolean, default: false },
    // It ended here and goes no further: declined, cancelled.
    stopped: { type: Boolean, default: false },
});
</script>

<template>
    <ol class="steps" aria-label="Progress">
        <li
            v-for="(step, index) in steps"
            :key="step"
            :class="{ 'is-done': index < at || (finished && index === at), 'is-now': index === at && !stopped && !finished, 'is-stopped': index === at && stopped }"
            :aria-current="index === at ? 'step' : undefined"
        >
            <span aria-hidden="true"><i v-if="index < at || (finished && index === at)" class="pi pi-check" /><i v-else-if="index === at && stopped" class="pi pi-times" /><template v-else>{{ index + 1 }}</template></span>{{ step }}
        </li>
    </ol>
</template>
