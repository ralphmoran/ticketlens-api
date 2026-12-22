<script setup>
import ConsoleLayout from '@/Layouts/ConsoleLayout.vue'
import TlIcon from '@/components/TlIcon.vue'
import { useForm } from '@inertiajs/vue3'

defineOptions({ layout: ConsoleLayout })

const props = defineProps({
    invitation: Object,
})

const form = useForm({})

function accept() {
    form.post(`/console/invitations/${props.invitation.id}/accept`)
}
</script>

<template>
    <div class="tl-page tl-page--mid">
        <div class="tl-page-header">
            <h1 class="tl-heading">Team invitation</h1>
        </div>

        <div class="tl-card">
            <h2 class="tl-title tl-title--spaced">{{ invitation.manager_email }} invited you to their team</h2>
            <p class="tl-subtext tl-card-gap-sm">Joining sets your plan to the team's and lets its manager see your team activity.</p>
            <div v-if="form.errors.invitation" class="tl-banner tl-banner--danger tl-banner--slim tl-card-gap-sm">
                <TlIcon name="warning-triangle" class="tl-ic tl-banner-icon" />
                <span class="tl-banner-title">{{ form.errors.invitation }}</span>
            </div>
            <button type="button" :disabled="form.processing" class="tl-btn tl-btn--primary" @click="accept">
                <TlIcon name="check-circle" class="tl-ic tl-ic--sm" />
                Accept invitation
            </button>
        </div>
    </div>
</template>
