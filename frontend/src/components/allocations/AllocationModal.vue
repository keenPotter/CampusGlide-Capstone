<script setup>
import { computed, reactive, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import { formatDateRange, formatTime, todayIso, TRIP_TYPE_DESCRIPTIONS } from '@/lib/format'
import {
  availabilityOptions,
  conflictOf,
  passengerText,
  seatingCapacityWarning,
  shiftedRange,
  vehicleAvailabilityOptions,
} from '@/lib/allocations'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseTextarea from '@/components/ui/BaseTextarea.vue'
import ConflictModal from '@/components/allocations/ConflictModal.vue'

// Reassigns an existing allocation: vehicle, driver, date and status.
// New allocations are made when a vehicle request is approved (see ApproveAssignModal).
// The window shows the vehicle, driver and date with their current values,
// so the administrator changes only what is needed.
// A reason is required only when the date is changed. The date is locked unless the trip is scheduled.
// The vehicle and driver lists are checked against the trip dates and times.
// When the schedule changes, the lists are loaded again for the new interval.
const props = defineProps({
  open: { type: Boolean, default: false },
  allocation: { type: Object, default: null },
  canChangeDate: { type: Boolean, default: false },
})

const emit = defineEmits(['close', 'saved'])

const statusOptions = [
  { value: 'scheduled', label: 'Scheduled' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'completed', label: 'Completed' },
]

const form = reactive({
  vehicle_id: '',
  driver_id: '',
  trip_date: '',
  reason: '',
  status: '',
  notes: '',
})
const errors = ref({})
const formError = ref('')
const saving = ref(false)
const loadingOptions = ref(false)
const vehicleItems = ref([])
const driverItems = ref([])
// Every conflict found on the last save (vehicle and driver together).
const conflicts = ref([])

const title = computed(() =>
  props.allocation ? `Reassign allocation #${props.allocation.id}` : 'Reassign allocation',
)

// Only a scheduled trip can be moved to another date.
const dateLocked = computed(() => props.allocation?.status !== 'scheduled')

const currentDate = computed(() => props.allocation?.trip?.trip_date ?? '')

const dateChanged = computed(
  () => Boolean(props.allocation) && !dateLocked.value && Boolean(form.trip_date) && form.trip_date !== currentDate.value,
)

const passengerCount = computed(() =>
  props.allocation?.vehicle_request?.passenger_count
    ?? props.allocation?.vehicle_request?.number_of_passengers,
)

// The current vehicle or driver is always in the list.
const vehicleOptions = computed(() => {
  const options = vehicleAvailabilityOptions(vehicleItems.value, passengerCount.value)
  const current = props.allocation?.vehicle

  if (
    current?.id
    && !selectedVehicle.value?.shared_trip
    && !options.some((item) => item.value === current.id)
  ) {
    options.unshift(...vehicleAvailabilityOptions([{ ...current, available: true }], passengerCount.value))
  }

  return options
})

const selectedVehicle = computed(() =>
  vehicleItems.value.find((item) => String(item.id) === String(form.vehicle_id)),
)

const capacityWarning = computed(() => {
  const vehicle = vehicleItems.value.find((item) => String(item.id) === String(form.vehicle_id))
    ?? props.allocation?.vehicle

  return seatingCapacityWarning(
    passengerCount.value,
    vehicle?.capacity,
    vehicle?.shared_trip?.remaining_seats,
  )
})

const driverOptions = computed(() => {
  const options = availabilityOptions(driverItems.value, selectedVehicle.value)
  const current = props.allocation?.driver

  if (current?.id && !options.some((item) => item.value === current.id)) {
    options.unshift({ value: current.id, label: current.name })
  }

  return options
})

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

const conflictHint = computed(() =>
  dateChanged.value ? 'Please choose another date, vehicle or driver.' : '',
)

// Loads vehicles and drivers with maintenance, admin-set blocks, and trip-time conflicts.
async function loadOptions() {
  const current = props.allocation
  if (!current?.trip?.id) return

  const start = form.trip_date || current.trip.trip_date
  const range = shiftedRange(current.trip.trip_date, current.trip.trip_end_date, start)

  loadingOptions.value = true
  try {
    const data = unwrap(
      await api.get('/allocation-options', {
        params: {
          start_date: range.start,
          end_date: range.end,
          start_time: String(current.trip.departure_time || '').slice(0, 5) || undefined,
          end_time: String(current.trip.estimated_return_time || '').slice(0, 5) || undefined,
          ignore_trip_id: current.trip.id,
          trip_type: current.vehicle_request?.trip_type,
          destination: current.trip.destination || current.vehicle_request?.destination,
          passengers: passengerCount.value,
        },
      }),
    )
    vehicleItems.value = data.vehicles
    driverItems.value = data.drivers

    const selected = vehicleItems.value.find((item) => String(item.id) === String(form.vehicle_id))
    if (selected?.shared_trip) {
      form.driver_id = String(selected.shared_trip.driver_id)
    } else {
      const currentDriver = driverItems.value.find((item) => String(item.id) === String(form.driver_id))
      if (currentDriver?.shared_trip) form.driver_id = ''
    }

    // A choice that is no longer available on the new dates is cleared.
    const blocked = (items, id) => items.some((item) => String(item.id) === String(id) && item.available === false)
    if (blocked(vehicleItems.value, form.vehicle_id)) form.vehicle_id = ''
    if (blocked(driverItems.value, form.driver_id)) form.driver_id = ''
  } catch (error) {
    formError.value = errorMessage(error, 'Unable to load vehicles and drivers.')
  } finally {
    loadingOptions.value = false
  }
}

// Start fresh each time the window opens.
watch(
  () => props.open,
  (open) => {
    if (!open) return

    errors.value = {}
    formError.value = ''
    conflicts.value = []
    vehicleItems.value = []
    driverItems.value = []

    const current = props.allocation
    Object.assign(form, {
      vehicle_id: current?.vehicle?.id ?? '',
      driver_id: current?.driver?.id ?? '',
      trip_date: current?.trip?.trip_date ?? '',
      reason: '',
      status: current?.status ?? '',
      notes: current?.notes ?? '',
    })

    loadOptions()
  },
)

// Check the vehicles and drivers again when another date is picked.
watch(
  () => form.trip_date,
  (value, previous) => {
    if (props.open && value && previous && !dateLocked.value) loadOptions()
  },
)

async function save() {
  if (!props.allocation) return

  errors.value = {}
  formError.value = ''

  const vehicleId = Number(form.vehicle_id) || null
  const driverId = Number(form.driver_id) || null

  const problems = {}
  if (!vehicleId) problems.vehicle_id = 'Please select a vehicle.'
  if (!driverId) problems.driver_id = 'Please select a driver.'
  if (dateChanged.value && !form.reason.trim()) problems.reason = 'Please give a reason for changing the date.'

  if (Object.keys(problems).length) {
    errors.value = problems
    return
  }

  saving.value = true
  try {
    await api.put(`/allocations/${props.allocation.id}`, {
      vehicle_id: vehicleId,
      driver_id: driverId,
      status: form.status || undefined,
      notes: form.notes || null,
      // The date and the reason are sent only when the date was changed.
      new_date: dateChanged.value ? form.trip_date : undefined,
      reason: dateChanged.value ? form.reason.trim() : undefined,
    })
    emit('saved')
  } catch (error) {
    // The vehicle, the driver or both are already booked on those dates.
    const found = conflictOf(error)
    if (found) {
      conflicts.value = found
      return
    }

    errors.value = validationErrors(error)
    if (!Object.keys(errors.value).length) {
      formError.value = errorMessage(error, 'Unable to save this allocation.')
    }
  } finally {
    saving.value = false
  }
}

// After a conflict, clear every choice that caused it so a new one is picked.
// When the date was changed, nothing is cleared, because the date may be the cause.
function closeConflict() {
  if (!dateChanged.value) {
    if (conflicts.value.some((item) => item.type === 'driver')) form.driver_id = ''
    if (conflicts.value.some((item) => item.type === 'vehicle')) form.vehicle_id = ''
  }
  conflicts.value = []
  loadOptions()
}
</script>

<template>
  <BaseModal :open="open" :title="title" @close="emit('close')">
    <div class="flex flex-col gap-4">
      <div v-if="allocation" class="rounded-card bg-surface p-3 text-small">
        <p class="font-medium text-ink">
          Request #{{ allocation.vehicle_request?.id }} · {{ allocation.trip?.destination || 'Destination not specified' }}
        </p>
        <p class="mt-1 text-ink-muted">
          {{ TRIP_TYPE_DESCRIPTIONS[allocation.vehicle_request?.trip_type] || 'Trip type not specified' }} ·
          {{ passengerText(allocation.vehicle_request?.number_of_passengers) }}
        </p>
        <p class="mt-1 text-ink-muted">
          {{ formatDateRange(allocation.trip?.trip_date, allocation.trip?.trip_end_date) }} ·
          Departure {{ formatTime(allocation.trip?.departure_time) }}
        </p>
      </div>

      <BaseSelect
        v-model="form.vehicle_id"
        label="Vehicle"
        :options="vehicleOptions"
        :placeholder="loadingOptions ? 'Checking availability...' : 'Select vehicle'"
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
        :placeholder="loadingOptions ? 'Checking availability...' : 'Select driver'"
        :error="errors.driver_id"
        required
      />

      <BaseInput
        v-model="form.trip_date"
        label="Trip date"
        type="date"
        :min="todayIso()"
        :disabled="dateLocked || !canChangeDate"
        :hint="dateLocked
          ? 'The date is locked. Only scheduled trips can be moved to another date.'
          : (!canChangeDate ? 'Only Admins can approve trip date changes.' : '')"
        :error="errors.new_date"
      />

      <BaseTextarea
        v-if="dateChanged"
        v-model="form.reason"
        label="Reason for changing the date"
        placeholder="Why does the date need to change?"
        :error="errors.reason"
        required
      />

      <BaseSelect
        v-model="form.status"
        label="Trip status"
        :options="statusOptions"
        placeholder="Unchanged"
        allow-empty
        :error="errors.status"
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
      <BaseButton :loading="saving" :disabled="loadingOptions" @click="save">Save</BaseButton>
    </template>
  </BaseModal>

  <ConflictModal :conflicts="conflicts" :hint="conflictHint" @close="closeConflict" />
</template>