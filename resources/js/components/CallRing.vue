<script setup>
/**
 * Someone is calling. On a phone it is the whole screen, laid out like the phone's own; on a wider one a
 * card in the corner, so that the work under it stays in reach. CallDock.vue decides when it is there.
 */
defineProps({
    person: { type: Object, default: null },
    name: { type: String, required: true },
    // What kind of call it is, in the words the notification has.
    line: { type: String, required: true },
    icon: { type: String, required: true },
    label: { type: String, required: true },
    busy: { type: Boolean, default: false },
});
defineEmits(['accept', 'decline']);
</script>

<template>
    <div class="ring floats" role="alertdialog" :aria-label="label">
        <span class="face"><PersonAvatar :person="person" :name="name" size="xlarge" /></span>
        <div class="words">
            <h2>{{ name }}</h2>
            <p>{{ line }}</p>
        </div>
        <div class="answers">
            <button type="button" class="answer decline" aria-label="Decline" :disabled="busy" @click="$emit('decline')">
                <span><i class="pi pi-phone" /></span><em aria-hidden="true">Decline</em>
            </button>
            <button type="button" class="answer accept" aria-label="Accept" :disabled="busy" @click="$emit('accept')">
                <span><i :class="busy ? 'pi pi-spin pi-spinner' : icon" /></span><em aria-hidden="true">Accept</em>
            </button>
        </div>
    </div>
</template>

<style scoped>
.ring {
    position: fixed;
    top: 16px;
    right: 16px;
    z-index: 130;
    display: flex;
    align-items: center;
    gap: 12px;
    width: min(380px, calc(100vw - 32px));
    padding: 14px 16px;
    border: 1px solid var(--line);
    border-radius: var(--radius-md);
    background: var(--surface);
    box-shadow: var(--float-high);
    animation: ring-in var(--motion-base) var(--curve-out);
}

/* The one thing that moves while it rings: a calm ring around the face. */
.face {
    position: relative;
    display: grid;
    flex: none;
}

.face::after {
    position: absolute;
    inset: -3px;
    border: 2px solid var(--bar);
    border-radius: 50%;
    animation: ring-pulse 2s ease-in-out infinite;
    content: "";
}

.words {
    flex: 1;
    min-width: 0;
}

h2,
p {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

h2 { font-size: var(--type-lg); }
p { color: var(--muted); }

.answers {
    display: flex;
    flex: none;
    gap: 10px;
}

.answer {
    display: grid;
    justify-items: center;
    gap: 8px;
    padding: 0;
    border: 0;
    border-radius: 50%;
    background: none;
    color: var(--muted);
    cursor: pointer;
}

.answer:disabled {
    cursor: default;
    opacity: 0.6;
}

.answer > span {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border-radius: 50%;
    background: var(--primary);
    color: var(--on-primary);
    font-size: 18px;
    transition: background var(--motion-fast) ease;
}

.answer:not(:disabled):hover > span { background: var(--primary-strong); }

.answer.decline > span {
    background: var(--danger);
    color: var(--canvas);
}

.answer.decline:not(:disabled):hover > span { background: var(--danger-ink); }
/* The handset lies down on the button that hangs up. */
.decline .pi-phone { transform: rotate(135deg); }

/* The card has no room for words under the buttons. Each has its name for a screen reader. */
.answer em {
    display: none;
    font-style: normal;
}

@keyframes ring-in {
    from {
        opacity: 0;
        transform: translateY(-8px);
    }
}

@keyframes ring-pulse {
    50% { opacity: 0.2; }
}

@media (max-width: 640px) {
    .ring {
        inset: 0;
        display: grid;
        grid-template-rows: 1fr auto auto 1.4fr auto;
        justify-items: center;
        gap: 0;
        width: auto;
        padding: env(safe-area-inset-top) 28px calc(env(safe-area-inset-bottom) + 48px);
        border: 0;
        border-radius: 0;
        text-align: center;
    }

    .face { grid-row: 2; }
    .face::after { inset: -7px; }

    .face :deep(.p-avatar.p-component) {
        width: 112px;
        height: 112px;
        font-size: 36px;
    }

    .words {
        grid-row: 3;
        width: 100%;
        padding-top: 24px;
    }

    h2 { font-size: var(--type-3xl); }
    p { font-size: var(--type-lg); }

    .answers {
        grid-row: 5;
        justify-content: space-between;
        width: min(100%, 280px);
    }

    .answer > span {
        width: 68px;
        height: 68px;
        font-size: 26px;
    }

    .answer { border-radius: var(--radius-md); }
    .answer em { display: block; }
}
</style>
