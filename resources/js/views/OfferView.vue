<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import api, { ensureCsrf, errorText } from '@/api';
import BrandMark from '@/components/BrandMark.vue';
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
    <div class="invite-page offer-page">
        <section class="invite-story">
            <div class="auth-brand">
                <BrandMark size="lg" />
                <span class="brand-word">smack<span class="brand-dot">.</span></span>
            </div>
            <div class="invite-story-copy">
                <p class="eyebrow light">Job offer</p>
                <h1 v-if="offer">{{ offer.title }} at {{ offer.company }}.</h1>
                <h1 v-else>Your job offer.</h1>
                <p v-if="offer">The terms are in the email you were sent, and in the offer letter if one was attached. Here you say yes or no.</p>
                <div v-if="offer" class="invite-points">
                    <span v-if="offer.start_on"><i class="pi pi-calendar" /> First day: {{ longDay(offer.start_on) }}</span>
                    <span v-if="offer.answer_by"><i class="pi pi-clock" /> Please answer by {{ longDay(offer.answer_by) }}</span>
                    <span><i class="pi pi-envelope" /> Questions? Reply to the email</span>
                </div>
            </div>
        </section>

        <section class="invite-card-wrap">
            <div class="invite-card">
                <div v-if="answered" class="invite-state">
                    <span class="invite-state-icon"><i :class="['pi', answered === 'accept' ? 'pi-check' : 'pi-times']" /></span>
                    <h2>{{ answered === 'accept' ? 'You accepted the offer' : 'You declined the offer' }}</h2>
                    <p>{{ answered === 'accept' ? `Thank you. ${offer.company} has been told and will be in touch about what comes next.` : `Thank you for letting ${offer.company} know. If this was a mistake, reply to the email they sent you.` }}</p>
                    <p class="fine">You can close this page.</p>
                </div>

                <div v-else-if="gone" class="invite-state">
                    <span class="invite-state-icon amber"><i class="pi pi-clock" /></span>
                    <h2>This link does not work any more</h2>
                    <p>{{ gone }}</p>
                    <p class="fine">Reply to the email you were sent to reach the person who made the offer.</p>
                </div>

                <div v-else-if="!offer" class="invite-state">
                    <i class="pi pi-spin pi-spinner invite-spinner" />
                    <p>Looking for your offer…</p>
                </div>

                <template v-else>
                    <div class="auth-card-head">
                        <p class="eyebrow">Your answer</p>
                        <h2>{{ wish === 'decline' ? 'Decline this offer?' : wish === 'accept' ? 'Accept this offer?' : 'What is your answer?' }}</h2>
                        <p>{{ offer.title }} at {{ offer.company }}. Your answer is sent to them and cannot be changed here afterwards.</p>
                    </div>
                    <Message v-if="error" severity="error" :closable="false">{{ error }}</Message>
                    <div class="offer-answers">
                        <Button v-if="wish !== 'decline'" label="Accept the offer" icon="pi pi-check" :loading="busy === 'accept'" :disabled="busy !== ''" fluid @click="answer('accept')" />
                        <Button :label="wish === 'decline' ? 'Decline the offer' : 'Decline'" :severity="wish === 'decline' ? 'danger' : 'secondary'" :outlined="wish !== 'decline'" :loading="busy === 'decline'" :disabled="busy !== ''" fluid @click="answer('decline')" />
                        <Button v-if="wish === 'decline'" label="Accept instead" severity="secondary" text :disabled="busy !== ''" fluid @click="answer('accept')" />
                    </div>
                    <p class="fine">Not sure yet? Close this page. The link keeps working{{ offer.answer_by ? ` until ${longDay(offer.answer_by)}` : '' }}.</p>
                </template>
            </div>
        </section>
    </div>
</template>
