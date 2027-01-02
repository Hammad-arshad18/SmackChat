<script setup>
/** Finds a message in this conversation. The words are looked for on this device: the server never gets them. */
import { onBeforeUnmount, ref, watch } from 'vue';
import { searchMessages } from '@/e2e';
import { useOfficeStore } from '@/stores/office';
import { formatClock, formatDay } from '@/time';

const props = defineProps({
    channel: { type: String, required: true },
});
const visible = defineModel('visible', { type: Boolean, default: false });
const emit = defineEmits(['open']);

const office = useOfficeStore();
const query = ref('');
const results = ref([]);
const busy = ref(false);
let timer;
let token = 0;

watch(visible, (open) => {
    if (!open) return;
    query.value = '';
    results.value = [];
});

watch(query, (value) => {
    clearTimeout(timer);
    const needle = value.trim();
    const mine = ++token;

    if (needle.length < 2) {
        results.value = [];
        busy.value = false;
        return;
    }

    busy.value = true;
    timer = setTimeout(async () => {
        const found = await searchMessages(office, needle, props.channel).catch(() => []);
        // Something else was typed meanwhile.
        if (mine !== token) return;
        results.value = found;
        busy.value = false;
    }, 240);
});

function open(result) {
    visible.value = false;
    emit('open', result);
}

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <Dialog v-model:visible="visible" modal header="Search this conversation" :style="{ width: '36rem' }" class="smack-dialog">
        <IconField>
            <InputIcon :class="busy ? 'pi pi-spin pi-spinner' : 'pi pi-search'" />
            <InputText v-model="query" placeholder="Find a message" aria-label="Find a message" autocomplete="off" fluid autofocus />
        </IconField>
        <div v-if="results.length" class="rows found">
            <button v-for="result in results" :key="result.message.id" type="button" class="row-link" @click="open(result)">
                <PersonAvatar :person="result.message.user" />
                <span class="found-words">
                    <span class="found-head"><strong>{{ result.message.user?.name || 'Someone' }}</strong><time>{{ formatDay(result.message.created_at) }}, {{ formatClock(result.message.created_at) }}</time></span>
                    <span>{{ result.snippet }}</span>
                </span>
            </button>
        </div>
        <p v-else class="fine found-none" role="status">
            <template v-if="query.trim().length < 2">Type at least two characters.</template>
            <template v-else-if="!busy">No messages matched “{{ query.trim() }}”.</template>
            <template v-else>Searching on this device.</template>
        </p>
    </Dialog>
</template>

<style scoped>
.found {
    max-height: 52dvh;
    margin: 12px -20px -20px;
    overflow: auto;
    border-top: 1px solid var(--line);
}

.found .row-link {
    align-items: flex-start;
    padding-inline: 20px;
}

.found-words {
    display: grid;
    flex: 1;
    grid-template-columns: minmax(0, 1fr);
    gap: 1px;
    min-width: 0;
    line-height: 1.5;
    overflow-wrap: anywhere;
}

.found-head {
    display: flex;
    align-items: baseline;
    gap: 8px;
}

.found-head time {
    color: var(--muted);
    font-size: var(--type-sm);
}

.found-none { padding: 14px 0 4px; }
</style>
