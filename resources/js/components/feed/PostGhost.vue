<script setup>
/** The place of a post while it loads. */
</script>

<template>
    <div class="ghost" aria-hidden="true">
        <Skeleton class="face" width="34px" height="34px" border-radius="50%" />
        <div><Skeleton width="34%" height="13px" /><Skeleton width="92%" height="13px" /><Skeleton width="70%" height="13px" /></div>
    </div>
</template>

<style scoped>
.ghost {
    display: flex;
    gap: 12px;
    padding: 16px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
}

.face.p-skeleton.p-component { flex: none; }

.ghost > div {
    display: grid;
    flex: 1;
    gap: 9px;
    padding-top: 4px;
}
</style>
