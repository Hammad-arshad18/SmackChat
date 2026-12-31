<script setup>
import { ref, watch } from 'vue';
import { errorText } from '@/api';
import { pollVotes } from '@/polls';
import { useOfficeStore } from '@/stores/office';

/** Who voted for what. Asked for when it is opened, not sent with every poll. */
const props = defineProps({
    message: { type: Object, required: true },
    poll: { type: Object, required: true },
});
const visible = defineModel('visible', { type: Boolean, default: false });
const office = useOfficeStore();
const votes = ref(null);
const problem = ref('');
let asked = 0;

async function load() {
    const mine = ++asked;
    problem.value = '';
    try {
        const answer = await pollVotes(office, props.message);
        if (mine === asked) votes.value = answer;
    } catch (error) {
        if (mine === asked) problem.value = errorText(error);
    }
}

watch(visible, (open) => {
    if (!open) return;
    votes.value = null;
    load();
});
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '26rem' }" class="smack-dialog">
        <template #header>
            <div class="dialog-title"><div><strong>Who voted</strong><small>{{ poll.question }}</small></div></div>
        </template>
        <div v-if="problem" class="voters" role="alert">
            <p>{{ problem }}</p>
            <div><Button label="Try again" severity="secondary" @click="load" /></div>
        </div>
        <p v-else-if="!votes" class="fine" role="status">Loading the names…</p>
        <div v-else class="voters">
            <section v-for="option in poll.options" :key="option.key">
                <h3><span>{{ option.text }}</span> <span>{{ votes[option.key]?.length || 0 }}</span></h3>
                <ul v-if="votes[option.key]?.length">
                    <li v-for="person in votes[option.key]" :key="person.id" class="who">
                        <PersonAvatar :person="person" />
                        <span>{{ person.name }}</span>
                    </li>
                </ul>
                <p v-else class="fine">No votes</p>
            </section>
        </div>
    </Dialog>
</template>

<style scoped>
.voters {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
}

h3 {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 8px;
    font-size: var(--type-base);
    overflow-wrap: anywhere;
}

ul {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}
</style>
