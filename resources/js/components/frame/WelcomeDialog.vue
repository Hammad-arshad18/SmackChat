<script setup>
/** What everyone sees once when they first open this version: where things are, and the way to the guide. */
import BrandMark from '@/components/BrandMark.vue';
import UiLight from '@/components/ui/UiLight.vue';

defineProps({ name: { type: String, default: '' } });
defineEmits(['guide', 'theme']);
const visible = defineModel('visible', { type: Boolean, default: false });

const POINTS = [
    { icon: 'pi pi-bars', title: 'Your pages are in the sidebar', text: 'Attendance, Leave, People and the rest are under Workplace, below your conversations. On a phone, it opens at the top left.' },
    { icon: 'pi pi-stopwatch', title: 'Your shift is on every page', text: 'It is at the top right, and Today has all of it.' },
    { icon: 'pi pi-comment', title: 'Messages have room', text: 'Point at a message, or tap it on a phone, to react, reply or edit.' },
];
</script>

<template>
    <Dialog v-model:visible="visible" modal :show-header="false" :style="{ width: '33rem' }" class="welcome-dialog" aria-labelledby="welcome-title">
        <div class="lit">
            <UiLight :scale="0.7" />
            <div class="words">
                <BrandMark size="md" alt="" />
                <h2 id="welcome-title">Welcome to SmackChat V2{{ name ? `, ${name}` : '' }}</h2>
                <p>A new look for the same workspace. Your messages, hours, leave and files are all here.</p>
            </div>
        </div>
        <ul>
            <li v-for="point in POINTS" :key="point.title">
                <i :class="point.icon" aria-hidden="true" />
                <div><strong>{{ point.title }}</strong><p>{{ point.text }}</p></div>
            </li>
            <li>
                <i class="pi pi-palette" aria-hidden="true" />
                <div><strong>Choose your own colour</strong><p>Light or dark, in seven colours or one of your own. <button type="button" class="text-link" @click="$emit('theme')">Choose now</button></p></div>
            </li>
        </ul>
        <div class="dialog-actions">
            <Button label="See what changed" severity="secondary" type="button" @click="$emit('guide')" />
            <Button label="Start" type="button" autofocus @click="visible = false" />
        </div>
    </Dialog>
</template>

<style scoped>
.lit {
    position: relative;
    isolation: isolate;
    margin: -4px -24px 0;
    overflow: hidden;
    background: var(--pine);
    color: var(--pine-ink);
}

/* The light stays under the words, or they could not be read where it is brightest. */
.words {
    position: relative;
    padding: 28px 24px 24px;
    background: linear-gradient(to top, color-mix(in srgb, var(--pine) 78%, transparent), transparent);
}

h2 {
    margin-top: 16px;
    color: inherit;
    font-size: var(--type-2xl);
    font-weight: 600;
    line-height: 1.25;
    letter-spacing: -0.02em;
    overflow-wrap: anywhere;
}

.words p {
    max-width: 46ch;
    margin-top: 6px;
    color: var(--pine-muted);
    font-size: var(--type-md);
    line-height: 1.5;
}

ul {
    display: grid;
    gap: 16px;
    margin: 22px 0;
    padding: 0;
    list-style: none;
}

li {
    display: flex;
    gap: 14px;
}

li > .pi {
    flex: none;
    margin-top: 2px;
    color: var(--primary);
    font-size: 16px;
}

li strong {
    color: var(--ink);
    font-weight: 550;
}

li p {
    margin-top: 1px;
    color: var(--muted);
    line-height: 1.5;
}
</style>
