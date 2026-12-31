<script setup>
import QrCode from '@/components/QrCode.vue';

/** A QR code to scan with a phone, and the words that go with it. */
defineProps({
    visible: { type: Boolean, default: false },
    value: { type: String, default: '' },
    title: { type: String, required: true },
    detail: { type: String, default: '' },
    /* The words under the code: the address, or whose invite it is. */
    caption: { type: String, default: '' },
});
defineEmits(['update:visible']);
</script>

<template>
    <Dialog :visible="visible" modal :style="{ width: '24rem' }" class="smack-dialog" @update:visible="$emit('update:visible', $event)">
        <template #header>
            <div class="dialog-title"><div><strong>{{ title }}</strong><small v-if="detail">{{ detail }}</small></div></div>
        </template>
        <div class="sheet">
            <QrCode v-if="value" :value="value" :label="title" />
            <strong v-if="caption">{{ caption }}</strong>
            <slot />
        </div>
    </Dialog>
</template>

<style scoped>
.sheet {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    justify-items: center;
    gap: 10px;
    text-align: center;
}

.sheet > strong {
    max-width: 100%;
    overflow-wrap: anywhere;
}
</style>
