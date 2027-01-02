<script setup>
import { onMounted, ref, watch } from 'vue';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import ModuleSection from '@/components/settings/ModuleSection.vue';
import SettingRow from '@/components/settings/SettingRow.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import SettingsWait from '@/components/settings/SettingsWait.vue';
import { ASSISTANT } from '@/lib/assistant';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** The feed: on or off, who posts, and whether people comment and react. */
const office = useOfficeStore();
const toast = useToast();
const confirm = useConfirm();
const data = ref(null);
const failed = ref('');
const busy = ref('');
const url = () => `/workspaces/${office.slug}/feed/settings`;
const posting = [{ value: 'everyone', label: 'Everyone' }, { value: 'chosen', label: 'Chosen people' }];

async function load() {
    try {
        data.value = (await api.get(url())).data;
        failed.value = '';
    } catch (error) {
        if (!data.value) failed.value = errorText(error);
    }
}
onMounted(load);
// Someone else changed it: that comes with the people of the workspace, which this tab asks for anyway.
watch(() => JSON.stringify([office.workspace.feed?.enabled, office.workspace.feed?.comments, office.workspace.feed?.reactions, office.workspace.feed?.max_files]), () => {
    if (!busy.value && document.visibilityState === 'visible') load();
});

async function save(key, body, done) {
    busy.value = key;
    try {
        data.value = (await api.put(url(), body)).data;
        toast.add({ severity: 'success', summary: 'Feed', detail: done, life: 2600 });
        // The menu and the page follow what is saved.
        office.refreshMembers().catch(() => {});
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Feed', detail: errorText(error), life: 5000 });
        // A switch goes back to what is saved.
        data.value = { ...data.value };
    } finally {
        busy.value = '';
    }
}
function turnOff() {
    confirm.require({
        header: 'Turn the feed off?',
        message: 'The page is hidden for everyone, and nobody can post or comment. Nothing is deleted: turn it on again and it is all there.',
        rejectProps: { label: 'Keep it on', severity: 'secondary' },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept: () => save('enabled', { enabled: false }, 'The feed is off. Nothing was deleted.'),
    });
}
</script>

<template>
    <SettingsWait v-if="!data" :failed="failed" @retry="load" />
    <div v-else class="parts">
        <ModuleSection
            title="Feed"
            about="A place where people post words, pictures and documents for the whole company, and others react and comment."
            :on="data.enabled"
            :count="data.posts === 1 ? '1 post' : `${data.posts} posts`"
            turn-on="Turn on the feed"
            :busy="busy === 'enabled'"
            @on="save('enabled', { enabled: true }, 'The feed is on.')"
            @off="turnOff"
        >
            <SettingRow label="Who can post" label-id="feed-posting">
                <template #help>
                    <template v-if="data.posting === 'chosen'">Only {{ data.posters.join(', ') }}. Everyone still reads. <template v-if="office.isOwner">Give “Post on the feed” to more people on the <RouterLink class="text-link" :to="`/w/${office.slug}/members/access?by=permission`">Access page</RouterLink>.</template><template v-else>The owner gives it to more people on the Access page.</template></template>
                    <template v-else>Everyone in the company. Choose “Chosen people” for a feed of announcements.</template>
                </template>
                <UiSegment :model-value="data.posting" :options="posting" aria-labelledby="feed-posting" :disabled="busy === 'posting'" @update:model-value="(value) => save('posting', { posting: value }, value === 'chosen' ? 'Only chosen people post now.' : 'Everyone can post now.')" />
            </SettingRow>
            <SettingRow label="Comments" help="Off, nobody writes a new one. The ones that are there stay." for="feed-comments">
                <ToggleSwitch :model-value="data.comments" input-id="feed-comments" :disabled="busy === 'comments'" @update:model-value="(on) => save('comments', { comments: on }, on ? 'Comments are on.' : 'Comments are off.')" />
            </SettingRow>
            <SettingRow label="Reactions" help="An emoji on a post. Off, people can only take back the ones they gave." for="feed-reactions">
                <ToggleSwitch :model-value="data.reactions" input-id="feed-reactions" :disabled="busy === 'reactions'" @update:model-value="(on) => save('reactions', { reactions: on }, on ? 'Reactions are on.' : 'Reactions are off.')" />
            </SettingRow>
            <SettingRow label="Files in one post" :help="`Pictures and documents together, ${data.most_files} at most.`" for="feed-max-files">
                <InputNumber :model-value="data.max_files" input-id="feed-max-files" :min="1" :max="data.most_files" show-buttons :disabled="busy === 'max_files'" class="most" @update:model-value="(value) => value && value !== data.max_files && save('max_files', { max_files: value }, 'Saved.')" />
            </SettingRow>
        </ModuleSection>
        <SettingsSection title="Good to know">
            <ul class="facts-list">
                <li>Posts and comments are kept encrypted on the server, but unlike chat messages they are not end to end encrypted: the server can read them.</li>
                <li>People can ask AI to help write a post: {{ ASSISTANT }} when your company has it on, otherwise the AI on their own device. {{ ASSISTANT }} gets the text they are writing, without the names of colleagues.</li>
                <li>Pictures and documents are kept with the company's other files, in its own bucket when one is connected.</li>
                <li>Posts stay until someone deletes them. People who may “Moderate the feed” can delete any post or comment, and pin up to three posts.</li>
                <li>Nobody is notified of a new post. The author hears about comments and reactions, and people who are mentioned are told.</li>
            </ul>
        </SettingsSection>
    </div>
</template>

<style scoped>
.most :deep(.p-inputtext) { width: 6rem; }

.facts-list {
    display: grid;
    gap: 8px;
    margin: 0;
    padding: 12px 0 0 1.2em;
    color: var(--muted);
    line-height: 1.55;
}

.facts-list li { max-width: 72ch; }
</style>
