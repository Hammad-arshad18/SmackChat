<script setup>
import { computed, ref, watch } from 'vue';
import PendingMessage from '@/components/PendingMessage.vue';
import { discardMessage, retryMessage, useRefused } from '@/outbox';

/**
 * Every message that was refused, wherever it was written. The conversation or the thread
 * it belongs to may be gone, and then this is the only place left to see it.
 */
const refused = useRefused();
const open = ref(false);
const label = computed(() => (refused.value.length === 1 ? '1 message not sent' : `${refused.value.length} messages not sent`));

watch(refused, (items) => {
    if (!items.length) open.value = false;
});
</script>

<template>
    <button v-if="refused.length" type="button" class="unsent-link" @click="open = true">
        <i class="pi pi-exclamation-circle" />
        <span>{{ label }}</span>
    </button>

    <Dialog v-model:visible="open" modal header="Messages not sent" :style="{ width: '32rem' }" class="smack-dialog">
        <div class="unsent-list">
            <section v-for="item in refused" :key="item.id">
                <p class="fine">{{ item.parentId ? 'Reply in' : 'To' }} {{ item.label || 'a conversation' }}</p>
                <PendingMessage :item="item" @retry="retryMessage(item.id)" @discard="discardMessage(item)" />
            </section>
        </div>
    </Dialog>
</template>
