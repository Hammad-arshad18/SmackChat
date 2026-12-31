<script setup>
/**
 * The dark side of the pages people see before they are signed in: the name, one sentence, and a
 * day on the dial. When the page opens the day is played once, from midnight to now. That is the
 * only thing here that moves by itself, apart from the light behind it.
 */
import { animate } from 'motion-v';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import BrandMark from '@/components/BrandMark.vue';
import DayLog from '@/components/auth/DayLog.vue';
import BlurText from '@/components/bits/BlurText/BlurText.vue';
import SoftAurora from '@/components/bits/SoftAurora/SoftAurora.vue';
import DayDial from '@/components/ui/DayDial.vue';
import { SAMPLE_DAY, minutesOf } from '@/lib/dayDial';
import { CURVE } from '@/lib/motion';
import { useUiStore } from '@/stores/ui';

defineProps({
    title: { type: String, default: 'Conversations that know when the workday starts.' },
});

const ui = useUiStore();
const hand = ref(ui.still ? minutesOf(new Date()) : 0);
let playing = null;
let ticking = null;
let giveUp = null;

function toNow() {
    playing?.stop();
    playing = null;
    hand.value = minutesOf(new Date());
}

onMounted(() => {
    if (!ui.still) {
        playing = animate(0, minutesOf(new Date()), {
            duration: 1.9,
            delay: 0.45,
            ease: CURVE.inOut,
            onUpdate: (value) => { hand.value = value; },
            onComplete: () => { playing = null; },
        });

        // A browser that draws few frames (a tab in the background, a slow machine) must not
        // leave the dial at midnight.
        giveUp = window.setTimeout(toNow, 3200);
    }

    // The clock of the page, not a request: it only moves the hand.
    ticking = window.setInterval(() => {
        if (!playing) toNow();
    }, 20000);
});

onBeforeUnmount(() => {
    playing?.stop();
    window.clearInterval(ticking);
    window.clearTimeout(giveUp);
});
</script>

<template>
    <section class="stage">
        <SoftAurora
            v-if="!ui.still"
            class-name="stage-light"
            color1="#0e9f86"
            color2="#d7f171"
            :speed="0.35"
            :brightness="0.75"
            :band-height="0.42"
            :click-pulse="false"
        />

        <header class="stage-brand">
            <RouterLink to="/" class="stage-home">
                <BrandMark size="lg" />
                <span class="brand-word">smack<span class="brand-dot">.</span></span>
            </RouterLink>
        </header>

        <div class="stage-copy">
            <div class="stage-title" role="heading" aria-level="1">
                <template v-if="ui.still">{{ title }}</template>
                <BlurText
                    v-else
                    :text="title"
                    trigger="load"
                    direction="bottom"
                    :delay="55"
                    :blur="8"
                    :distance="16"
                    :step-duration="0.4"
                />
            </div>
            <p>
                Channels, direct messages, a floor clock, and attendance that files itself.
                SmackChat keeps the work and the hours in the same room.
            </p>
        </div>

        <div class="stage-day">
            <DayDial :now="hand" :day="SAMPLE_DAY" label="An example day on a clock of 24 hours" />
            <DayLog :now="hand" :day="SAMPLE_DAY" />
        </div>

        <footer class="stage-facts">
            <span><i class="pi pi-lock" aria-hidden="true" /> Messages are end to end encrypted</span>
            <span><i class="pi pi-clock" aria-hidden="true" /> History for 90 days, or forever</span>
        </footer>
    </section>
</template>

<style scoped>
.stage {
    position: relative;
    isolation: isolate;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    gap: var(--gap-6);
    padding: clamp(var(--gap-5), 4vw, 56px);
    background:
        radial-gradient(80% 60% at 85% 0%, rgba(14, 159, 134, 0.3), transparent 60%),
        radial-gradient(60% 50% at 0% 100%, rgba(215, 241, 113, 0.1), transparent 60%),
        #06100e;
    color: #eef4f1;
}

/* The light is behind everything and fades out towards the words. */
.stage :deep(.stage-light) {
    position: absolute;
    inset: 0;
    z-index: -1;
    opacity: 0.5;
    mask-image: linear-gradient(200deg, #000 10%, transparent 70%);
}

.stage-home {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    color: inherit;
    text-decoration: none;
}

.stage-copy {
    display: grid;
    gap: var(--gap-4);
    max-width: 620px;
    margin-top: auto;
}

.stage-title,
.stage-title :deep(.blur-text) {
    margin: 0;
    font-family: var(--font-display);
    font-size: clamp(2.1rem, 3.7vw, var(--type-3xl));
    font-weight: 650;
    line-height: 1.02;
    letter-spacing: -0.05em;
    color: #f6faf8;
    text-wrap: balance;
}

.stage-copy > p {
    max-width: 54ch;
    color: rgba(238, 244, 241, 0.66);
    font-size: 0.95rem;
    line-height: 1.6;
}

.stage-day {
    display: grid;
    grid-template-columns: clamp(200px, 22vw, 300px) minmax(0, 1fr);
    align-items: center;
    gap: clamp(var(--gap-5), 4vw, 56px);
    max-width: 720px;
}

.stage-facts {
    display: flex;
    flex-wrap: wrap;
    gap: var(--gap-2) var(--gap-5);
    margin-top: auto;
    color: rgba(238, 244, 241, 0.5);
    font-size: var(--type-xs);
}

.stage-facts span {
    display: inline-flex;
    align-items: center;
    gap: 6px;
}

@media (max-width: 1180px) {
    .stage {
        gap: var(--gap-5);
        padding: 32px 26px;
    }

    .stage-copy { margin-top: 0; }
    .stage-facts { display: none; }
}

/* On a phone the form matters more than the pitch. */
@media (max-width: 720px) {
    .stage {
        gap: var(--gap-4);
        padding: calc(18px + env(safe-area-inset-top)) 18px 22px;
    }

    .stage-title,
    .stage-title :deep(.blur-text) { font-size: 1.7rem; }

    .stage-copy > p,
    .stage-day { display: none; }
}
</style>
