<script setup>
/**
 * A person: their photo, or the first letters of their name on one of six quiet grounds. Which ground
 * comes from who they are (lib/faces.js), so someone looks the same everywhere, and it fits both themes.
 */
import { computed } from 'vue';
import { faceTint, initials } from '@/lib/faces';

const props = defineProps({
    person: { type: Object, default: null },
    name: { type: String, default: '' },
    image: { type: String, default: '' },
    size: { type: String, default: undefined },
});

const who = computed(() => props.person?.name || props.name);
const picture = computed(() => props.person?.avatar_url || props.image || '');
const tint = computed(() => faceTint(props.person?.id ?? props.person?.user_id ?? who.value));
</script>

<template>
    <Avatar
        :image="picture || undefined"
        :label="picture ? undefined : initials(who)"
        shape="circle"
        :size="size"
        :pt="picture ? { image: { loading: 'lazy', decoding: 'async' } } : undefined"
        :style="picture ? undefined : { background: `var(--face-${tint})`, color: `var(--face-${tint}-ink)` }"
        :aria-label="who || 'Profile photo'"
    />
</template>
