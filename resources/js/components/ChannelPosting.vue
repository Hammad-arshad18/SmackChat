<script setup>
import { computed, watch } from 'vue';
import PersonAvatar from '@/components/PersonAvatar.vue';

/** Who can send in a private channel. Used when creating one and in its details. */
const props = defineProps({
    people: { type: Array, default: () => [] },
    disabled: { type: Boolean, default: false },
});
const posting = defineModel('posting', { type: String, default: 'everyone' });
const posterIds = defineModel('posterIds', { type: Array, default: () => [] });

const CHOICES = [
    { label: 'Everyone in it', value: 'everyone' },
    { label: 'Specific people', value: 'chosen' },
];

// Owners and admins can always send, so they are listed only when already chosen.
const choices = computed(() => props.people.filter((person) => !['owner', 'admin'].includes(person.role) || posterIds.value.includes(person.id)));

// Someone taken out of the channel cannot stay chosen.
watch(() => props.people.map((person) => person.id).join(), () => {
    const kept = posterIds.value.filter((id) => props.people.some((person) => person.id === id));
    if (kept.length !== posterIds.value.length) posterIds.value = kept;
});
</script>

<template>
    <div class="channel-posting">
        <span id="channel-posting-label" class="form-label">Who can send messages</span>
        <SelectButton
            v-model="posting"
            :options="CHOICES"
            option-label="label"
            option-value="value"
            :allow-empty="false"
            :disabled="disabled"
            aria-labelledby="channel-posting-label"
        />
        <template v-if="posting === 'chosen'">
            <MultiSelect
                v-model="posterIds"
                :options="choices"
                option-label="name"
                option-value="id"
                display="chip"
                filter
                placeholder="Choose who can send"
                empty-message="Add members to the channel first."
                aria-labelledby="channel-posting-label"
                :disabled="disabled"
                fluid
            >
                <template #option="slotProps">
                    <div class="select-person">
                        <PersonAvatar :person="slotProps.option" />
                        <span>{{ slotProps.option.name }}</span>
                    </div>
                </template>
            </MultiSelect>
            <p class="fine">The owner and admins can always send. Everyone else can read and react.</p>
        </template>
    </div>
</template>
