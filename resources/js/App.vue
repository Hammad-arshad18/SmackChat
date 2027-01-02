<script setup>
import { Toaster } from 'dynaura/vue';
import { MotionConfig } from 'motion-v';
import CallDock from '@/components/CallDock.vue';
import MediaPreview from '@/components/MediaPreview.vue';
import { useUiStore } from '@/stores/ui';
import { toastTheme } from '@/toast';

const ui = useUiStore();
</script>

<template>
    <MotionConfig :reduced-motion="ui.motionMode">
        <RouterView />
    </MotionConfig>
    <MediaPreview />
    <CallDock />
    <Toaster position="top" :offset="16" :theme="toastTheme" queue :max-queue="3" :haptics="false" :timer="false" />
    <ConfirmDialog />
</template>
