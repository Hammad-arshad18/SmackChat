<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { useToast } from '@/toast';
import api, { errorText } from '@/api';
import { searchMessages } from '@/e2e';
import { ASSISTANT } from '@/lib/assistant';
import { useAuthStore } from '@/stores/auth';
import { useOfficeStore } from '@/stores/office';
import { useUiStore } from '@/stores/ui';

const emit = defineEmits(['channel', 'dm', 'workspaces']);
const router = useRouter();
const toast = useToast();
const auth = useAuthStore();
const office = useOfficeStore();
const ui = useUiStore();
const query = ref('');
const results = ref([]);
const searching = ref(false);
const searchField = ref(null);
let searchTimer;
let searchToken = 0;

watch(() => ui.commandOpen, (open) => {
    if (open) {
        query.value = '';
        results.value = [];
        focusSearch();
    }
});

function focusSearch() {
    nextTick(() => {
        const field = searchField.value?.$el;

        if (field) {
            field.focus();
            return;
        }

        requestAnimationFrame(() => searchField.value?.$el.focus());
    });
}

// PrimeVue's menu treats Space as Enter. The search field must keep the character.
function searchInputProps(inputProps) {
    const { onKeydown, value, ...rest } = inputProps;

    return {
        ...rest,
        modelValue: value,
        onKeydown(event) {
            if (event.code === 'Space' || event.key === ' ') {
                return;
            }

            onKeydown?.(event);
        },
    };
}

watch(query, (value) => {
    clearTimeout(searchTimer);
    const needle = value.trim();

    if (needle.length < 2) {
        searchToken += 1;
        results.value = [];
        searching.value = false;
        return;
    }

    searching.value = true;
    const token = ++searchToken;
    searchTimer = setTimeout(async () => {
        try {
            const found = await searchMessages(office, needle);
            if (token === searchToken) {
                results.value = found;
            }
        } catch {
            if (token === searchToken) {
                results.value = [];
            }
        } finally {
            if (token === searchToken) {
                searching.value = false;
            }
        }
    }, 260);
});

function close() {
    ui.commandOpen = false;
}

function run(action) {
    return () => {
        close();
        action?.();
    };
}

function go(path) {
    router.push(path);
}

function goChannel(slug, messageId = null, replyId = null) {
    router.push({
        path: `/w/${office.slug}/c/${slug}`,
        query: messageId ? { m: messageId, ...(replyId ? { reply: replyId } : {}) } : {},
    });
}

async function startDm(person) {
    try {
        const { data } = await api.post(`/workspaces/${office.slug}/dms`, { user_id: person.id });
        goChannel(data.slug);
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Direct message', detail: errorText(error), life: 3000 });
    }
}

async function punch(action) {
    try {
        const result = await office.punch(action);
        toast.add({
            severity: 'success',
            summary: { check_in: 'Checked in', check_out: 'Checked out', break_in: 'On a break', break_out: 'Back to work' }[action],
            detail: action === 'check_out' ? `${result.day.work_label} of work is in Timesheets.` : '',
            life: 2800,
            confetti: action === 'check_in',
        });
    } catch (error) {
        toast.add({ severity: 'warn', summary: 'Attendance', detail: errorText(error), life: 3500 });
    }
}

async function markAllRead() {
    try {
        await office.markAllRead();
        toast.add({ severity: 'success', summary: 'All caught up', life: 2000 });
    } catch (error) {
        toast.add({ severity: 'error', summary: 'Read state', detail: errorText(error), life: 3000 });
    }
}

