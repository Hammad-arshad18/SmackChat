<script setup>
/**
 * A message that was written somewhere else: what whoever passed it on says, and under it the
 * original with its writer, its place and its time. `forward` comes from `forwardOf`. The link to
 * the original is there for people who can open that conversation.
 */
import { computed } from 'vue';
import MessageAttachments from '@/components/MessageAttachments.vue';
import MessageBody from '@/components/MessageBody.vue';
import { originalOf, placeOf } from '@/lib/forward';
import { useOfficeStore } from '@/stores/office';
import { formatClock, formatDay, isToday } from '@/time';

const props = defineProps({
    forward: { type: Object, required: true },
    attachments: { type: Array, default: () => [] },
    /** In the dialog, before it is sent: nothing in it can be pressed. */
    preview: { type: Boolean, default: false },
});
const office = useOfficeStore();

// Someone who is still here is shown with their photo.
const writer = computed(() => office.members.find((person) => person.id === props.forward.user.id) || props.forward.user);
const place = computed(() => placeOf(props.forward, office.channels));
const original = computed(() => (props.preview ? null : originalOf(props.forward, office.channels)));
const when = computed(() => {
    const { at } = props.forward;
    if (!at) return '';

    return isToday(at) ? `today at ${formatClock(at)}` : `${formatDay(at)} at ${formatClock(at)}`;
});
const files = computed(() => (props.attachments.length === 1 ? '1 file' : `${props.attachments.length} files`));
</script>

<template>
    <MessageBody v-if="forward.note && !preview" :node="forward.note" />
    <figure class="forward" :class="{ spaced: forward.note && !preview }">
        <figcaption>
            <PersonAvatar :person="writer" />
            <span><strong>{{ forward.user.name }}</strong> in {{ place }}</span>
        </figcaption>
        <div v-if="forward.body" class="forward-body"><MessageBody :node="forward.body" /></div>
        <p v-if="preview && attachments.length" class="forward-files"><i class="pi pi-paperclip" aria-hidden="true" />{{ files }}</p>
        <MessageAttachments v-else-if="attachments.length" :items="attachments" />
        <p v-if="when || original" class="forward-foot">
            <time v-if="when" :datetime="forward.at">{{ when }}</time>
            <router-link v-if="original" :to="{ path: `/w/${office.slug}/c/${original.slug}`, query: original.query }">View original</router-link>
        </p>
    </figure>
</template>

<style scoped>
.forward {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 6px;
    max-width: 560px;
    margin: 4px 0 2px;
    padding: 11px 14px 10px;
    border-radius: var(--radius-md);
    background: var(--surface-2);
}

.forward.spaced { margin-top: 8px; }

figcaption {
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 0;
    color: var(--muted);
    font-size: var(--type-sm);
    line-height: 1.4;
}

figcaption :deep(.p-avatar) {
    flex: none;
    width: 22px;
    height: 22px;
    font-size: 10px;
}

figcaption strong {
    color: var(--ink);
    font-size: var(--type-base);
    font-weight: 600;
}

.forward-body { overflow-wrap: anywhere; }
.forward-body :deep(p + p) { margin-top: 6px; }

.forward-body :deep(:is(ul, ol)) {
    margin: 4px 0;
    padding-left: 20px;
}

.forward-body :deep(blockquote) {
    margin: 6px 0;
    padding-left: 10px;
    border-left: 2px solid var(--line-strong);
    color: var(--muted-strong);
}

.forward-body :deep(pre) {
    margin: 6px 0;
    padding: 10px 12px;
    overflow: auto;
    border: 1px solid var(--line);
    border-radius: var(--radius-sm);
    background: var(--surface);
    font-family: var(--mono);
    font-size: var(--type-sm);
    line-height: 1.55;
}

.forward-files {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--muted-strong);
    font-size: var(--type-sm);
}

.forward-foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 2px 10px;
    color: var(--muted);
    font-size: var(--type-sm);
}

.forward-foot a { font-weight: 500; }

@media (pointer: coarse) {
    .forward-foot a { padding: 8px 0; }
}
</style>
