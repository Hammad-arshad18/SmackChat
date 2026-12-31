<script setup>
/**
 * The sidebar of a workspace, and the drawer of a narrow screen. Its parts are in components/frame:
 * the company, the pages, the conversations, and who is signed in. The pages scroll together with
 * the conversations (`.nav-scroll`): fixed above them, they left them no room on a low screen.
 */
import { Motion } from 'motion-v';
import { ref } from 'vue';
import BrandMark from '@/components/BrandMark.vue';
import ShiftWidget from '@/components/ShiftWidget.vue';
import UnsentMessages from '@/components/UnsentMessages.vue';
import NavAccount from '@/components/frame/NavAccount.vue';
import NavConversations from '@/components/frame/NavConversations.vue';
import NavMenu from '@/components/frame/NavMenu.vue';
import WorkspaceSwitch from '@/components/frame/WorkspaceSwitch.vue';
import { useOfficeStore } from '@/stores/office';

const emit = defineEmits(['channel', 'dm', 'workspaces', 'command']);
const office = useOfficeStore();
const arranging = ref(false);
</script>

<template>
    <div class="nav-panel">
        <div class="brand-row">
            <RouterLink :to="`/w/${office.slug}`" class="brand">
                <BrandMark />
                <span class="brand-word">smack<span class="brand-dot">.</span></span>
            </RouterLink>
            <button type="button" class="icon-btn ghost" aria-label="Search" @click="emit('command')">
                <i class="pi pi-search" aria-hidden="true" />
            </button>
        </div>

        <WorkspaceSwitch @open="emit('workspaces')" />

        <button type="button" class="cmd-trigger" @click="emit('command')">
            <i class="pi pi-search" aria-hidden="true" />
            <span>Search or jump to…</span>
            <kbd>⌘K</kbd>
        </button>

        <!-- `layout-scroll`, so that the mark of the open page knows how far the list was scrolled. -->
        <Motion as="div" class="nav-scroll" layout-scroll>
            <NavMenu v-model:arranging="arranging" />
            <NavConversations @channel="emit('channel')" @dm="emit('dm')" />
        </Motion>

        <UnsentMessages />
        <ShiftWidget class="nav-shift" />
        <NavAccount @arrange="arranging = true" @command="emit('command')" />
    </div>
</template>

<style scoped>
.nav-panel {
    height: 100%;
    min-height: 0;
    display: flex;
    flex-direction: column;
    padding: 14px 12px 10px;
    color: var(--sidebar-text);
}

.brand-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 2px 6px 12px;
}

.cmd-trigger {
    display: flex;
    align-items: center;
    gap: 9px;
    width: 100%;
    margin: 12px 0 8px;
    padding: 9px 11px;
    border-radius: 12px;
    border: 1px dashed rgba(255, 255, 255, 0.14);
    background: rgba(255, 255, 255, 0.03);
    color: var(--sidebar-muted);
    cursor: pointer;
    font-size: 0.8rem;
    transition: border-color 0.18s ease, color 0.18s ease, background 0.18s ease;
}

.cmd-trigger:hover {
    border-color: rgba(255, 255, 255, 0.26);
    background: rgba(255, 255, 255, 0.06);
    color: var(--sidebar-text);
}

.cmd-trigger span {
    flex: 1;
    text-align: left;
}

.nav-scroll {
    flex: 1;
    min-height: 0;
    overflow: auto;
    padding: 2px 2px 6px;
    scrollbar-width: thin;
    scrollbar-color: rgba(255, 255, 255, 0.16) transparent;
}

.nav-scroll::-webkit-scrollbar {
    width: 5px;
}

.nav-scroll::-webkit-scrollbar-thumb {
    background: rgba(255, 255, 255, 0.15);
    border-radius: 99px;
}

.nav-shift {
    margin: 8px 3px 4px;
}

/* The clock's buttons are outlined, and an outline of the page's colours is lost on the dark sidebar. */
.nav-panel :deep(.shift-compact .shift-actions .p-button.p-button-outlined),
.nav-panel :deep(.shift-compact .shift-actions .p-button.p-button-outlined :is(.p-button-label, .p-button-icon)) {
    color: #f7f4ec;
    border-color: rgba(255, 255, 255, 0.45);
    background: rgba(255, 255, 255, 0.08);
}

.nav-panel :deep(.shift-compact .shift-actions .p-button.p-button-outlined:not(:disabled):hover),
.nav-panel :deep(.shift-compact .shift-actions .p-button.p-button-outlined:not(:disabled):hover :is(.p-button-label, .p-button-icon)) {
    background: rgba(255, 255, 255, 0.14);
    border-color: rgba(255, 255, 255, 0.6);
    color: #fff;
}

/* The light theme gives text its own colours. The sidebar is dark in both. */
html:not(.app-dark) .nav-panel,
html:not(.app-dark) .nav-panel .brand {
    color: var(--sidebar-text);
}

html:not(.app-dark) .nav-panel :deep(.shift-actions .p-button.p-button-outlined),
html:not(.app-dark) .nav-panel :deep(.shift-actions .p-button.p-button-outlined :is(.p-button-label, .p-button-icon)) {
    color: #f7f4ec;
}

/* On a low screen the conversations need the room, and the line above it says the overtime too. */
@media (max-height: 820px) {
    .nav-shift:is(.shift-state-open, .shift-state-on_break) :deep(.shift-ot) {
        display: none;
    }
}

@media (max-width: 1080px) {
    .nav-panel {
        padding-top: calc(14px + env(safe-area-inset-top));
        padding-bottom: calc(10px + env(safe-area-inset-bottom));
    }
}
</style>
