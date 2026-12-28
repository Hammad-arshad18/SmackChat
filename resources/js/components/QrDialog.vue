<script setup>
import QrCode from '@/components/QrCode.vue';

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
            <div class="dialog-title">
                <span class="dialog-icon"><i class="pi pi-qrcode" /></span>
                <div><strong>{{ title }}</strong><small>{{ detail }}</small></div>
            </div>
        </template>
        <div class="qr-sheet">
            <QrCode v-if="value" :value="value" :label="title" />
            <strong v-if="caption">{{ caption }}</strong>
            <slot />
        </div>
    </Dialog>
</template>
