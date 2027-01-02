<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import api, { ensureCsrf, errorText } from '@/api';
import OutsidePage from '@/components/auth/OutsidePage.vue';
import UiFacts from '@/components/ui/UiFacts.vue';
import { longDay } from '@/lib/recruitment';

/**
 * Where a candidate answers the offer they were emailed. They have no account: the link is all there is.
 * Opening the page decides nothing, because mail programs open links to look at them. Pressing a button does, once.
 */
const route = useRoute();
const offer = ref(null);
const gone = ref('');
const busy = ref('');
const error = ref('');
const answered = ref('');
/** The button that was pressed in the email, to ask about first. */
const wish = computed(() => (['accept', 'decline'].includes(route.query.answer) ? route.query.answer : ''));
const url = `/offers/${route.params.token}`;

const title = computed(() => {
    if (answered.value) return answered.value === 'accept' ? 'You accepted the offer' : 'You declined the offer';
    if (gone.value) return 'This link does not work any more';
    if (!offer.value) return 'Your job offer';

    return wish.value === 'decline' ? 'Decline this offer?' : wish.value === 'accept' ? 'Accept this offer?' : 'What is your answer?';
});

onMounted(async () => {
    try {
        offer.value = (await api.get(url)).data.offer;
    } catch (caught) {
        gone.value = caught?.response?.status === 410 ? 'The time to answer this offer is over.' : 'This link no longer answers an offer.';
    }
});
async function answer(what) {
    busy.value = what;
    error.value = '';
    try {
        // Someone who was never here has no token for a request that changes something yet.
        await ensureCsrf();
        await api.post(url, { answer: what });
        answered.value = what;
    } catch (caught) {
        if ([404, 409, 410].includes(caught?.response?.status)) gone.value = caught.response.status === 410 ? 'The time to answer this offer is over.' : 'This offer was answered already, or changed since the email.';
        else error.value = errorText(caught);
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <OutsidePage :title="title">
        <template #lead>
            <p v-if="answered">{{ answered === 'accept' ? `Thank you. ${offer.company} has been told and will be in touch about what comes next.` : `Thank you for letting ${offer.company} know. If this was a mistake, reply to the email they sent you.` }}</p>
            <p v-else-if="gone">{{ gone }}</p>
            <p v-else-if="!offer">Looking for your offer…</p>
            <p v-else>The terms are in the email you were sent, and in the offer letter if one was attached. Here you say yes or no.</p>
        </template>

        <p v-if="answered" class="muted">You can close this page.</p>
        <p v-else-if="gone" class="muted">Reply to the email you were sent to reach the person who made the offer.</p>
        <template v-else-if="offer">
            <UiFacts class="offer" :items="[{ label: 'Position', value: offer.title }, { label: 'Company', value: offer.company }, { label: 'First day', value: offer.start_on && longDay(offer.start_on) }, { label: 'Answer by', value: offer.answer_by && longDay(offer.answer_by) }]" />
            <p class="muted">Your answer is sent to {{ offer.company }} and cannot be changed here afterwards. Questions? Reply to the email.</p>
            <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
            <div class="answers">
                <Button v-if="wish !== 'decline'" label="Accept the offer" :loading="busy === 'accept'" :disabled="busy !== ''" fluid @click="answer('accept')" />
                <Button :label="wish === 'decline' ? 'Decline the offer' : 'Decline'" :severity="wish === 'decline' ? 'danger' : 'secondary'" :loading="busy === 'decline'" :disabled="busy !== ''" fluid @click="answer('decline')" />
                <Button v-if="wish === 'decline'" label="Accept instead" severity="secondary" :disabled="busy !== ''" fluid @click="answer('accept')" />
            </div>
            <p class="fine">Not sure yet? Close this page. The link keeps working{{ offer.answer_by ? ` until ${longDay(offer.answer_by)}` : '' }}.</p>
        </template>
    </OutsidePage>
</template>

<style scoped>
.offer {
    padding-block: 6px;
    border-block: 1px solid var(--line);
}

.answers {
    display: grid;
    gap: 8px;
}
</style>
