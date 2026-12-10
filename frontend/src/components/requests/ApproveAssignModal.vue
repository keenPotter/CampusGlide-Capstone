<script setup>
import { computed, reactive, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import { formatDateRange, formatTime } from '@/lib/format'
import {
  availabilityOptions,
  conflictOf,
  passengerText,
  seatingCapacityWarning,
  vehicleAvailabilityOptions,
} from '@/lib/allocations'
import { useNotificationStore } from '@/stores/notifications'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseTextarea from '@/components/ui/BaseTextarea.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import ConflictModal from '@/components/allocations/ConflictModal.vue'

// Assigns a vehicle and driver to a request; approval is optional for existing Admin workflows.
// The modal is open when `request` is set. `done` is sent after it was saved.
// The request is approved only when the administrator saves.
// If the window is closed without saving, the request stays pending.
// Vehicles and drivers that are not available on the trip dates cannot be picked.
const props = defineProps({
  request: { type: Object, default: null },
  approveRequest: { type: Boolean, default: true },
})

const emit = defineEmits(['close', 'done'])

const notifications = useNotificationStore()

const form = reactive({ vehicle_id: '', driver_id: '', notes: '' })
const errors = ref({})
const formError = ref('')
const saving = ref(false)
const loadingOptions = ref(false)
const vehicleItems = ref([])
const driverItems = ref([])
const conflicts = ref([])

// "Own vehicle" assigns a vehicle and driver; "Join a shared ride" adds the request to a shareable
// trip going the same way on the same day (seats permitting).
const mode = ref('own')
const sharedRides = ref([])
const loadingShared = ref(false)
const shared = reactive({ trip_id: '', route_stop_id: '', leg: '' })

const LEG_LABELS = { both: 'Going and return', going: 'Going only', return: 'Return only' }
const modeOptions = computed(() => [
  { value: 'own', label: 'Own vehicle' },
  { value: 'shared', label: `Join a shared ride${sharedRides.value.length ? ` (${sharedRides.value.length})` : ''}` },
])
const selectedRide = computed(() => sharedRides.value.find((ride) => ride.trip_id === shared.trip_id) ?? null)
const stopOptions = computed(() =>
  (selectedRide.value?.stops ?? []).map((stop) => ({
    value: stop.id,
    label: `${stop.stop_order}. ${stop.name}${stop.id === selectedRide.value.suggested_stop_id ? ' (matches the destination)' : ''}`,
  })),
)
const legOptions = computed(() =>
  (selectedRide.value?.available_legs ?? []).map((leg) => ({ value: leg, label: LEG_LABELS[leg] ?? leg })),
)

function pickRide(ride) {
  shared.trip_id = ride.trip_id
  shared.route_stop_id = ride.suggested_stop_id ?? ''
  shared.leg = ride.available_legs[0] ?? ''
}

async function loadSharedRides() {
  const request = props.request
  if (!request) return
  loadingShared.value = true
  try {
    sharedRides.value = unwrap(await api.get(`/vehicle-requests/${request.id}/shared-rides`))
  } catch {
    sharedRides.value = []
  } finally {
    loadingShared.value = false
  }
}

function seatsText(value) {
  return value === null || value === undefined ? '—' : String(value)
}

const vehicleOptions = computed(() => vehicleAvailabilityOptions(vehicleItems.value))
const driverOptions = computed(() => availabilityOptions(driverItems.value))
const capacityWarning = computed(() => {
  const vehicle = vehicleItems.value.find((item) => String(item.id) === String(form.vehicle_id))
  const passengerCount = props.request?.passenger_count ?? props.request?.number_of_passengers
  return seatingCapacityWarning(passengerCount, vehicle?.capacity)
})

function placeholderFor(items, noun) {
  if (loadingOptions.value) return 'Checking availability...'
  if (items.length && items.every((item) => item.available === false)) {
    return `No ${noun} is available on these dates`
  }
  return `Select ${noun}`
}

const vehiclePlaceholder = computed(() => placeholderFor(vehicleItems.value, 'vehicle'))
const driverPlaceholder = computed(() => placeholderFor(driverItems.value, 'driver'))

// Load the vehicles and drivers for the dates of this request.
async function loadOptions() {
  const request = props.request
  if (!request) return

  loadingOptions.value = true
  try {
    const data = unwrap(
      await api.get('/allocation-options', {
        params: {
          start_date: request.trip_date,
          end_date: request.trip_end_date || request.trip_date,
          start_time: String(request.departure_time || '').slice(0, 5),
          end_time: String(request.return_time || request.estimated_return_time || '').slice(0, 5),
          passengers: request.passenger_count || request.number_of_passengers || undefined,
        },
      }),
    )
    vehicleItems.value = data.vehicles
    driverItems.value = data.drivers
  } catch (error) {
    formError.value = errorMessage(error, 'Unable to load vehicles and drivers.')
  } finally {
    loadingOptions.value = false
  }
}

// Start with an empty form each time a request is picked.
watch(
  () => props.request,
  (request) => {
    Object.assign(form, { vehicle_id: '', driver_id: '', notes: '' })
    errors.value = {}
    formError.value = ''
    conflicts.value = []
    vehicleItems.value = []
    driverItems.value = []
    mode.value = 'own'
    sharedRides.value = []
    Object.assign(shared, { trip_id: '', route_stop_id: '', leg: '' })

    if (request) {
      loadOptions()
      loadSharedRides()
    }
  },
)

async function save() {
  errors.value = {}
  formError.value = ''
  if (mode.value === 'shared') return saveShared()

  const problems = {}
  if (!form.vehicle_id) problems.vehicle_id = 'Please select a vehicle.'
  if (!form.driver_id) problems.driver_id = 'Please select a driver.'

  if (Object.keys(problems).length) {
    errors.value = problems
    return
  }

  saving.value = true
  try {
    await api.post('/allocations', {
      vehicle_request_id: props.request.id,
      vehicle_id: Number(form.vehicle_id),
      driver_id: Number(form.driver_id),
      notes: form.notes || null,
      // The backend approves the request and saves the assignment together.
      approve_request: props.approveRequest,
    })
    notifications.refresh()
    emit('done')
  } catch (error) {
    // The vehicle, the driver or both were booked by someone else in the meantime.
    const found = conflictOf(error)
    if (found) {
      conflicts.value = found
      return
    }

    errors.value = validationErrors(error)
    formError.value =
      errors.value.vehicle_request_id ??
      (Object.keys(errors.value).length
        ? ''
        : errorMessage(error, props.approveRequest ? 'Unable to approve and assign this request.' : 'Unable to allocate this approved request.'))
  } finally {
    saving.value = false
  }
}

// Adds the request to the chosen shared trip; a pending request is approved in the same step.
async function saveShared() {
  const problems = {}
  if (!shared.trip_id) problems.trip_id = 'Choose a shared trip.'
  if (!shared.route_stop_id) problems.route_stop_id = 'Choose where the passengers get off.'
  if (!shared.leg) problems.leg = 'Choose which leg they ride.'
  if (Object.keys(problems).length) {
    errors.value = problems
    return
  }

  saving.value = true
  try {
    await api.post(`/trips/${shared.trip_id}/riders`, {
      vehicle_request_id: props.request.id,
      route_stop_id: Number(shared.route_stop_id),
      leg: shared.leg,
    })
    notifications.refresh()
    emit('done')
  } catch (error) {
    errors.value = validationErrors(error)
    formError.value = errors.value.trip_id ?? errors.value.vehicle_request_id
      ?? (Object.keys(errors.value).length ? '' : errorMessage(error, 'Unable to add the request to the shared trip.'))
  } finally {
    saving.value = false
  }
}

// After a conflict, clear the choices that caused it and load the lists again.
function closeConflict() {
  if (conflicts.value.some((item) => item.type === 'driver')) form.driver_id = ''
  if (conflicts.value.some((item) => item.type === 'vehicle')) form.vehicle_id = ''
  conflicts.value = []
  loadOptions()
}
</script>

<template>
  <BaseModal
    :open="Boolean(request)"
    :title="approveRequest ? 'Approve and assign' : 'Allocate approved request'"
    :subtitle="request ? `Request #${request.id} — ${request.destination}` : ''"
    @close="emit('close')"
  >
    <div v-if="request" class="flex flex-col gap-4">
      <div class="rounded-card bg-surface p-3 text-small">
        <p class="font-medium text-ink">{{ formatDateRange(request.trip_date, request.trip_end_date) }}</p>
        <p class="mt-1 text-ink-muted">
          Departure {{ formatTime(request.departure_time) }} ·
          {{ passengerText(request.number_of_passengers) }}
        </p>
      </div>

      <p class="rounded-card border-l-4 border-secondary bg-secondary-50 p-3 text-small text-secondary-700">
        <template v-if="approveRequest">
        The request is approved only after you save. If you close this window, it stays pending.
        </template>
        <template v-else>
          This request is already approved. Saving assigns its vehicle and driver and adds it to the trip schedule.
        </template>
      </p>

      <SegmentedControl v-model="mode" :options="modeOptions" label="How this request travels" />

      <template v-if="mode === 'shared'">
        <p v-if="loadingShared" class="text-small text-ink-muted">Looking for shared trips...</p>
        <p v-else-if="!sharedRides.length" class="rounded-card bg-surface p-3 text-small text-ink-muted">
          No shareable trip with free seats covers this date. Trips are marked shareable on the Allocations page.
        </p>
        <ul v-else class="flex max-h-64 flex-col gap-2 overflow-y-auto">
          <li v-for="ride in sharedRides" :key="ride.trip_id">
            <button
              type="button"
              class="w-full rounded-card border p-3 text-left text-small transition"
              :class="shared.trip_id === ride.trip_id ? 'border-primary bg-primary-50' : 'border-line hover:bg-neutral-50'"
              @click="pickRide(ride)"
            >
              <span class="block font-medium text-ink">{{ ride.route }} → {{ ride.farthest_stop }}</span>
              <span class="block text-ink-muted">
                Trip #{{ ride.trip_id }} · {{ ride.requester }} · {{ formatDateRange(ride.trip_date, ride.trip_end_date) }}
                · leaves {{ formatTime(ride.departure_time) }}
              </span>
              <span class="block text-ink-muted">
                {{ ride.vehicle }} · {{ ride.driver }} · seats left: {{ seatsText(ride.seats_left.going) }} going,
                {{ seatsText(ride.seats_left.return) }} return
                <template v-if="ride.back_on_campus"> · driver is back on campus (pickup run)</template>
              </span>
            </button>
          </li>
        </ul>
        <p v-if="errors.trip_id" class="text-small text-red-700">{{ errors.trip_id }}</p>

        <template v-if="selectedRide">
          <BaseSelect
            v-model="shared.route_stop_id"
            label="Passengers get off at"
            :options="stopOptions"
            placeholder="Select stop"
            :error="errors.route_stop_id"
            required
          />
          <BaseSelect
            v-model="shared.leg"
            label="Rides"
            :options="legOptions"
            placeholder="Select leg"
            :error="errors.leg"
            required
          />
        </template>
      </template>

      <template v-else>
      <BaseSelect
        v-model="form.vehicle_id"
        label="Vehicle"
        :options="vehicleOptions"
        :placeholder="vehiclePlaceholder"
        :error="errors.vehicle_id"
        required
      />

      <p
        v-if="capacityWarning"
        role="status"
        class="rounded-card border-l-4 border-amber-400 bg-amber-50 p-3 text-small text-amber-900"
      >
        {{ capacityWarning }}
      </p>

      <BaseSelect
        v-model="form.driver_id"
        label="Driver"
        :options="driverOptions"
        :placeholder="driverPlaceholder"
        :error="errors.driver_id"
        required
      />
      </template>

      <BaseTextarea
        v-if="mode === 'own'"
        v-model="form.notes"
        label="Notes"
        placeholder="Notes (optional)"
        :error="errors.notes"
      />

      <p v-if="formError" class="rounded-card bg-red-50 p-3 text-small font-medium text-red-700">
        {{ formError }}
      </p>
    </div>

    <template #footer>
      <BaseButton variant="outline" @click="emit('close')">Cancel</BaseButton>
      <BaseButton :loading="saving" :disabled="mode === 'own' ? loadingOptions : !selectedRide" @click="save">
        <template v-if="mode === 'shared'">{{ approveRequest ? 'Approve and add to trip' : 'Add to shared trip' }}</template>
        <template v-else>{{ approveRequest ? 'Approve and assign' : 'Allocate trip' }}</template>
      </BaseButton>
    </template>
  </BaseModal>

  <ConflictModal :conflicts="conflicts" @close="closeConflict" />
</template>