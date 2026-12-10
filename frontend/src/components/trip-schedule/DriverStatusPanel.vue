<script setup>
import { computed, ref } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import { formatDate, formatDateTime, formatTime, todayIso } from '@/lib/format'
import { useToast } from '@/composables/useToast'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'

// "Trip progress" for one trip: the steps already done, the step now, and what comes next.
// The assigned driver records each step from My Trips; Admins and staff can record it for the driver.
// Faculty see a short read-only summary (compact).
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

// Same labels as the server (TripStatusUpdate::LABELS).
const LABELS = {
  departed: 'Departed campus',
  arrived: 'Arrived at destination',
  staying: 'Staying with passengers',
  returning_to_campus: 'Returning to campus',
  back_on_campus: 'Back on campus',
  leaving_for_pickup: 'Leaving to pick up passengers',
  finished: 'Trip finished',
}

// What each button means, shown under it.
const HELP = {
  departed: 'Tap when you leave campus with the passengers.',
  arrived: 'Tap when you reach the destination.',
  staying: 'The trip lasts more than a day and you stay with the passengers.',
  returning_to_campus: 'Drive back to campus without the passengers and pick them up later.',
  back_on_campus: 'You are back on campus. The vehicle can be used by others until the pickup.',
  leaving_for_pickup: 'You are leaving campus to pick up the passengers.',
  finished: 'The passengers are back and the trip is over.',
}

// The usual steps still ahead after each step (shown greyed out in the tracker).
const AHEAD = {
  '': ['departed', 'arrived', 'finished'],
  departed: ['arrived', 'finished'],
  arrived: ['finished'],
  staying: ['finished'],
  returning_to_campus: ['back_on_campus', 'leaving_for_pickup', 'finished'],
  back_on_campus: ['leaving_for_pickup', 'finished'],
  leaving_for_pickup: ['finished'],
  finished: [],
}

const freeWindow = computed(() => props.trip.free_window ?? null)
const current = computed(() => props.trip.driver_status)
const currentStatus = computed(() => current.value?.status ?? '')
const history = computed(() => props.trip.status_updates ?? [])
const tripStatus = computed(() => props.trip.trip_status || 'scheduled')
const isClosed = computed(() => ['completed', 'cancelled'].includes(tripStatus.value))
// A completed trip with no steps was closed automatically after its end time.
const closedWithoutUpdates = computed(() => isClosed.value && !history.value.length)

// The driver can start on the trip day (the server checks this too).
const startDate = computed(() => String(props.trip.trip_date ?? '').slice(0, 10))
const startsLater = computed(() => !currentStatus.value && startDate.value > todayIso())

const nextSteps = computed(() => (isClosed.value || startsLater.value ? [] : props.trip.next_statuses ?? []))

// Tracker: steps done (from the history), then the usual steps still ahead.
const tracker = computed(() => {
  const done = history.value.map((item, index) => ({
    key: `done-${index}`,
    label: item.label,
    time: item.recorded_at,
    extra: item.planned_pickup_at ? `Pickup ${formatDateTime(item.planned_pickup_at)}` : '',
    by: item.updated_by,
    state: index === history.value.length - 1 && !isClosed.value ? 'current' : 'done',
  }))
  if (isClosed.value) return done

  const ahead = (AHEAD[currentStatus.value] ?? []).map((status, index) => ({
    key: `ahead-${status}`,
    label: LABELS[status],
    state: index === 0 ? 'next' : 'later',
  }))
  return [...done, ...ahead]
})

const headline = computed(() => {
  if (tripStatus.value === 'cancelled') return 'Trip cancelled'
  if (closedWithoutUpdates.value) return 'Completed — no steps were recorded'
  if (currentStatus.value === 'finished' || tripStatus.value === 'completed') return 'Trip finished'
  if (!currentStatus.value) return startsLater.value ? `Starts ${formatDate(startDate.value)}` : 'Ready to start'
  if (currentStatus.value === 'returning_to_campus' && current.value.planned_pickup_at) {
    return `${current.value.label} · pickup ${formatDateTime(current.value.planned_pickup_at)}`
  }
  if (currentStatus.value === 'back_on_campus' && props.trip.free_until) {
    return `${current.value.label} · vehicle free until ${formatDateTime(props.trip.free_until)}`
  }
  return current.value.label
})

const headlineTone = computed(() => {
  if (tripStatus.value === 'cancelled') return 'bg-neutral-100 text-ink-muted'
  if (isClosed.value) return 'bg-primary-50 text-primary-700'
  if (currentStatus.value) return 'bg-red-50 text-red-700' // on the road: vehicle in use
  return startsLater.value ? 'bg-neutral-100 text-ink-muted' : 'bg-secondary-50 text-secondary-700'
})

const dotClass = {
  done: 'bg-primary border-primary',
  current: 'bg-secondary border-secondary',
  next: 'bg-white border-secondary',
  later: 'bg-white border-line',
}

