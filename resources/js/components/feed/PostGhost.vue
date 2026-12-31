<script setup>
/** The place of a post while it loads. */
</script>

<template>
    <div class="ghost" aria-hidden="true">
        <Skeleton class="face" width="40px" height="40px" border-radius="36%" />
        <div><Skeleton width="34%" height="13px" /><Skeleton width="92%" height="13px" /><Skeleton width="70%" height="13px" /></div>
    </div>
</template>

<style scoped>
.ghost {
    display: flex;
    gap: 12px;
    padding: 20px;
    border-radius: var(--radius-lg);
    background: var(--canvas);
    box-shadow: var(--sheet);
}

.face.p-skeleton.p-component { flex: none; }

.ghost > div {
    display: grid;
    flex: 1;
    gap: 9px;
    padding-top: 4px;
}
</style>
