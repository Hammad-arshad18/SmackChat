<script setup>
/**
 * What happened, one under the other with a line through it: `[{ id, title, text?, sub? }]`. `text` is
 * what someone wrote about it, `sub` who and when, `done` and `open` are for steps. `sub` is also a slot, for a line with a link in it.
 */
defineProps({ items: { type: Array, required: true } });
</script>

<template>
    <ol class="timeline">
        <li v-for="item in items" :key="item.id" :class="{ open: item.open, done: item.done }">
            <p class="what">{{ item.title }}</p>
            <p v-if="item.text" class="text">{{ item.text }}</p>
            <p class="sub"><slot name="sub" :item="item">{{ item.sub }}</slot></p>
        </li>
    </ol>
</template>

<style scoped>
.timeline {
    margin: 0;
    padding: 0;
    list-style: none;
}

li {
    position: relative;
    padding: 0 0 14px 20px;
    overflow-wrap: anywhere;
}

li:last-child { padding-bottom: 0; }

li::before {
    position: absolute;
    top: 6px;
    left: 0;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--faint);
    content: "";
}

li.done::before { background: var(--bar); }
/* Not done yet: a ring. */
li.open::before { background: var(--surface); box-shadow: inset 0 0 0 1.5px var(--faint); }

li:not(:last-child)::after {
    position: absolute;
    top: 17px;
    bottom: -2px;
    left: 3px;
    width: 1px;
    background: var(--line);
    content: "";
}

.what { font-weight: 500; }
.text { margin-top: 1px; white-space: pre-wrap; }

.sub {
    color: var(--muted);
    font-size: var(--type-sm);
}
</style>
