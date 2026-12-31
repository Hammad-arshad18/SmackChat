<script setup>
/** The lit half of the sign-in and invite pages: a piece of the product on an example day, and what to know about it. */
import SampleTeam from '@/components/auth/SampleTeam.vue';

defineProps({
    facts: { type: Array, default: () => ['Messages are end to end encrypted', 'History for 90 days, or forever'] },
});
</script>

<template>
    <div class="sample" role="img" aria-label="An example of Team today: who is in, on a break or on leave"><SampleTeam /></div>
    <ul>
        <li v-for="fact in facts" :key="fact"><i class="pi pi-check" aria-hidden="true" />{{ fact }}</li>
    </ul>
</template>

<style scoped>
.sample {
    min-width: 0;
    color: var(--text);
    user-select: none;
}

ul {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 20px;
    margin: 0;
    padding: 0;
    color: var(--pine-muted);
    list-style: none;
}

li {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

li .pi { color: var(--lumen); font-size: 14px; }
</style>
