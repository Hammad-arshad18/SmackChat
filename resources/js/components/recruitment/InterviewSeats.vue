<script setup>
/** Who interviews, and what each thought. What someone may not read yet is not in the answer of the server: then it says so. */
import UiState from '@/components/ui/UiState.vue';
import { ratingOf } from '@/lib/recruitment';
import { toneOf } from '@/records';

defineProps({ interview: { type: Object, required: true } });
</script>

<template>
    <ul class="seats">
        <li v-for="seat in interview.panel" :key="seat.user?.id">
            <PersonAvatar :person="seat.user" />
            <div>
                <p class="name"><span>{{ seat.user?.name ?? 'Someone who left' }}</span><UiState v-if="ratingOf(seat.rating)" :tone="toneOf(ratingOf(seat.rating).severity)">{{ ratingOf(seat.rating).label }}</UiState></p>
                <p v-if="!seat.given" class="fine">No feedback yet</p>
                <p v-else-if="!('rating' in seat)" class="fine">Gave feedback. You see it once you gave yours.</p>
                <p v-else-if="seat.feedback" class="said">{{ seat.feedback }}</p>
            </div>
        </li>
    </ul>
</template>

<style scoped>
.seats {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    gap: 12px;
    margin: 0;
    padding: 0;
    list-style: none;
}

li {
    display: flex;
    gap: 10px;
}

li > div { flex: 1; min-width: 0; }

.name {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 0 12px;
}

.name > :first-child { font-weight: 500; }

.said {
    line-height: 1.5;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
}
</style>
