<script setup>
import { onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useConfirm } from 'primevue/useconfirm';
import api, { errorText } from '@/api';
import { useOfficeStore } from '@/stores/office';
import { useToast } from '@/toast';

/** The feed: on or off, who posts, and whether people comment and react. */
const office = useOfficeStore();
const router = useRouter();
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
        rejectProps: { label: 'Keep it on', severity: 'secondary', text: true },
        acceptProps: { label: 'Turn off', severity: 'danger' },
        accept: () => save('enabled', { enabled: false }, 'The feed is off. Nothing was deleted.'),
    });
}
</script>

<template>
    <section v-if="failed" class="panel settings-card"><p>{{ failed }}</p></section>
    <Skeleton v-else-if="!data" height="12rem" border-radius="22px" />
    <template v-else>
        <section class="panel settings-card">
            <header class="settings-card-head">
                <div>
                    <h2>Feed</h2>
                    <p>A place where people post words, pictures and documents for the whole company, and others react and comment.</p>
                </div>
                <Tag :value="data.enabled ? 'On' : 'Off'" :severity="data.enabled ? 'success' : 'secondary'" />
            </header>
            <div class="setting">
                <div class="setting-copy">
                    <label id="feed-posting">Who can post</label>
                    <small v-if="data.posting === 'chosen'">Only {{ data.posters.join(', ') }}. Everyone still reads. <template v-if="office.isOwner">Give “Post on the feed” to more people on the <a class="text-link" href="#" @click.prevent="router.push(`/w/${office.slug}/members/access?by=permission`)">Access page</a>.</template><template v-else>The owner gives it to more people on the Access page.</template></small>
                    <small v-else>Everyone in the company. Choose “Chosen people” for a feed of announcements.</small>
                </div>
                <div class="setting-control"><SelectButton :model-value="data.posting" :options="posting" option-label="label" option-value="value" :allow-empty="false" aria-labelledby="feed-posting" :disabled="busy === 'posting'" @update:model-value="(value) => save('posting', { posting: value }, value === 'chosen' ? 'Only chosen people post now.' : 'Everyone can post now.')" /></div>
            </div>
            <div class="setting">
                <div class="setting-copy"><label for="feed-comments">Comments</label><small>Off, nobody writes a new one. The ones that are there stay.</small></div>
                <div class="setting-control"><ToggleSwitch :model-value="data.comments" input-id="feed-comments" :disabled="busy === 'comments'" @update:model-value="(on) => save('comments', { comments: on }, on ? 'Comments are on.' : 'Comments are off.')" /></div>
            </div>
            <div class="setting">
                <div class="setting-copy"><label for="feed-reactions">Reactions</label><small>An emoji on a post. Off, people can only take back the ones they gave.</small></div>
                <div class="setting-control"><ToggleSwitch :model-value="data.reactions" input-id="feed-reactions" :disabled="busy === 'reactions'" @update:model-value="(on) => save('reactions', { reactions: on }, on ? 'Reactions are on.' : 'Reactions are off.')" /></div>
            </div>
            <div class="setting">
                <div class="setting-copy"><label for="feed-max-files">Files in one post</label><small>Pictures and documents together, {{ data.most_files }} at most.</small></div>
                <div class="setting-control"><InputNumber :model-value="data.max_files" input-id="feed-max-files" :min="1" :max="data.most_files" show-buttons button-layout="horizontal" :disabled="busy === 'max_files'" class="feed-max-files" @update:model-value="(value) => value && value !== data.max_files && save('max_files', { max_files: value }, 'Saved.')" /></div>
            </div>
            <div class="settings-card-foot">
                <template v-if="data.enabled">
                    <span>{{ data.posts === 1 ? '1 post' : `${data.posts} posts` }}</span>
                    <Button label="Turn off" size="small" severity="secondary" text :loading="busy === 'enabled'" @click="turnOff" />
                </template>
                <Button v-else label="Turn on the feed" icon="pi pi-check" :loading="busy === 'enabled'" @click="save('enabled', { enabled: true }, 'The feed is on.')" />
            </div>
        </section>
        <section class="panel settings-card">
            <h2>Good to know</h2>
            <ul class="feed-facts">
                <li>Posts and comments are kept encrypted on the server, but unlike chat messages they are not end to end encrypted: the server can read them.</li>
                <li>People can ask AI to help write a post: Tock when your company has it on, otherwise the AI on their own device. Tock gets the text they are writing, without the names of colleagues.</li>
                <li>Pictures and documents are kept with the company's other files, in its own bucket when one is connected.</li>
                <li>Posts stay until someone deletes them. People who may “Moderate the feed” can delete any post or comment, and pin up to three posts.</li>
                <li>Nobody is notified of a new post. The author hears about comments and reactions, and people who are mentioned are told.</li>
            </ul>
        </section>
    </template>
</template>
