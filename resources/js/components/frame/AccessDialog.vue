<script setup>
/** What the app asks this device for: alerts, and its position where a company needs it for punches. */
defineProps({
    // { key, icon, title, detail, state }
    items: { type: Array, required: true },
    location: { type: Boolean, default: false },
    busy: { type: Boolean, default: false },
});
defineEmits(['allow']);
const visible = defineModel('visible', { type: Boolean, default: false });

const LABELS = { granted: 'On', denied: 'Blocked', homescreen: 'Install first', unsupported: 'Unavailable' };
const TONES = { granted: 'success', denied: 'warn', homescreen: 'warn' };
</script>

<template>
    <Dialog v-model:visible="visible" modal :style="{ width: '28rem' }" class="smack-dialog">
        <template #header>
            <div class="dialog-title"><div><strong>Allow SmackChat access</strong><small>{{ location ? 'Location for attendance and alerts for new messages.' : 'Alerts for new messages.' }}</small></div></div>
        </template>
        <div class="access rows">
            <div v-for="item in items" :key="item.key">
                <i :class="item.icon" aria-hidden="true" />
                <span><strong>{{ item.title }}</strong><small>{{ item.detail }}</small></span>
                <Tag :value="LABELS[item.state] || 'Off'" :severity="TONES[item.state] || 'secondary'" />
            </div>
        </div>
        <div class="dialog-actions">
            <Button label="Not now" severity="secondary" type="button" :disabled="busy" @click="visible = false" />
            <Button label="Allow access" type="button" :loading="busy" @click="$emit('allow')" />
        </div>
    </Dialog>
</template>

<style scoped>
.access { margin-bottom: 16px; }

.access > div {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 12px 0;
}

.access > div > .pi { margin-top: 1px; color: var(--muted); }

.access span {
    display: grid;
    flex: 1;
    min-width: 0;
}

.access strong { font-weight: 500; }
.access small { color: var(--muted); line-height: 1.45; }
.access .p-tag { flex: none; }
</style>
