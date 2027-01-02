<script setup>
/** The first requests that wait for this person's decision. The Approvals page has all of them. */
import { computed, ref } from 'vue';
import api from '@/api';
import ApprovalDialogs from '@/components/approvals/ApprovalDialogs.vue';
import UiPanel from '@/components/ui/UiPanel.vue';
import { approvalLine, isStep, kindOf } from '@/lib/approvals';
import { useRefresh } from '@/refresh';
import { useOfficeStore } from '@/stores/office';

const MOST = 4;
const office = useOfficeStore();
const items = ref([]);
const dialogs = ref(null);
const first = computed(() => items.value.filter((item) => !isStep(item)).slice(0, MOST).map((item) => ({ ...item, line: approvalLine(item) })).map((item) => ({ ...item, what: item.line.what.replaceAll(' · ', ', ') })));

async function load() {
    try {
        const { data } = await api.get(`/workspaces/${office.slug}/approvals`, { params: { show: 'waiting' } });
        items.value = data.items;

        return true;
    } catch {
        return false;
    }
}
useRefresh(['smack-leave', 'smack-payroll', 'smack-supplies', 'smack-hr'], load);

function again() {
    load();
    office.refreshMembers().catch(() => {});
}
</script>

<template>
    <UiPanel v-if="items.length" flush title="Waiting for your decision">
        <template #actions><RouterLink :to="`/w/${office.slug}/approvals`" class="text-link">{{ items.length > first.length ? `View all ${items.length}` : 'View all' }}</RouterLink></template>
        <div class="rows">
            <div v-for="item in first" :key="item.key" class="ask">
                <PersonAvatar v-if="item.line.person" :person="item.line.person" /><span v-else class="mark"><i :class="kindOf(item.kind).icon" aria-hidden="true" /></span>
                <div class="what">
                    <strong>{{ item.line.who }}</strong>
                    <p>{{ item.what }}<template v-if="item.line.figure">, {{ item.line.figure }}</template></p>
                    <p v-if="item.line.warning" class="over">{{ item.line.warning }}</p>
                </div>
                <Button :label="item.kind === 'payroll' ? 'Open' : 'Review'" severity="secondary" size="small" :aria-label="`Review ${kindOf(item.kind).label.toLowerCase()}: ${item.line.who}`" @click="dialogs.review(item)" />
            </div>
            <RouterLink v-if="!first.length" :to="`/w/${office.slug}/approvals`" class="row-link">{{ items.length }} approved {{ items.length === 1 ? 'request needs' : 'requests need' }} a next step from you</RouterLink>
        </div>
        <ApprovalDialogs ref="dialogs" @decided="again" />
    </UiPanel>
</template>

<style scoped>
.ask {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    padding: 12px 16px;
}

.what {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}

.ask p { color: var(--muted); }
.ask .over { color: var(--warn-ink); }
</style>
