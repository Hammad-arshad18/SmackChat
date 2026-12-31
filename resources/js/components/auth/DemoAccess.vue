<script setup>
/** The seed accounts, one press each. The page shows it on a developer's machine only. */
defineEmits(['pick']);

const people = [
    { id: 1, email: 'ada@northwind.test', name: 'Ada', role: 'Owner' },
    { id: 2, email: 'lin@northwind.test', name: 'Lin', role: 'Admin' },
    { id: 3, email: 'grace@northwind.test', name: 'Grace', role: 'Member' },
];
</script>

<template>
    <section class="demo" aria-label="Demo access">
        <p>Demo access, on a developer’s machine only</p>
        <div class="rows">
            <button v-for="person in people" :key="person.email" type="button" class="row-link" @click="$emit('pick', person.email)">
                <PersonAvatar :person="person" />
                <strong>{{ person.name }}</strong>
                <span class="muted">{{ person.role }}</span>
            </button>
        </div>
    </section>
</template>

<style scoped>
.demo {
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

p {
    padding: 8px 12px;
    border-bottom: 1px solid var(--line);
    background: var(--surface-2);
    color: var(--muted);
    font-size: var(--type-sm);
}

.row-link { padding: 6px 12px; }
.row-link .muted { margin-left: auto; }
</style>
