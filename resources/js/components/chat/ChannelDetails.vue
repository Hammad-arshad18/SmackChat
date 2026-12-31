<script setup>
/** What a conversation is about, its files, who is in it, who can send, and how long it is kept. */
import { computed, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import api, { errorText } from '@/api';
import ChannelPosting from '@/components/ChannelPosting.vue';
import FileMark from '@/components/chat/FileMark.vue';
import { sizeLabel } from '@/lib/files';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';
import { formatDay } from '@/time';
import { useToast } from '@/toast';

const props = defineProps({
    channel: { type: Object, default: null },
    canPost: { type: Boolean, default: false },
    // Of the messages that are loaded, the newest first: { file, by, at }.
    files: { type: Array, default: () => [] },
});
const visible = defineModel('visible', { type: Boolean, default: false });

const office = useOfficeStore();
const router = useRouter();
const toast = useToast();
const ui = useUiStore();
// The page belongs to one workspace for as long as it lives.
const slug = office.slug;

const about = reactive({ topic: '', description: '' });
const posting = reactive({ posting: 'everyone', poster_ids: [] });
const memberIds = ref([]);
const saving = ref('');

const kind = computed(() => ({ attendance: 'Private attendance ledger', dm: 'Direct message', private: 'Private channel' })[props.channel?.type] || 'Public channel');
const canManageMembers = computed(() => props.channel?.type === 'private' || (props.channel?.type === 'attendance' && office.can('timesheets.manage')));
const canChoosePosters = computed(() => props.channel?.type === 'private' && office.can('chat.moderate'));
const savedMembers = computed(() => office.members.filter((person) => props.channel?.member_ids?.includes(person.id)));
const people = computed(() => {
    if (props.channel?.type === 'public') return office.members;

    return office.members.filter((person) => memberIds.value.includes(person.id));
});
const forever = computed(() => office.workspace.plan === 'archive');

// The channel list is fetched again and again; only a real change may replace what is being typed or chosen.
watch(() => JSON.stringify([props.channel?.id, props.channel?.topic, props.channel?.description]), () => {
    about.topic = props.channel?.topic || '';
    about.description = props.channel?.description || '';
}, { immediate: true });

watch(() => JSON.stringify([props.channel?.id, props.channel?.member_ids]), () => {
    memberIds.value = [...(props.channel?.member_ids || [])];
}, { immediate: true });

watch(() => JSON.stringify([props.channel?.id, props.channel?.posting, props.channel?.poster_ids]), () => {
    posting.posting = props.channel?.posting || 'everyone';
    posting.poster_ids = [...(props.channel?.poster_ids || [])];
}, { immediate: true });

/** Over the page, not over this drawer. */
function openFile(index) {
    visible.value = false;
    ui.openMediaPreview({ items: props.files.map((entry) => entry.file), index });
}

async function save(what, title, work) {
    saving.value = what;
    try {
        await work(`/workspaces/${slug}/channels/${props.channel.slug}`);
        toast.add({ severity: 'success', summary: title, life: 2200 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'That was not saved', detail: errorText(error), life: 3000 });
    } finally {
        saving.value = '';
    }
}

const saveAbout = () => save('about', 'Conversation updated', async (path) => {
    await api.patch(path, about);
    await office.refreshChannels();
});

const saveMembers = () => save('members', 'Members updated', async (path) => {
    const { data } = await api.put(`${path}/members`, { member_ids: memberIds.value });
    memberIds.value = data.member_ids;
    await Promise.all([office.refreshChannels(), office.refreshMembers()]);
});

const savePosting = () => save('posting', 'Who can send updated', async (path) => {
    await api.put(`${path}/posting`, posting);
    await office.refreshChannels();
});
</script>

<template>
    <Drawer v-model:visible="visible" position="right" class="details-drawer">
        <template #header>
            <div v-if="channel" class="dialog-title"><div><strong>{{ channel.label }}</strong><small>{{ kind }}</small></div></div>
        </template>

        <template v-if="channel">
            <section v-if="canPost" class="part">
                <div class="field">
                    <label for="detail-topic">Topic</label>
                    <InputText id="detail-topic" v-model="about.topic" fluid />
                </div>
                <div class="field">
                    <label for="detail-description">Description</label>
                    <Textarea id="detail-description" v-model="about.description" rows="3" auto-resize fluid />
                </div>
                <Button label="Save" severity="secondary" aria-label="Save topic and description" :loading="saving === 'about'" @click="saveAbout" />
            </section>

            <section v-else-if="channel.topic || channel.description" class="part">
                <h3>About</h3>
                <p v-if="channel.topic">{{ channel.topic }}</p>
                <p v-if="channel.description" class="muted">{{ channel.description }}</p>
            </section>

            <section v-if="files.length" class="part">
                <h3>Files</h3>
                <div class="rows edge">
                    <button v-for="(entry, index) in files" :key="entry.file.id || entry.file.ref" type="button" class="row-link" @click="openFile(index)">
                        <FileMark :file="entry.file" />
                        <span class="two-lines"><strong>{{ entry.file.name }}</strong><small>{{ sizeLabel(entry.file.size) }}, {{ entry.by }}, {{ formatDay(entry.at) }}</small></span>
                    </button>
                </div>
                <p class="fine">From the messages that are loaded. Scroll up in the conversation for older ones.</p>
            </section>

            <section class="part">
                <h3>{{ people.length }} {{ people.length === 1 ? 'person' : 'people' }}<span v-if="channel.type === 'public'">Everyone in the workspace</span></h3>
                <ul class="people">
                    <li v-for="person in people" :key="person.id">
                        <span class="presence-avatar" :class="{ online: person.online }"><PersonAvatar :person="person" /></span>
                        <span class="two-lines"><strong>{{ person.name }}</strong><small>{{ person.title || person.email }}</small></span>
                        <span v-if="person.role !== 'member'" class="role">{{ person.role }}</span>
                    </li>
                </ul>

                <template v-if="canManageMembers">
                    <div class="field">
                        <label id="detail-members">Who can read this conversation</label>
                        <MultiSelect v-model="memberIds" :options="office.members" option-label="name" option-value="id" display="chip" filter placeholder="Choose members" aria-labelledby="detail-members" fluid>
                            <template #option="slotProps">
                                <div class="select-person">
                                    <PersonAvatar :person="slotProps.option" />
                                    <span>{{ slotProps.option.name }}</span>
                                </div>
                            </template>
                        </MultiSelect>
                    </div>
                    <Button label="Update members" severity="secondary" :loading="saving === 'members'" @click="saveMembers" />
                </template>
            </section>

            <section v-if="canChoosePosters" class="part">
                <ChannelPosting v-model:posting="posting.posting" v-model:poster-ids="posting.poster_ids" :people="savedMembers" :disabled="saving === 'posting'" />
                <Button label="Save who can send" severity="secondary" :loading="saving === 'posting'" @click="savePosting" />
            </section>

            <section class="part">
                <h3>History</h3>
                <p>{{ forever ? 'Every message is kept.' : `Messages are deleted after ${office.workspace.retention_days} days.` }}<template v-if="!forever && office.manages"> The Archive plan keeps everything.</template></p>
                <Button v-if="office.isOwner && !forever" label="Keep history forever" severity="secondary" @click="router.push(`/w/${office.slug}/billing`)" />
            </section>
        </template>
    </Drawer>
</template>

<style scoped>
.part {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    justify-items: start;
    gap: 12px;
    padding: 16px 0;
    border-top: 1px solid var(--line);
}

.part:first-of-type {
    padding-top: 0;
    border-top: 0;
}

.part > :not(.p-button) { width: 100%; }

.part h3 {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
    font-size: var(--type-base);
}

.part h3 > span {
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 400;
}

/* Rows light up from edge to edge of the drawer. */
.part > .edge {
    width: calc(100% + 40px);
    margin: -4px -20px;
}

.edge > .row-link { padding: 8px 20px; }

.people {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 10px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.people li {
    display: flex;
    align-items: center;
    gap: 10px;
    min-width: 0;
}

.role {
    color: var(--muted);
    font-size: var(--type-sm);
    text-transform: capitalize;
}
</style>
