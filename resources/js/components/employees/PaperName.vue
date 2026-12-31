<script setup>
/** A document as it is named in a list: what kind of file it is, its name, and how large it is. */
import { isPicture } from '@/lib/documents';
import { sizeLabel } from '@/lib/files';

defineProps({ item: { type: Object, required: true } });
</script>

<template>
    <i :class="isPicture(item.extension) ? 'pi pi-image' : 'pi pi-file'" aria-hidden="true" />
    <span class="named"><strong>{{ item.name }}</strong><small>{{ item.extension.toUpperCase() }}, {{ sizeLabel(item.size) }}</small></span>
</template>

<style scoped>
.pi { flex: none; color: var(--muted); }
.named { display: grid; min-width: 0; }
strong { font-weight: 500; overflow-wrap: anywhere; }
small { color: var(--muted); font-size: var(--type-sm); }
</style>
