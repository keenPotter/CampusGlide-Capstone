<script setup>
import { computed, ref } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
import { useToast } from '@/composables/useToast'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'

// The driver's live status on a trip, its history, and the buttons for the next step.
// The assigned driver taps the buttons from My Trips; Admins and staff can update for the driver.
const props = defineProps({
  trip: { type: Object, required: true },
  canUpdate: { type: Boolean, default: false },
  compact: { type: Boolean, default: false },
})

const emit = defineEmits(['updated'])
const toast = useToast()

const saving = ref('')
const pickupOpen = ref(false)
const pickup = ref({ date: '', time: '' })
const errors = ref({})

const current = computed(() => props.trip.driver_status)
const nextStatuses = computed(() => props.trip.next_statuses ?? [])
const history = computed(() => props.trip.status_updates ?? [])

// Steps that free the vehicle and driver are green; steps that take them away are neutral.
const freeingSteps = ['back_on_campus', 'finished']

const summary = computed(() => {
  if (!current.value) return 'Not started'
  if (current.value.status === 'returning_to_campus' && current.value.planned_pickup_at) {
    return `${current.value.label} · pickup ${formatDateTime(current.value.planned_pickup_at)}`
  }
  if (current.value.status === 'back_on_campus' && props.trip.free_until) {
    return `${current.value.label} · available until ${formatDateTime(props.trip.free_until)}`
  }
  return current.value.label
})

const dotClass = computed(() => {
  const status = current.value?.status
  if (!status) return 'bg-neutral-300'
  if (freeingSteps.includes(status)) return 'bg-primary'
  return 'bg-red-500'
})

function openPickup() {
  const end = props.trip.vehicle_request?.trip_end_date || props.trip.trip_date || ''
  pickup.value = { date: end, time: String(props.trip.estimated_return_time || '').slice(0, 5) }
  errors.value = {}
  pickupOpen.value = true
}

async function send(status, extra = {}) {
  saving.value = status
  errors.value = {}
  try {
    const response = await api.post(`/trips/${props.trip.id}/status-updates`, { status, ...extra })
    toast.success(response.data?.message ?? 'Status updated.')
    pickupOpen.value = false
    emit('updated', unwrap(response))
  } catch (error) {
    errors.value = validationErrors(error)
    const message = errors.value.status || (!errors.value.planned_pickup_at && errorMessage(error, 'Unable to update the trip status.'))
    if (message) toast.error(message)
  } finally {
    saving.value = ''
  }
}

function choose(status) {
  if (status === 'returning_to_campus') openPickup()
  else send(status)
}

function confirmPickup() {
  if (!pickup.value.date || !pickup.value.time) {
    errors.value = { planned_pickup_at: 'Enter the pickup date and time.' }
    return
  }
  send('returning_to_campus', { planned_pickup_at: `${pickup.value.date} ${pickup.value.time}` })
}
</script>

<template>
  <section class="rounded-card border border-line bg-surface p-3" aria-label="Driver status">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="flex items-center gap-2 text-small">
        <span class="h-2.5 w-2.5 shrink-0 rounded-full" :class="dotClass" />
        <span class="text-ink-muted">Driver status:</span>
        <span class="font-medium text-ink">{{ summary }}</span>
      </p>
      <span v-if="current?.recorded_at" class="text-xs text-ink-muted">
        Updated {{ formatDateTime(current.recorded_at) }}
      </span>
    </div>

    <div v-if="canUpdate && nextStatuses.length" class="mt-3 flex flex-wrap gap-2">
      <BaseButton
        v-for="step in nextStatuses"
        :key="step.status"
        size="sm"
        :variant="freeingSteps.includes(step.status) ? 'primary' : 'outline'"
        :loading="saving === step.status"
        :disabled="Boolean(saving) && saving !== step.status"
        @click="choose(step.status)"
      >
        {{ step.label }}
      </BaseButton>
    </div>

    <details v-if="!compact && history.length" class="mt-3 text-small">
      <summary class="cursor-pointer text-ink-muted">Status history ({{ history.length }})</summary>
      <ol class="mt-2 space-y-1 border-l border-line pl-3">
        <li v-for="(item, index) in history" :key="index">
          <span class="font-medium text-ink">{{ item.label }}</span>
          <span class="text-ink-muted"> · {{ formatDateTime(item.recorded_at) }}</span>
          <span v-if="item.planned_pickup_at" class="text-ink-muted"> · pickup {{ formatDateTime(item.planned_pickup_at) }}</span>
          <span v-if="item.updated_by" class="text-ink-muted"> · by {{ item.updated_by }}</span>
        </li>
      </ol>
    </details>

    <BaseModal
      :open="pickupOpen"
      title="Returning to campus"
      subtitle="When will you leave campus to pick up the passengers? The vehicle is available to other trips until then."
      @close="pickupOpen = false"
    >
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
        <BaseInput v-model="pickup.date" label="Pickup date" type="date" required />
        <BaseInput v-model="pickup.time" label="Pickup time" type="time" required />
      </div>
      <p v-if="errors.planned_pickup_at" class="mt-3 text-small text-red-700">{{ errors.planned_pickup_at }}</p>
      <template #footer>
        <BaseButton variant="outline" @click="pickupOpen = false">Cancel</BaseButton>
        <BaseButton :loading="saving === 'returning_to_campus'" @click="confirmPickup">Confirm</BaseButton>
      </template>
    </BaseModal>
  </section>
</template>
