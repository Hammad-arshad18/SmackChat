<script setup>
/** Signing in, in the V2 look: the day on the left, the form on the right. Each half is a component. */
import AuthStage from '@/components/auth/AuthStage.vue';
import SignInCard from '@/components/auth/SignInCard.vue';
import UiReveal from '@/components/ui/UiReveal.vue';
</script>

<template>
    <div class="signin">
        <AuthStage />
        <main class="signin-side">
            <UiReveal class="signin-arrive" :delay="0.15" :distance="10">
                <SignInCard />
            </UiReveal>
        </main>
    </div>
</template>

<style scoped>
.signin {
    display: grid;
    grid-template-columns: minmax(0, 1.2fr) minmax(min(100%, 440px), 0.8fr);
    min-height: 100dvh;
    background: var(--canvas);
    overflow-x: clip;
}

.signin-side {
    display: grid;
    place-items: center;
    padding: clamp(20px, 4vw, 48px);
}

.signin-arrive {
    display: grid;
    justify-items: center;
    width: 100%;
}

@media (max-width: 1180px) {
    .signin { grid-template-columns: minmax(0, 1fr); }
    .signin-side { align-content: start; padding: 26px; }
}

@media (max-width: 720px) {
    .signin-side { padding: 18px 12px 32px; }
}
</style>
