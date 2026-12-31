<script setup>
/** The seed accounts, one press each. The page shows it on a developer's machine only. */
defineEmits(['pick']);

const people = [
    { email: 'ada@northwind.test', name: 'Ada', role: 'Owner', colour: '#e23d2b' },
    { email: 'lin@northwind.test', name: 'Lin', role: 'Admin', colour: '#1d4e89' },
    { email: 'grace@northwind.test', name: 'Grace', role: 'Member', colour: '#0f6e62' },
];
</script>

<template>
    <div class="demo-box">
        <div class="demo-head"><span><i class="pi pi-sparkles" /> Demo access</span><Tag value="Dev only" severity="secondary" /></div>
        <div class="demo-buttons">
            <button v-for="person in people" :key="person.email" type="button" @click="$emit('pick', person.email)">
                <Avatar :label="person.name[0]" shape="circle" :style="{ background: person.colour, color: '#fff' }" />
                <span>{{ person.name }}</span>
                <small>{{ person.role }}</small>
            </button>
        </div>
    </div>
</template>

<style scoped>
.demo-buttons small {
    margin-left: auto;
    color: var(--muted);
}
</style>
