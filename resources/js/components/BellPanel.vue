<script setup>
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { noticeKind } from '@/lib/notices';
import { useNoticeStore } from '@/stores/notices';
import { useOfficeStore } from '@/stores/office';
import { timeAgo } from '@/time';

/** What is under the bell: what this person was told, then the conversations with something new. */
const emit = defineEmits(['close', 'read']);
const office = useOfficeStore();
const notices = useNoticeStore();
const router = useRouter();
const nothing = computed(() => !notices.list.length && !office.catchUp.length);
const summary = computed(() => {
    const parts = [
        notices.unread ? `${notices.unread} new` : '',
        office.totalUnread ? `${office.totalUnread} unread ${office.totalUnread === 1 ? 'message' : 'messages'}` : '',
    ].filter(Boolean);

    return parts.join(', ') || 'You are all caught up';
});

function open(notice) {
    if (!notice.read) notices.read([notice.id]).catch(() => {});
    emit('close');
    router.push(notice.url);
}
function go(path) {
    emit('close');
    router.push(path);
}
</script>

<template>
    <div class="bell">
        <div class="head">
            <div><h2>Notifications</h2><small>{{ summary }}</small></div>
            <Button v-if="notices.unread || office.totalUnread" label="Mark all read" link @click="emit('read')" />
        </div>
        <p v-if="nothing" class="nothing">Nothing new.</p>
        <div v-else class="list">
            <button v-for="notice in notices.list" :key="notice.id" type="button" class="row-link" :class="{ fresh: !notice.read }" @click="open(notice)">
                <span class="mark"><i :class="noticeKind(notice.type).icon" aria-hidden="true" /></span>
                <span class="words"><span>{{ notice.body }}</span><small>{{ noticeKind(notice.type).label }}, {{ timeAgo(notice.created_at) }}</small></span>
                <span v-if="!notice.read" class="dot"><span class="sr-only">New</span></span>
            </button>
            <p v-if="office.catchUp.length" class="part">Messages</p>
            <button v-for="channel in office.catchUp" :key="`c-${channel.id}`" type="button" class="row-link" @click="go(`/w/${office.slug}/c/${channel.slug}`)">
                <PersonAvatar v-if="channel.type === 'dm'" :person="channel.people?.[0]" :name="channel.label" />
                <span v-else class="mark"><i :class="channel.type === 'private' ? 'pi pi-lock' : 'pi pi-hashtag'" aria-hidden="true" /></span>
                <span class="two-lines"><strong>{{ channel.label }}</strong><small>{{ channel.excerpt || 'New messages' }}</small></span>
                <span class="unread-count">{{ channel.unread }}</span>
            </button>
        </div>
        <button v-if="office.approvals.shown" type="button" class="foot row-link" @click="go(`/w/${office.slug}/approvals`)">
            <span>{{ office.approvals.waiting ? `${office.approvals.waiting} waiting for your decision` : 'Nothing waits for your decision' }}</span><span class="text-link">Open Approvals</span>
        </button>
    </div>
</template>

<style scoped>
.bell {
    width: min(24rem, calc(100vw - 32px));
    margin: -14px;
    overflow: hidden;
    border-radius: 18px;
}

.head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 16px;
}

small {
    display: block;
    color: var(--muted);
}

.list {
    max-height: min(60dvh, 420px);
    overflow: auto;
    border-top: 1px solid var(--line);
}

.list .row-link + .row-link { border-top: 1px solid var(--line-soft); }

/* What someone was told is a sentence, so it is read whole. */
.words {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}

.fresh .words > span { font-weight: 500; }

.dot {
    flex: none;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: var(--primary);
}

.part {
    padding: 8px 16px 6px;
    border-top: 1px solid var(--line);
    background: var(--surface-2);
    color: var(--muted);
    font-size: var(--type-sm);
    font-weight: 500;
}

.nothing {
    padding: 32px 16px;
    border-top: 1px solid var(--line);
    color: var(--muted);
    text-align: center;
}

.foot {
    justify-content: space-between;
    border-top: 1px solid var(--line);
    color: var(--muted);
}
</style>
