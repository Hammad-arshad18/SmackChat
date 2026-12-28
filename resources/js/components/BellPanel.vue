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

    return parts.join(' · ') || 'You are all caught up';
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
    <div class="notif-panel">
        <div class="notif-head">
            <div><strong>Notifications</strong><small>{{ summary }}</small></div>
            <Button v-if="notices.unread || office.totalUnread" label="Mark all read" link size="small" @click="emit('read')" />
        </div>
        <div v-if="nothing" class="notif-empty">
            <i class="pi pi-check-circle" />
            <p>Nothing needs you right now. Enjoy the quiet.</p>
        </div>
        <div v-else class="notif-list">
            <button v-for="notice in notices.list" :key="notice.id" type="button" class="notif-row" :class="{ 'notif-new': !notice.read }" @click="open(notice)">
                <span class="conv-icon"><i :class="noticeKind(notice.type).icon" aria-hidden="true" /></span>
                <span>
                    <strong class="notif-words">{{ notice.body }}</strong>
                    <small>{{ noticeKind(notice.type).label }} · {{ timeAgo(notice.created_at) }}</small>
                </span>
                <span v-if="!notice.read" class="notif-dot"><span class="sr-only">New</span></span>
            </button>
            <p v-if="office.catchUp.length" class="notif-part">Messages</p>
            <button v-for="channel in office.catchUp" :key="`c-${channel.id}`" type="button" class="notif-row" @click="go(`/w/${office.slug}/c/${channel.slug}`)">
                <span class="conv-icon" :class="`type-${channel.type}`"><i :class="channel.type === 'dm' ? 'pi pi-user' : channel.type === 'private' ? 'pi pi-lock' : 'pi pi-hashtag'" /></span>
                <span><strong>{{ channel.label }}</strong><small>{{ channel.excerpt || 'New messages' }}</small></span>
                <span class="unread-count">{{ channel.unread }}</span>
            </button>
        </div>
        <div v-if="office.approvals.shown" class="notif-foot">
            <span>{{ office.approvals.waiting ? `${office.approvals.waiting} waiting for your decision` : 'Nothing waits for your decision' }}</span>
            <Button label="Open Approvals" link size="small" @click="go(`/w/${office.slug}/approvals`)" />
        </div>
    </div>
</template>
