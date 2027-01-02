<script setup>
/**
 * The sidebar of a workspace, and the drawer of a narrow screen. Its parts are in components/frame:
 * the company, the pages, the conversations, and who is signed in. Everything between the search and
 * the person scrolls together (`.nav-scroll`), so that a low screen still reaches all of it.
 */
import { provide, ref, useId } from 'vue';
import MenuOrder from '@/components/MenuOrder.vue';
import UnsentMessages from '@/components/UnsentMessages.vue';
import NavAccount from '@/components/frame/NavAccount.vue';
import NavConversations from '@/components/frame/NavConversations.vue';
import NavPages from '@/components/frame/NavPages.vue';
import WorkspaceSwitch from '@/components/frame/WorkspaceSwitch.vue';
import { useNavPages } from '@/navPages';

const emit = defineEmits(['channel', 'dm', 'workspaces', 'command', 'shortcuts']);
const { links } = useNavPages();
const arranging = ref(false);
// The tile under the open page glides within this sidebar, never over to the one in the drawer.
provide('navTile', `nav-${useId()}`);
</script>

<template>
    <div class="nav-panel">
        <WorkspaceSwitch @open="emit('workspaces')" />
        <button type="button" class="nav-search" @click="emit('command')"><i class="pi pi-search" aria-hidden="true" /><span>Search</span><kbd>⌘K</kbd></button>

        <div class="nav-scroll">
            <NavPages />
            <NavConversations @channel="emit('channel')" @dm="emit('dm')" />
            <NavPages workplace @arrange="arranging = true" />
        </div>

        <UnsentMessages />
        <NavAccount @arrange="arranging = true" @shortcuts="emit('shortcuts')" />
        <MenuOrder v-model:visible="arranging" :links="links" />
    </div>
</template>

<style scoped>
.nav-panel {
    display: flex;
    flex-direction: column;
    height: 100%;
    min-height: 0;
    padding: 0 12px 12px;
}

.nav-search {
    display: flex;
    flex: none;
    align-items: center;
    gap: 6px;
    height: var(--control);
    margin-bottom: 6px;
    padding: 0 12px;
    border: 0;
    border-radius: var(--radius-sm);
    background: var(--glass);
    box-shadow: var(--sheet);
    color: var(--muted);
    text-align: left;
    cursor: pointer;
    transition: background var(--motion-fast) ease;
}

.nav-search:hover { background: var(--tile); color: var(--ink); }
.nav-search span { flex: 1; }
.nav-search .pi { font-size: 14px; }

/* A pixel around it, or the line of the open page is cut off. */
.nav-scroll {
    position: relative;
    flex: 1;
    min-height: 0;
    margin: 0 -12px;
    overflow: auto;
    padding: 4px 12px 12px;
    mask-image: linear-gradient(transparent, #000 10px calc(100% - 22px), transparent);
    scrollbar-width: thin;
    scrollbar-color: var(--line-strong) transparent;
}

@media (max-width: 1080px) {
    .nav-panel {
        padding-top: env(safe-area-inset-top);
        padding-bottom: calc(10px + env(safe-area-inset-bottom));
    }
}

@media (pointer: coarse) {
    .nav-search { height: 40px; }
}
</style>
