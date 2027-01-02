<script setup>
import { computed } from 'vue';
import { readersOf } from '@/lib/receipts';
import { useOfficeStore } from '@/stores/office';

/** Who has seen one message of the viewer's own, by name. */
const props = defineProps({
    receipts: { type: Object, default: null },
    messageId: { type: Number, required: true },
});
const office = useOfficeStore();

const groups = computed(() => {
    const readers = readersOf(props.receipts, props.messageId);
    // Someone who joined a moment ago is not in the list of people yet.
    const people = (ids) => ids.map((id) => office.members.find((member) => member.id === id) || { id, name: 'Someone' });

    return [
        { key: 'seen', label: 'Seen by', people: people(readers.seen) },
        { key: 'waiting', label: 'Not seen yet', people: people(readers.waiting) },
        { key: 'hidden', label: 'Read receipts off', people: people(readers.hidden) },
    ].filter((group) => group.people.length);
});
</script>

<template>
    <!-- The popover moves the focus here, so the names can be read out and scrolled from the keyboard. -->
    <div class="readers" tabindex="-1" autofocus>
        <section v-for="group in groups" :key="group.key">
            <h3>{{ group.label }} <span>{{ group.people.length }}</span></h3>
            <ul>
                <li v-for="person in group.people" :key="person.id" class="who">
                    <PersonAvatar :person="person" />
                    <span>{{ person.name }}</span>
                </li>
            </ul>
        </section>
        <p v-if="!groups.length" class="fine">Read receipts are off.</p>
    </div>
</template>

<style scoped>
.readers {
    position: relative;
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 14px;
    width: min(16rem, 72vw);
    max-height: min(20rem, 50vh);
    overflow-y: auto;
    outline: none;
}

h3 {
    display: flex;
    justify-content: space-between;
    margin-bottom: 8px;
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
}

ul {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}

li > span:last-child {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
</style>