function openPickup() {
  const end = props.trip.vehicle_request?.trip_end_date || props.trip.trip_date || ''
  pickup.value = { date: String(end).slice(0, 10), time: String(props.trip.estimated_return_time || '').slice(0, 5) }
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
  <!-- Faculty: one line with the driver's latest step. -->
  <p v-if="compact" class="flex flex-wrap items-center gap-2 text-small">
    <span class="text-ink-muted">Driver status:</span>
    <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="headlineTone">{{ headline }}</span>
    <span v-if="current?.recorded_at" class="text-xs text-ink-muted">· {{ formatDateTime(current.recorded_at) }}</span>
  </p>

  <section v-else class="rounded-card border border-line bg-surface p-3 sm:p-4" aria-label="Trip progress">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-small font-semibold text-ink">Trip progress</p>
      <span class="rounded-full px-2.5 py-0.5 text-xs font-medium" :class="headlineTone">{{ headline }}</span>
    </div>

    <!-- Step tracker, left to right (wraps on small screens) -->
    <ol v-if="tracker.length" class="mt-3 flex flex-wrap items-start gap-x-2 gap-y-3">
      <li v-for="(step, index) in tracker" :key="step.key" class="flex items-start gap-2">
        <div class="flex min-w-0 items-start gap-2">
          <span class="mt-0.5 h-4 w-4 shrink-0 rounded-full border-2" :class="dotClass[step.state]" />
          <div class="min-w-0 text-small">
            <p
              class="whitespace-nowrap"
              :class="['done', 'current'].includes(step.state) ? 'font-medium text-ink' : 'text-ink-muted'"
            >
              {{ step.label }}
              <span v-if="step.state === 'current'" class="text-xs font-medium text-secondary-700">(now)</span>
              <span v-if="step.state === 'next'" class="text-xs font-medium text-secondary-700">(next)</span>
            </p>
            <p v-if="step.time" class="text-xs text-ink-muted" :title="step.by ? `Recorded by ${step.by}` : undefined">
              {{ formatDateTime(step.time) }}<template v-if="step.extra"> · {{ step.extra }}</template>
            </p>
          </div>
        </div>
        <span
          v-if="index < tracker.length - 1"
          class="mt-2 h-0.5 w-6 shrink-0 rounded"
          :class="step.state === 'done' ? 'bg-primary' : 'bg-line'"
          aria-hidden="true"
        />
      </li>
    </ol>

    <!-- The gap between drop-off and pickup: the vehicle and driver can take other trips. -->
    <div v-if="freeWindow" class="mt-3 rounded-card border border-primary-200 bg-primary-50 p-3 text-small">
      <p class="font-medium text-primary-800">Free window</p>
      <p class="mt-0.5 text-primary-800">
        <template v-if="freeWindow.back_at">From {{ formatDateTime(freeWindow.back_at) }}</template>
        <template v-else>From when you are back on campus</template>
        until the pickup at <span class="font-medium">{{ formatDateTime(freeWindow.until) }}</span>.
        Other trips can be booked for {{ canUpdate ? 'you' : 'the driver' }} and this vehicle in this time.
      </p>
      <template v-if="Array.isArray(freeWindow.trips)">
        <ul v-if="freeWindow.trips.length" class="mt-2 flex flex-col gap-1">
          <li v-for="gapTrip in freeWindow.trips" :key="gapTrip.id" class="flex flex-wrap items-center gap-x-2 text-ink">
            <span class="font-medium">{{ gapTrip.destination || 'Trip' }}</span>
            <span class="text-ink-muted">
              {{ formatDate(gapTrip.trip_date) }} · {{ formatTime(gapTrip.departure_time) }}–{{ formatTime(gapTrip.estimated_return_time) }}
            </span>
          </li>
        </ul>
        <p v-else class="mt-1 text-xs text-primary-700">No other trips booked in this window yet.</p>
      </template>
    </div>

    <!-- Why there is nothing to tap -->
    <p v-if="closedWithoutUpdates" class="mt-3 text-small text-ink-muted">
      This trip was closed automatically after its end time, because no steps were recorded during the trip.
    </p>
    <p v-else-if="canUpdate && startsLater" class="mt-3 rounded-card bg-white p-3 text-small text-ink-muted">
      You can start recording this trip on <span class="font-medium text-ink">{{ formatDate(startDate) }}</span>.
      Tap <span class="font-medium text-ink">Departed campus</span> when you leave with the passengers.
    </p>

    <!-- Next step buttons in one row; what each one means is listed underneath. -->
    <div v-if="canUpdate && nextSteps.length" class="mt-3 border-t border-line pt-3">
      <div class="flex flex-wrap items-center gap-2">
        <span class="text-xs font-medium uppercase tracking-wide text-ink-muted">
          {{ nextSteps.length > 1 ? 'Choose the next step:' : 'Next step:' }}
        </span>
        <BaseButton
          v-for="step in nextSteps"
          :key="step.status"
          size="sm"
          :variant="step.status === 'finished' || nextSteps.length === 1 ? 'primary' : 'outline'"
          :title="HELP[step.status]"
          :loading="saving === step.status"
          :disabled="Boolean(saving) && saving !== step.status"
          @click="choose(step.status)"
        >
          {{ step.label }}
        </BaseButton>
      </div>
      <ul class="mt-2 flex flex-col gap-0.5 text-xs text-ink-muted">
        <li v-for="step in nextSteps" :key="`help-${step.status}`">
          <template v-if="nextSteps.length > 1"><span class="font-medium text-ink">{{ step.label }}:</span> </template>{{ HELP[step.status] }}
        </li>
      </ul>
    </div>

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
