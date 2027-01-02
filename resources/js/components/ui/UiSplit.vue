<script setup>
/**
 * A list, and beside it the record that is open (`#peek`, a UiPeek). The list keeps its place and its
 * scrolling while records are opened one after the other. Under 1080px the record covers the screen.
 */
</script>

<template>
    <div class="split">
        <div class="split-main"><slot /></div>
        <slot name="peek" />
    </div>
</template>
