<script setup>
/**
 * Where a message is forwarded to: channels and colleagues, several at once, with a few words of
 * one's own. It stays open with whatever did not get through.
 */
import { computed, nextTick, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import ForwardCard from '@/components/chat/ForwardCard.vue';
import UiNotice from '@/components/ui/UiNotice.vue';
import UiSearch from '@/components/ui/UiSearch.vue';
import { forwardMessage } from '@/forward';
import { forwardOf, forwardTargets, makeForward, MAX_TARGETS, NOTE_LENGTH } from '@/lib/forward';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

const props = defineProps({
    message: { type: Object, default: null },
    /** Where it was written. */
    channel: { type: Object, default: null },
});
const emit = defineEmits(['sent']);
const visible = defineModel('visible', { type: Boolean, default: false });

const auth = useAuthStore();
const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const search = ref('');
const chosen = ref([]);
const note = ref('');
const busy = ref(false);
const failed = ref([]);
const field = ref(null);
const problem = ref(null);

const ICONS = { public: 'pi pi-hashtag', private: 'pi pi-lock', attendance: 'pi pi-clock' };
const KINDS = { public: 'Everyone in the company can read it', private: 'Private channel', attendance: 'The attendance ledger' };
const about = (target) => (target.person ? target.person.title || target.person.email : KINDS[target.type]);

const targets = computed(() => (visible.value ? forwardTargets(office.channels, office.members, auth.user.id) : []));
const found = computed(() => {
    const needle = search.value.trim().replace(/^[#@]/, '').toLowerCase();

    return needle ? targets.value.filter((target) => `${target.label} ${target.person?.title || ''} ${target.person?.email || ''}`.toLowerCase().includes(needle)) : targets.value;
});
const picked = computed(() => chosen.value.map((key) => targets.value.find((target) => target.key === key)).filter(Boolean));
const full = computed(() => picked.value.length >= MAX_TARGETS);
const shown = computed(() => (props.message && props.channel ? forwardOf(makeForward({ message: props.message, channel: props.channel })) : null));
/** Forwarding is how words leave a closed conversation, so it is said before. */
const closed = computed(() => ({ dm: 'This was written in a direct message.', private: 'This was written in a private channel.' })[props.channel?.type] || '');

watch(visible, (open) => {
    if (!open) return;
    search.value = '';
    chosen.value = [];
    note.value = '';
    failed.value = [];
});

/** Not on a touch screen: the keyboard would cover the list. */
function focusSearch() {
    if (!window.matchMedia('(hover: none)').matches) field.value?.$el.querySelector('input')?.focus();
}

function toggle(target) {
    if (chosen.value.includes(target.key)) chosen.value = chosen.value.filter((key) => key !== target.key);
    else if (!full.value) chosen.value = [...chosen.value, target.key];
}

/** Enter takes the first one that was found, so a name can be typed and the next one after it. */
function takeFirst() {
    const first = found.value.find((target) => !chosen.value.includes(target.key));
    if (!search.value.trim() || !first) return;
    toggle(first);
    search.value = '';
}

const named = (channel) => (channel.type === 'dm' ? channel.label : `#${channel.label}`);

async function send() {
    if (!picked.value.length || busy.value) return;
    busy.value = true;
    failed.value = [];

    try {
        const result = await forwardMessage(office, { message: props.message, channel: props.channel, note: note.value, targets: picked.value });
        if (result.sent.length) {
            const [first] = result.sent;
            const only = result.sent.length === 1;
            const go = () => router.push(`/w/${office.slug}/c/${first.slug}`);
            toast.add({
                severity: 'success',
                summary: 'Message forwarded',
                detail: only ? `To ${named(first)}` : `To ${result.sent.length} conversations`,
                life: 4000,
                button: only && first.id !== props.channel.id ? { title: 'Open', onClick: go } : undefined,
            });
            emit('sent', result.sent.map((channel) => channel.id));
        }
        if (!result.failed.length) {
            visible.value = false;
            return;
        }
        // Only what did not get through stays chosen, or the others would get it twice.
        failed.value = result.failed.map(({ target, reason }) => ({ key: target.key, label: target.label, reason }));
        chosen.value = result.failed.map(({ target }) => target.key).filter((key) => targets.value.some((target) => target.key === key));
    } catch (error) {
        failed.value = [{ key: 'all', label: '', reason: error?.message || 'Check your connection, then try again.' }];
    } finally {
        busy.value = false;
    }
    await nextTick();
    problem.value?.scrollIntoView({ block: 'nearest' });
}
</script>

<template>
    <Dialog v-model:visible="visible" modal :closable="!busy" :close-on-escape="!busy" :style="{ width: '34rem' }" class="smack-dialog" @show="focusSearch">
        <template #header>
            <div class="dialog-title"><div><strong>Forward message</strong><small>Each conversation gets a copy of its own</small></div></div>
        </template>
        <form class="form-stack" @submit.prevent="send">
            <div class="field">
                <span id="forward-to" class="form-label">To</span>
                <ul v-if="picked.length" class="chosen" aria-label="Chosen">
                    <li v-for="target in picked" :key="target.key">
                        <button type="button" :aria-label="`Remove ${target.label}`" @click="toggle(target)">
                            <i v-if="!target.person" :class="ICONS[target.type]" aria-hidden="true" />{{ target.label }}<i class="pi pi-times" aria-hidden="true" />
                        </button>
                    </li>
                </ul>
                <UiSearch ref="field" v-model="search" placeholder="Find a channel or a person" @keydown.enter.prevent="takeFirst" />
                <ul class="targets" aria-labelledby="forward-to">
                    <li v-for="target in found" :key="target.key">
                        <label :class="{ off: full && !chosen.includes(target.key) }">
                            <span v-if="target.person" class="presence-avatar" :class="{ online: target.person.online }"><PersonAvatar :person="target.person" /></span>
                            <span v-else class="room"><i :class="ICONS[target.type]" aria-hidden="true" /></span>
                            <span class="two-lines"><strong>{{ target.label }}</strong><small>{{ about(target) }}</small></span>
                            <Checkbox :model-value="chosen.includes(target.key)" binary :disabled="full && !chosen.includes(target.key)" @update:model-value="toggle(target)" />
                        </label>
                    </li>
                    <li v-if="!found.length" class="none">No channel or person matches “{{ search.trim() }}”.</li>
                </ul>
                <small v-if="full">{{ MAX_TARGETS }} conversations is the most for one forward.</small>
            </div>

            <div class="field">
                <label for="forward-note">Add a message</label>
                <Textarea id="forward-note" v-model="note" rows="1" :maxlength="NOTE_LENGTH" auto-resize fluid placeholder="Optional" />
            </div>

            <div v-if="shown" class="shown" tabindex="0" role="group" aria-label="What is forwarded"><ForwardCard :forward="shown" :attachments="message.attachments || []" preview /></div>
            <UiNotice v-if="closed" tone="warn">{{ closed }} Whoever gets the forward can read it.</UiNotice>

            <div v-if="failed.length" ref="problem">
                <Message severity="error" :closable="false" role="alert">
                    <p v-for="item in failed" :key="item.key">{{ item.label ? `Not forwarded to ${item.label}. ` : '' }}{{ item.reason }}</p>
                </Message>
            </div>
        </form>
        <!-- Always on the screen, however long the rest is. -->
        <template #footer>
            <Button label="Cancel" severity="secondary" :disabled="busy" @click="visible = false" />
            <Button :label="picked.length > 1 ? `Forward to ${picked.length}` : 'Forward'" :disabled="!picked.length" :loading="busy" @click="send" />
        </template>
    </Dialog>
</template>

<style scoped>
.chosen {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.chosen li { min-width: 0; }

.chosen button {
    display: flex;
    align-items: center;
    gap: 5px;
    max-width: 100%;
    min-height: 28px;
    padding: 0 9px;
    border: 0;
    border-radius: var(--radius-xs);
    background: var(--primary-soft);
    color: var(--ink);
    font: inherit;
    font-weight: 500;
    cursor: pointer;
}

.chosen .pi {
    color: var(--muted);
    font-size: 13px;
}

.targets {
    position: relative;
    height: 212px;
    margin: 0;
    padding: 4px;
    overflow-y: auto;
    border-radius: var(--radius-sm);
    background: var(--surface-2);
    list-style: none;
}

.targets label {
    display: flex;
    align-items: center;
    gap: 10px;
    min-height: 44px;
    padding: 4px 10px;
    border-radius: var(--radius-xs);
    color: var(--ink);
    font-weight: 400;
    cursor: pointer;
}

.targets label:hover { background: var(--hover-strong); }
.targets label.off { opacity: 0.55; cursor: default; }

.targets :deep(.p-avatar),
.room {
    width: 30px;
    height: 30px;
    font-size: var(--type-sm);
}

.room {
    display: grid;
    flex: none;
    place-items: center;
    border-radius: var(--radius-sm);
    background: var(--surface-3);
    color: var(--muted-strong);
}

.none {
    padding: 14px 10px;
    color: var(--muted);
}

.shown {
    position: relative;
    max-height: 172px;
    overflow-y: auto;
    border-radius: var(--radius-md);
}

.shown :deep(.forward) { max-width: none; margin: 0; }

@media (pointer: coarse) {
    .chosen button { min-height: 36px; }
}

@media (max-height: 860px) {
    .targets { height: 168px; }
    .shown { max-height: 120px; }
}
</style>