const actionItems = computed(() => {
    const items = [
        {
            label: 'Ask on-device AI',
            icon: 'pi pi-sparkles',
            keywords: ['agent', 'ai', 'summarize', 'draft', 'search'],
            command: run(() => emit('ask')),
        },
        {
            label: ui.isDark ? 'Switch to light theme' : 'Switch to dark theme',
            icon: ui.isDark ? 'pi pi-sun' : 'pi pi-moon',
            keywords: ['appearance', 'theme', 'color', 'dark', 'light'],
            command: run(() => ui.toggleTheme()),
        },
        {
            label: 'Choose a theme and colours',
            icon: 'pi pi-palette',
            keywords: ['appearance', 'theme', 'color', 'colour', 'palette', 'accent', 'background'],
            command: run(() => { ui.themeOpen = true; }),
        },
        {
            label: 'What is new in V2',
            icon: 'pi pi-book',
            keywords: ['guide', 'help', 'upgrade', 'changes', 'where', 'version'],
            command: run(() => go(`/w/${office.slug}/guide`)),
        },
        {
            label: 'New channel',
            icon: 'pi pi-plus-circle',
            shortcut: 'C',
            keywords: ['create', 'room', 'channel'],
            command: run(() => emit('channel')),
        },
        {
            label: 'New direct message',
            icon: 'pi pi-send',
            shortcut: 'D',
            keywords: ['dm', 'person', 'chat'],
            command: run(() => emit('dm')),
        },
        {
            label: 'Switch workspace',
            icon: 'pi pi-building',
            keywords: ['workspace', 'company', 'switch'],
            command: run(() => emit('workspaces')),
        },
        {
            label: 'Mark everything read',
            icon: 'pi pi-check-square',
            keywords: ['inbox', 'unread', 'read', 'clear'],
            command: run(markAllRead),
        },
        {
            label: 'Today',
            icon: 'pi pi-home',
            keywords: ['home', 'dashboard', 'today'],
            command: run(() => go(`/w/${office.slug}`)),
        },
        {
            label: 'Attendance',
            icon: 'pi pi-stopwatch',
            keywords: ['hours', 'timesheet', 'clock'],
            command: run(() => go(`/w/${office.slug}/attendance`)),
        },
        ...(office.approvals.shown ? [{
            label: 'Approvals',
            icon: 'pi pi-verified',
            keywords: ['approve', 'decide', 'requests', 'waiting', 'sign'],
            command: run(() => go(`/w/${office.slug}/approvals`)),
        }] : []),
        {
            label: 'Leave',
            icon: 'pi pi-calendar-minus',
            keywords: ['time off', 'holiday', 'vacation', 'sick', 'annual', 'absence'],
            command: run(() => go(`/w/${office.slug}/leave`)),
        },
        ...(office.workspace?.payroll?.enabled ? [{
            label: 'Payroll',
            icon: 'pi pi-wallet',
            keywords: ['payslip', 'salary', 'pay', 'advance', 'loan', 'expense'],
            command: run(() => go(`/w/${office.slug}/payroll`)),
        }] : []),
        ...(office.workspace?.assets?.enabled && (office.can('assets.view') || office.workspace.assets.mine) ? [{
            label: 'Assets',
            icon: 'pi pi-box',
            keywords: ['gate pass', 'equipment', 'laptop', 'repair', 'inventory'],
            command: run(() => go(`/w/${office.slug}/assets`)),
        }] : []),
        ...(office.hrTabs.length ? [{
            label: 'HR',
            icon: 'pi pi-id-card',
            keywords: ['letters', 'certificate', 'expiry', 'visa', 'gratuity', 'offboarding', 'resignation', 'headcount'],
            command: run(() => go(`/w/${office.slug}/hr`)),
        }] : []),
        ...(office.workspace?.feed?.enabled ? [{
            label: 'Feed',
            icon: 'pi pi-images',
            keywords: ['posts', 'pictures', 'photos', 'news', 'announcements', 'social'],
            command: run(() => go(`/w/${office.slug}/feed`)),
        }] : []),
        ...(office.workspace?.recruitment?.enabled && (office.workspace.recruitment.sees || office.workspace.recruitment.mine) ? [{
            label: 'Recruitment',
            icon: 'pi pi-briefcase',
            keywords: ['hiring', 'job opening', 'candidates', 'cv', 'resume', 'interview', 'vacancy'],
            command: run(() => go(`/w/${office.slug}/recruitment`)),
        }] : []),
        ...(office.workspace?.supplies?.enabled ? [{
            label: 'Supplies',
            icon: 'pi pi-shopping-bag',
            keywords: ['office supplies', 'request', 'coffee', 'stationery', 'pantry'],
            command: run(() => go(`/w/${office.slug}/supplies`)),
        }] : []),
        {
            label: 'Schedule',
            icon: 'pi pi-calendar-plus',
            keywords: ['office hours', 'floor clock', 'working week'],
            command: run(() => go(`/w/${office.slug}/hours`)),
        },
        {
            label: 'People',
            icon: 'pi pi-users',
            keywords: ['directory', 'team', 'members'],
            command: run(() => go(`/w/${office.slug}/members`)),
        },
        ...(office.isOwner ? [{
            label: 'Access',
            icon: 'pi pi-key',
            keywords: ['permissions', 'rights', 'roles', 'who can'],
            command: run(() => go(`/w/${office.slug}/members/access`)),
        }] : []),
        ...(office.workspace?.assistant?.enabled ? [{
            label: ASSISTANT,
            icon: 'tock-icon',
            keywords: ['assistant', 'ai', 'chatbot', 'bot', 'ask', 'help'],
            command: run(() => go(`/w/${office.slug}/assistant`)),
        }] : []),
        {
            label: 'Settings',
            icon: 'pi pi-sliders-h',
            keywords: ['profile', 'preferences', 'status'],
            command: run(() => go(`/w/${office.slug}/settings`)),
        },
    ];

    if (!office.punchesHere) {
        return items;
    }

    if (!office.today) {
        items.unshift({
            label: 'Check in',
            icon: 'pi pi-sign-in',
            keywords: ['clock', 'start', 'attendance'],
            command: run(() => punch('check_in')),
        });
    } else if (office.today.status === 'open') {
        items.unshift({
            label: 'Take a break',
            icon: 'pi pi-pause',
            keywords: ['clock', 'attendance'],
            command: run(() => punch('break_in')),
        });
        items.splice(1, 0, {
            label: 'Check out',
            icon: 'pi pi-sign-out',
            keywords: ['clock', 'end', 'attendance'],
            command: run(() => punch('check_out')),
        });
    } else if (office.today.status === 'on_break') {
        items.unshift({
            label: 'Back to work',
            icon: 'pi pi-play',
            keywords: ['clock', 'break', 'attendance'],
            command: run(() => punch('break_out')),
        });
    }

    return items;
});

