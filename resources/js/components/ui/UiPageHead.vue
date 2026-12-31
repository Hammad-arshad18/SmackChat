<script setup>
/**
 * The head of a page: a line that says where and when, the title, a sentence about it, and to the
 * right what can be done there. The top bar already names the page, so the title can say more.
 */
defineProps({
    // Or the `title` slot, for a title with more in it than words.
    title: { type: String, default: '' },
    lead: { type: String, default: '' },
});
</script>

<template>
    <header class="page-head">
        <div>
            <p v-if="$slots.meta" class="eyebrow"><slot name="meta" /></p>
            <h1 class="display-title"><slot name="title">{{ title }}</slot></h1>
            <p v-if="lead || $slots.lead" class="lede"><slot name="lead">{{ lead }}</slot></p>
        </div>
        <div v-if="$slots.default" class="page-tools"><slot /></div>
    </header>
</template>
