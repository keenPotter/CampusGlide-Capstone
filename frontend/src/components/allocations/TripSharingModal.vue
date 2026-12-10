<script setup>
import { computed, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import { passengerText } from '@/lib/allocations'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'

// Shared ride settings of one trip (Admins and staff).
// After asking the requester, the trip is marked shareable along a predefined route, up to its
// farthest stop. Other requests are added from their Approve / Allocate window ("Join a shared ride").
// Open when `allocation` is set. Sends `saved` with the updated allocation.
const props = defineProps({
  allocation: { type: Object, default: null },
  canManageRoutes: { type: Boolean, default: false },
})

const emit = defineEmits(['close', 'saved', 'manage-routes'])

const routes = ref([])
const shareable = ref(false)
const routeId = ref('')
const stopId = ref('')
const errors = ref({})
const formError = ref('')
const saving = ref(false)
const loadingRoutes = ref(false)
const riderToRemove = ref(null)
const removing = ref(false)

const sharing = computed(() => props.allocation?.trip?.sharing ?? null)
const riders = computed(() => sharing.value?.riders ?? [])
const editable = computed(() => ['scheduled', 'in_progress'].includes(props.allocation?.status))

const routeOptions = computed(() =>
  routes.value.map((route) => ({ value: route.id, label: route.name })),
)
const stopOptions = computed(() => {
  const route = routes.value.find((item) => String(item.id) === String(routeId.value))
  return (route?.stops ?? []).map((stop) => ({ value: stop.id, label: `${stop.stop_order}. ${stop.name}` }))
})
const capacity = computed(() => props.allocation?.vehicle?.capacity)

async function loadRoutes() {
  loadingRoutes.value = true
  try {
    routes.value = unwrap(await api.get('/routes'))
  } catch (error) {
    formError.value = errorMessage(error, 'Unable to load routes.')
  } finally {
    loadingRoutes.value = false
  }
}

watch(
  () => props.allocation?.id,
  (id) => {
    errors.value = {}
    formError.value = ''
    riderToRemove.value = null
    if (!id) return

    shareable.value = Boolean(sharing.value?.is_shareable)
    routeId.value = sharing.value?.route_id ?? ''
    stopId.value = sharing.value?.route_stop_id ?? ''
    loadRoutes()
  },
  { immediate: true },
)

// Picking another route clears a stop that is not on it.
watch(routeId, () => {
  if (!stopOptions.value.some((option) => String(option.value) === String(stopId.value))) stopId.value = ''
})

defineExpose({ loadRoutes })

async function save() {
  errors.value = {}
  formError.value = ''
  if (shareable.value && !stopId.value) {
    errors.value = { route_stop_id: 'Choose the route and the farthest stop this trip goes to.' }
    return
  }

  saving.value = true
  try {
    const response = await api.patch(`/trips/${props.allocation.trip.id}/sharing`, {
      is_shareable: shareable.value,
      route_stop_id: shareable.value ? Number(stopId.value) : null,
    })
    emit('saved', unwrap(response))
  } catch (error) {
    errors.value = validationErrors(error)
    formError.value = errors.value.is_shareable
      || (Object.keys(errors.value).length ? '' : errorMessage(error, 'Unable to save the sharing settings.'))
  } finally {
    saving.value = false
  }
}

async function removeRider() {
  removing.value = true
  formError.value = ''
  try {
    const response = await api.delete(`/trips/${props.allocation.trip.id}/riders/${riderToRemove.value.id}`)
    riderToRemove.value = null
    emit('saved', unwrap(response), { keepOpen: true })
  } catch (error) {
    formError.value = errorMessage(error, 'Unable to remove the rider.')
    riderToRemove.value = null
  } finally {
    removing.value = false
  }
}

function seatsText(value) {
  if (value === null || value === undefined) return '—'
  return `${value} seat${value === 1 ? '' : 's'}`
}
</script>

<template>
  <BaseModal
    :open="Boolean(allocation)"
    title="Shared ride"
    :subtitle="allocation ? `${allocation.trip?.destination ?? ''} · ${allocation.vehicle?.vehicle_model ?? ''} (${allocation.vehicle?.plate_number ?? ''})` : ''"
    @close="emit('close')"
  >
    <div v-if="allocation" class="flex flex-col gap-4">
      <p class="rounded-card border-l-4 border-secondary bg-secondary-50 p-3 text-small text-secondary-700">
        Ask the requester first. A shareable trip can carry other requests going to a stop on its route,
        while seats are left.
      </p>

      <label class="inline-flex cursor-pointer items-center gap-3 text-small font-medium text-ink">
        <input v-model="shareable" type="checkbox" class="h-4 w-4 accent-primary" :disabled="!editable" />
        The requester agreed to share this vehicle
      </label>

      <template v-if="shareable">
        <BaseSelect
          v-model="routeId"
          label="Route"
          :options="routeOptions"
          :placeholder="loadingRoutes ? 'Loading routes...' : 'Select route'"
          :disabled="!editable"
          required
        />
        <BaseSelect
          v-model="stopId"
          label="Farthest stop of this trip"
          :options="stopOptions"
          placeholder="Select stop"
          :error="errors.route_stop_id"
          :disabled="!editable || !routeId"
          required
        />
        <button
          v-if="canManageRoutes"
          type="button"
          class="self-start text-small font-medium text-primary-700 hover:underline"
          @click="emit('manage-routes')"
        >
          Manage routes
        </button>
      </template>

      <div v-if="sharing?.is_shareable" class="grid grid-cols-2 gap-3">
        <div class="rounded-card bg-surface p-3">
          <p class="text-xs text-ink-muted">Seats left going</p>
          <p class="mt-1 text-small font-semibold text-ink">{{ seatsText(sharing.seats_left?.going) }}</p>
        </div>
        <div class="rounded-card bg-surface p-3">
          <p class="text-xs text-ink-muted">Seats left on the return</p>
          <p class="mt-1 text-small font-semibold text-ink">{{ seatsText(sharing.seats_left?.return) }}</p>
        </div>
        <p class="col-span-2 text-xs text-ink-muted">
          Vehicle capacity: {{ capacity ?? '—' }} ·
          Own passengers: {{ allocation.vehicle_request?.number_of_passengers ?? '—' }}
        </p>
      </div>

      <div v-if="riders.length">
        <p class="mb-2 text-small font-semibold text-ink">Riding along ({{ riders.length }})</p>
        <ul class="divide-y divide-line rounded-card border border-line">
          <li v-for="rider in riders" :key="rider.id" class="flex items-center gap-3 px-4 py-3">
            <div class="min-w-0 flex-1">
              <p class="truncate text-small font-medium text-ink">
                #{{ rider.vehicle_request_id }} · {{ rider.requester ?? '—' }}
              </p>
              <p class="truncate text-xs text-ink-muted">
                Gets off at {{ rider.stop }} · {{ rider.leg_label }} · {{ passengerText(rider.number_of_passengers) }}
              </p>
            </div>
            <BaseButton v-if="editable" size="sm" variant="outline" @click="riderToRemove = rider">Remove</BaseButton>
          </li>
        </ul>
      </div>
      <p v-else-if="sharing?.is_shareable" class="text-small text-ink-muted">
        No riders yet. Add one from a request's Approve or Allocate window ("Join a shared ride").
      </p>

      <p v-if="formError" class="rounded-card bg-red-50 p-3 text-small font-medium text-red-700">{{ formError }}</p>
    </div>

    <template #footer>
      <BaseButton variant="outline" @click="emit('close')">Close</BaseButton>
      <BaseButton v-if="editable" :loading="saving" @click="save">Save</BaseButton>
    </template>
  </BaseModal>

  <BaseModal :open="Boolean(riderToRemove)" title="Remove rider?" @close="riderToRemove = null">
    <p class="text-small text-ink">
      Remove request #{{ riderToRemove?.vehicle_request_id }} ({{ riderToRemove?.requester }}) from this trip?
      It stays approved and goes back to the requests waiting for a vehicle.
    </p>
    <template #footer>
      <BaseButton variant="outline" :disabled="removing" @click="riderToRemove = null">No, go back</BaseButton>
      <BaseButton variant="danger" :loading="removing" @click="removeRider">Yes, remove</BaseButton>
    </template>
  </BaseModal>
</template>
