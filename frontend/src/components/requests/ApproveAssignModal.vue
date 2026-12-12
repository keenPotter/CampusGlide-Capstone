<script setup>
import { computed, reactive, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import { formatDateRange, formatTime, TRIP_TYPE_DESCRIPTIONS } from '@/lib/format'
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
import ConflictModal from '@/components/allocations/ConflictModal.vue'

// Assigns a vehicle and driver to a request; approval is optional for existing Admin workflows.
// The modal is open when `request` is set. `done` is sent after it was saved.
// The request is approved only when the administrator saves.
// If the window is closed without saving, the request stays pending.
// Vehicles and drivers that are unavailable during the trip cannot be picked.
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

const passengerCount = computed(() =>
  props.request?.passenger_count ?? props.request?.number_of_passengers,
)
const vehicleOptions = computed(() =>
  vehicleAvailabilityOptions(vehicleItems.value, passengerCount.value),
)
const selectedVehicle = computed(() =>
  vehicleItems.value.find((item) => String(item.id) === String(form.vehicle_id)),
)
const driverOptions = computed(() => availabilityOptions(driverItems.value, selectedVehicle.value))
const capacityWarning = computed(() => {
  const vehicle = vehicleItems.value.find((item) => String(item.id) === String(form.vehicle_id))
  return seatingCapacityWarning(
    passengerCount.value,
    vehicle?.capacity,
    vehicle?.shared_trip?.remaining_seats,
  )
})

function placeholderFor(items, noun) {
  if (loadingOptions.value) return 'Checking availability...'
  if (items.length && items.every((item) => item.available === false || item.disabled)) {
    return `No ${noun} is available on these dates`
  }
  return `Select ${noun}`
}

const vehiclePlaceholder = computed(() => placeholderFor(vehicleItems.value, 'vehicle'))
const driverPlaceholder = computed(() => placeholderFor(driverOptions.value, 'driver'))

watch(
  () => form.vehicle_id,
  (id) => {
    const vehicle = vehicleItems.value.find((item) => String(item.id) === String(id))
    if (vehicle?.shared_trip) {
      form.driver_id = String(vehicle.shared_trip.driver_id)
      return
    }

    const currentDriver = driverItems.value.find((item) => String(item.id) === String(form.driver_id))
    if (currentDriver?.shared_trip) form.driver_id = ''
  },
)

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
          trip_type: request.trip_type,
          destination: request.destination,
          passengers: passengerCount.value,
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
    if (request) {
      loadOptions()
    }
  },
)

async function save() {
  errors.value = {}
  formError.value = ''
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
          {{ TRIP_TYPE_DESCRIPTIONS[request.trip_type] || 'Trip type not specified' }} ·
          {{ passengerText(request.number_of_passengers) }} · Departure {{ formatTime(request.departure_time) }}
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

      <BaseSelect
        v-model="form.vehicle_id"
        label="Vehicle"
        :options="vehicleOptions"
        rich-options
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
        rich-options
        :placeholder="driverPlaceholder"
        :error="errors.driver_id"
        required
      />
      <BaseTextarea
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
      <BaseButton :loading="saving" :disabled="loadingOptions" @click="save">
        {{ approveRequest ? 'Approve and assign' : 'Allocate trip' }}
      </BaseButton>
    </template>
  </BaseModal>

  <ConflictModal :conflicts="conflicts" @close="closeConflict" />
</template>