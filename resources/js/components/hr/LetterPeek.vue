<script setup>
import UiEmpty from '@/components/ui/UiEmpty.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import UiPeek from '@/components/ui/UiPeek.vue';
import UiState from '@/components/ui/UiState.vue';
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import api from '@/api';
import { shortDay } from '@/lib/employees';
import { LETTER_STATUS, LETTER_TONES } from '@/lib/hr';
import { firstPage } from '@/lib/pdf';
import { useAuthStore } from '@/stores/auth';
import { isoDate } from '@/time';

/**
 * One letter beside the list: what it is, and its first page as it was issued. Reading someone else's
 * letter is written to the audit log, so its page is only fetched when it is asked for.
 */
const props = defineProps({
    letter: { type: Object, required: true },
    // Where its PDF is in the API.
    path: { type: String, required: true },
});
defineEmits(['close', 'open', 'cancel']);
const dayOf = (time) => shortDay(isoDate(new Date(time)));
const page = useTemplateRef('page');
const mine = props.letter.user.id === useAuthStore().user.id;
const asked = ref(false);
const drawing = ref(false);
const problem = ref(false);
const facts = computed(() => [
    { label: 'Number', value: props.letter.number },
    { label: 'Person', value: props.letter.user.name },
    { label: 'Addressed to', value: props.letter.addressed_to },
    { label: 'Needed for', value: props.letter.purpose },
    { label: 'Asked on', value: dayOf(props.letter.asked_at) },
    { label: 'Decided on', value: props.letter.decided_at ? dayOf(props.letter.decided_at) : '' },
    { label: 'Signed by', value: props.letter.status === 'issued' ? props.letter.signed_by : '' },
    { label: 'Note', value: props.letter.decision_note },
    { label: 'Shared', value: props.letter.shared ? '' : 'Not shared with them' },
]);

async function show() {
    asked.value = true;
    drawing.value = true;
    try {
        const { data: bytes } = await api.get(props.path, { responseType: 'blob' });
        const canvas = await firstPage(bytes, 1200);
        drawing.value = false;
        await nextTick();
        if (!page.value) return;
        page.value.width = canvas.width;
        page.value.height = canvas.height;
        page.value.getContext('2d').drawImage(canvas, 0, 0);
    } catch {
        drawing.value = false;
        problem.value = true;
    }
}
if (mine && props.letter.can.open) show();
</script>

<template>
    <UiPeek title="Letter" wide @close="$emit('close')">
        <div class="peek-part first">
            <div class="record-head"><div><h2>{{ letter.name }}</h2><p><UiState :tone="LETTER_TONES[letter.status]">{{ LETTER_STATUS[letter.status].label }}</UiState></p></div></div>
            <div v-if="letter.can.open || letter.can.cancel" class="peek-actions">
                <Button v-if="letter.can.open" label="Open" severity="secondary" :aria-label="`Open ${letter.name} ${letter.number}`" @click="$emit('open')" />
                <Button v-if="letter.can.cancel" :label="letter.status === 'issued' ? 'Withdraw' : 'Cancel request'" severity="secondary" :aria-label="`${letter.status === 'issued' ? 'Withdraw' : 'Cancel'} ${letter.name}`" @click="$emit('cancel')" />
            </div>
        </div>
        <section class="peek-part"><UiFacts :items="facts" /></section>
        <section v-if="letter.can.open" class="peek-part">
            <Button v-if="!asked" label="Show the first page" icon="pi pi-file" severity="secondary" @click="show" />
            <Skeleton v-else-if="drawing" class="sheet" />
            <UiEmpty v-else-if="problem" icon="pi pi-file">The page could not be shown here. Open the letter to read it.</UiEmpty>
            <button v-else type="button" class="sheet" :aria-label="`Open ${letter.name} on the whole screen`" @click="$emit('open')"><canvas ref="page" /></button>
        </section>
    </UiPeek>
</template>

<style scoped>
.record-head { margin-bottom: 14px; }

.sheet {
    display: block;
    width: 100%;
    padding: 0;
    overflow: hidden;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: none;
    cursor: zoom-in;
}

.sheet.p-skeleton.p-component {
    height: auto !important;
    aspect-ratio: 210 / 297;
}

.sheet canvas {
    display: block;
    width: 100%;
}
</style>