const model = computed(() => {
    const groups = [];

    if (results.value.length) {
        groups.push({
            label: 'Messages',
            items: results.value.map((result) => ({
                label: result.snippet,
                snippet: `${result.channel.label}, ${result.message.user?.name || 'Someone'}`,
                icon: 'pi pi-comment',
                keywords: [result.channel.label, result.message.user?.name, result.message.text],
                meta: 'Message',
                command: run(() => goChannel(
                    result.channel.slug,
                    result.message.parent_id || result.message.id,
                    result.message.parent_id ? result.message.id : null,
                )),
            })),
        });
    }

    const channels = office.channels.map((channel) => ({
        label: channel.label,
        snippet: channel.excerpt || channel.topic || (channel.type === 'dm' ? 'Direct message' : 'Channel'),
        icon: channel.type === 'dm' ? 'pi pi-user' : channel.type === 'private' ? 'pi pi-lock' : 'pi pi-hashtag',
        keywords: [channel.excerpt, channel.topic, channel.type],
        meta: channel.unread ? `${channel.unread} unread` : channel.type,
        command: run(() => goChannel(channel.slug)),
    }));

    if (channels.length) {
        groups.push({ label: 'Conversations', items: channels });
    }

    const people = office.members
        .filter((person) => person.id !== auth.user?.id)
        .map((person) => ({
            label: person.name,
            snippet: person.status_text || person.title || (person.online ? 'Online now' : 'Away'),
            person,
            online: person.online,
            keywords: [person.email, person.title, person.role],
            meta: person.online ? 'Online' : 'Away',
            command: run(() => startDm(person)),
        }));

    if (people.length) {
        groups.push({ label: 'People', items: people });
    }

    groups.push({ label: 'Actions', items: actionItems.value });

    return groups;
});
</script>

<template>
    <Dialog
        v-model:visible="ui.commandOpen"
        modal
        :show-header="false"
        :draggable="false"
        dismissable-mask
        :style="{ width: 'min(46rem, 94vw)' }"
        class="command-dialog"
        @show="focusSearch"
        @hide="query = ''"
    >
        <CommandMenu
            v-model:search="query"
            :model="model"
            placeholder="Search messages, people and pages"
            empty-message="Type to search across the workspace."
            empty-filter-message="Nothing matched. Try a person, a channel, or a message."
            aria-label="Command palette"
            class="command-menu"
        >
            <template #header="{ inputProps }">
                <div class="cmd-search">
                    <i class="pi pi-search" />
                    <InputText
                        ref="searchField"
                        v-bind="searchInputProps(inputProps)"
                        class="cmd-input"
                        autofocus
                        placeholder="Search messages, people and pages"
                    />
                    <span v-if="searching" class="cmd-spinner"><i class="pi pi-spin pi-spinner" /></span>
                    <kbd v-else class="cmd-hotkey">⌘K</kbd>
                    <button type="button" class="icon-btn cmd-close" aria-label="Close search" @click="ui.commandOpen = false">
                        <i class="pi pi-times" />
                    </button>
                </div>
            </template>

            <template #submenulabel="{ item }">
                <div class="cmd-group-label">{{ item.label }}</div>
            </template>

            <template #item="{ item, props }">
                <a class="cmd-item" v-bind="props.action">
                    <span v-if="item.person" class="presence-avatar" :class="{ online: item.online }"><PersonAvatar :person="item.person" /></span>
                    <span v-else class="cmd-icon"><i :class="item.icon" /></span>
                    <span class="cmd-copy">
                        <strong>{{ item.label }}</strong>
                        <small v-if="item.snippet">{{ item.snippet }}</small>
                    </span>
                    <span v-if="item.meta" class="cmd-meta">{{ item.meta }}</span>
                    <kbd v-if="item.shortcut">{{ item.shortcut }}</kbd>
                </a>
            </template>

            <template #footer>
                <div class="cmd-footer">
                    <span><kbd>↑</kbd><kbd>↓</kbd> navigate</span>
                    <span><kbd>↵</kbd> open</span>
                    <span><kbd>esc</kbd> close</span>
                    <span v-if="results.length" class="cmd-count">{{ results.length }} message{{ results.length === 1 ? '' : 's' }} found</span>
                </div>
            </template>
        </CommandMenu>
    </Dialog>
</template>
