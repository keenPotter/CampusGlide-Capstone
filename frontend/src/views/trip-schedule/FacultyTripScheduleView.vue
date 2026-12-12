<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import api, { errorMessage } from '@/lib/api'
import { formatDate, formatTime, MONTH_OPTIONS, STATUS_LABELS, TRIP_TYPE_DESCRIPTIONS, YEAR_OPTIONS } from '@/lib/format'
import { useToast } from '@/composables/useToast'
import { driverContact, driverName, getTripStartDate, vehicleName } from '@/lib/trips'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import LoadError from '@/components/ui/LoadError.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import TripModificationModal from '@/components/allocations/TripModificationModal.vue'
import DriverStatusPanel from '@/components/trip-schedule/DriverStatusPanel.vue'

const toast = useToast()
const auth = useAuthStore()
const trips = ref([])
const paginationMeta = ref({ current_page: 1, last_page: 1, total: 0 })
const loading = ref(true)
const loadError = ref('')
const search = ref('')
const status = ref('')
const tripType = ref('')
const month = ref('')
const year = ref('')
const monthFrom = ref('')
const monthTo = ref('')
const yearFrom = ref('')
const yearTo = ref('')
const page = ref(1)
const tripTypeCounts = ref({ all: 0, inclusive: 0, exclusive: 0 })
const tripTypeCountsSequence = ref(0)
const selectedTrip = ref(null)
let statusRefreshTimer

const statusOptions = [
  { value: 'scheduled', label: STATUS_LABELS.scheduled },
  { value: 'in_progress', label: 'Ongoing' },
  { value: 'completed', label: STATUS_LABELS.completed },
]

// How a driver records a trip, shown at the top of My Trips.
const DRIVER_STEPS = ['Departed campus', 'Arrived at destination', 'Trip finished']

const tripTypeOptions = computed(() => [
  { value: '', label: `All (${tripTypeCounts.value.all})` },
  {
    value: 'inclusive',
    label: `${TRIP_TYPE_DESCRIPTIONS.inclusive} (${tripTypeCounts.value.inclusive})`,
    dot: 'bg-primary',
  },
  {
    value: 'exclusive',
    label: `${TRIP_TYPE_DESCRIPTIONS.exclusive} (${tripTypeCounts.value.exclusive})`,
    dot: 'bg-secondary',
  },
])

// The server sorts by what needs attention: ongoing, then upcoming (soonest first), then completed.
const pageTrips = computed(() => trips.value)

watch(search, (_, __, onCleanup) => {
  page.value = 1
  const timeout = setTimeout(() => {
    fetchTrips()
    fetchTripTypeCounts()
  }, 250)
  onCleanup(() => clearTimeout(timeout))
})

watch([status, month, year, monthFrom, monthTo, yearFrom, yearTo], () => {
  page.value = 1
  fetchTrips()
  fetchTripTypeCounts()
})

watch(tripType, () => {
  page.value = 1
  fetchTrips()
})

async function fetchTrips() {
  loading.value = true
  loadError.value = ''

  try {
    const response = await api.get('/my-trips', {
      params: {
        page: page.value,
        status: status.value || undefined,
        trip_type: tripType.value || undefined,
        month: month.value || undefined,
        year: year.value || undefined,
        month_from: monthFrom.value || undefined,
        month_to: monthTo.value || undefined,
        year_from: yearFrom.value || undefined,
        year_to: yearTo.value || undefined,
        search: search.value.trim() || undefined,
      },
    })
    trips.value = response.data?.data ?? []
    paginationMeta.value = response.data?.meta ?? paginationMeta.value
  } catch (error) {
    loadError.value = errorMessage(error, 'Unable to load your trip schedule.')
  } finally {
    loading.value = false
  }
}

async function fetchTripTypeCounts() {
  const sequence = ++tripTypeCountsSequence.value
  const params = {
    status: status.value || undefined,
    month: month.value || undefined,
    year: year.value || undefined,
    month_from: monthFrom.value || undefined,
    month_to: monthTo.value || undefined,
    year_from: yearFrom.value || undefined,
    year_to: yearTo.value || undefined,
    search: search.value.trim() || undefined,
    page: 1,
  }

  try {
    const responses = await Promise.all(
      ['', 'inclusive', 'exclusive'].map((value) =>
        api.get('/my-trips', {
          params: { ...params, trip_type: value || undefined },
        }),
      ),
    )
    if (sequence !== tripTypeCountsSequence.value) return

    const total = (response) => Number(response.data?.meta?.total ?? response.data?.data?.length ?? 0)
    tripTypeCounts.value = {
      all: total(responses[0]),
      inclusive: total(responses[1]),
      exclusive: total(responses[2]),
    }
  } catch (error) {
    if (sequence === tripTypeCountsSequence.value) {
      toast.error(errorMessage(error, 'Unable to load trip type counts.'))
    }
  }
}

onMounted(() => {
  fetchTrips()
  fetchTripTypeCounts()
  statusRefreshTimer = window.setInterval(() => {
    if (document.visibilityState === 'hidden' || loading.value) return
    fetchTrips()
    fetchTripTypeCounts()
  }, 60_000)
})

onBeforeUnmount(() => {
  if (statusRefreshTimer) window.clearInterval(statusRefreshTimer)
})

function changePage(value) {
  page.value = value
  fetchTrips()
}

function canModifyTrip(trip) {
  return auth.isFaculty && !['in_progress', 'completed'].includes(trip.trip_status)
}

function openTripModification(trip) {
  selectedTrip.value = trip
}

// A status update returns the refreshed trip; a finished trip may leave the current filter.
function onStatusUpdated(updated) {
  trips.value = trips.value.map((trip) => (trip.id === updated.id ? { ...trip, ...updated } : trip))
}

async function onTripSaved(message) {
  selectedTrip.value = null
  toast.success(message)
  await fetchTrips()
}
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">{{ auth.isDriver ? 'My Trips' : 'My Trip Schedule' }}</h1>
        <p class="mt-1 text-small text-ink-muted">
          {{ auth.isDriver ? 'View trips assigned to you.' : 'View trips from your requests.' }}
        </p>
      </div>
      <div class="page-actions">
        <RefreshButton :loading="loading" label="Refresh my trips" @click="fetchTrips" />
      </div>
    </div>

    <!-- Drivers: how recording a trip works, in one glance. -->
    <BaseCard v-if="auth.isDriver">
      <p class="text-small font-semibold text-ink">How to record a trip</p>
      <ol class="mt-2 flex flex-wrap items-center gap-2 text-small">
        <template v-for="(step, index) in DRIVER_STEPS" :key="step">
          <li class="flex items-center gap-2">
            <span class="inline-flex h-6 w-6 items-center justify-center rounded-full bg-primary-50 text-xs font-semibold text-primary-700">
              {{ index + 1 }}
            </span>
            <span class="font-medium text-ink">{{ step }}</span>
          </li>
          <li v-if="index < DRIVER_STEPS.length - 1" class="text-ink-muted" aria-hidden="true">→</li>
        </template>
      </ol>
      <p class="mt-2 text-small text-ink-muted">
        Each trip below has its own <span class="font-medium text-ink">Trip progress</span>. The button for the next step
        appears there on the trip day. After you arrive you can also choose
        <span class="font-medium text-ink">Staying with passengers</span> (multi-day trips) or
        <span class="font-medium text-ink">Returning to campus</span> (come back and pick the passengers up later).
        Until that pickup you are free, and the trip shows a <span class="font-medium text-ink">Free window</span>
        with any other trips booked for you in that time.
      </p>
    </BaseCard>

    <BaseCard>
      <div class="flex flex-col gap-3">
        <BaseInput v-model="search" type="search" placeholder="Search trips..." />
        <SegmentedControl
          :model-value="tripType"
          :options="tripTypeOptions"
          label="Trip type"
          @update:model-value="tripType = $event"
        />
        <div class="filter-grid">
          <BaseSelect v-model="status" :options="statusOptions" placeholder="All statuses" allow-empty />
          <BaseSelect v-model="monthFrom" :options="MONTH_OPTIONS" placeholder="Month from" allow-empty />
          <BaseSelect v-model="monthTo" :options="MONTH_OPTIONS" placeholder="Month to" allow-empty />
          <BaseSelect v-model="yearFrom" :options="YEAR_OPTIONS" placeholder="Year from" allow-empty />
          <BaseSelect v-model="yearTo" :options="YEAR_OPTIONS" placeholder="Year to" allow-empty />
        </div>
      </div>
    </BaseCard>

    <p v-if="!loading && !loadError && paginationMeta.total" class="text-small text-ink-muted">
      {{ paginationMeta.total }} {{ paginationMeta.total === 1 ? 'trip' : 'trips' }} · ongoing first, then upcoming
      (soonest first), then completed
    </p>

    <div>
      <div v-if="loading" class="flex justify-center p-12" aria-label="Loading your trips">
        <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
      </div>

      <LoadError v-else-if="loadError" :message="loadError" @retry="fetchTrips" />

      <EmptyState
        v-else-if="!loadError && !paginationMeta.total"
        title="No trips found"
        :message="auth.isDriver
          ? 'Trips assigned to you will appear here.'
          : 'Trips connected to your vehicle requests will appear here once scheduled.'"
      />

      <!-- One card per trip, so its progress clearly belongs to it. -->
      <ul v-else-if="!loadError" class="flex flex-col gap-page">
        <li
          v-for="trip in pageTrips"
          :key="trip.id"
          class="flex flex-col gap-3 rounded-card border bg-white p-card shadow-sm"
          :class="trip.trip_status === 'in_progress' ? 'border-secondary ring-1 ring-secondary' : 'border-line'"
        >
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h2 class="text-body font-semibold text-ink">
                {{ trip.destination || 'Destination not specified' }}
              </h2>
              <p class="mt-1 text-small text-ink-muted">
                {{ formatDate(getTripStartDate(trip)) }}
              </p>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2">
              <span
                class="inline-flex items-center whitespace-nowrap rounded-full px-2.5 py-1 text-small font-medium ring-1 ring-inset"
                :class="trip.vehicle_request?.booking_source === 'on_site'
                  ? 'bg-secondary-50 text-secondary-700 ring-secondary-200'
                  : 'bg-neutral-100 text-ink-muted ring-line'"
              >
                {{ trip.vehicle_request?.booking_source === 'on_site' ? 'On-Site' : 'Online' }}
              </span>
              <StatusBadge
                :status="trip.trip_status || 'scheduled'"
                :label="trip.trip_status === 'in_progress' ? 'Ongoing' : undefined"
              />
              <span
                v-if="trip.modification_pending"
                class="inline-flex items-center whitespace-nowrap rounded-full bg-amber-100 px-2.5 py-1 text-small font-medium text-amber-800 ring-1 ring-inset ring-amber-300"
              >
                Date Change Pending
              </span>
            </div>
          </div>

          <p v-if="trip.purpose" class="text-small text-ink-muted">
            {{ trip.purpose }}
          </p>

          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div class="rounded-card bg-surface p-3">
              <p class="text-xs text-ink-muted">Departure</p>
              <p class="mt-1 text-small font-medium text-ink">
                {{ formatTime(trip.departure_time) }}
              </p>
              <p class="mt-2 text-xs text-ink-muted">Estimated return</p>
              <p class="mt-1 text-small font-medium text-ink">
                {{ formatTime(trip.estimated_return_time) }}
              </p>
            </div>

            <div class="rounded-card bg-surface p-3">
              <p class="text-xs text-ink-muted">Assigned vehicle</p>
              <p class="mt-1 text-small font-medium text-ink">
                {{ trip.vehicle ? vehicleName(trip) : 'Not assigned' }}
              </p>
              <p class="mt-2 text-xs text-ink-muted">Driver</p>
              <p class="mt-1 text-small font-medium text-ink">
                {{ trip.driver ? driverName(trip) : 'Not assigned' }}
              </p>
              <p v-if="trip.driver && driverContact(trip) !== '—'" class="mt-1 text-xs text-ink-muted">
                Contact: {{ driverContact(trip) }}
              </p>
            </div>
          </div>
          <!-- Shared ride: other requests riding along, where they get off, and on which leg. -->
          <div
            v-if="trip.sharing?.is_shareable"
            class="rounded-card border border-primary-200 bg-primary-50/50 p-3 text-small"
          >
            <p class="flex flex-wrap items-center gap-2">
              <span class="font-medium text-primary-800">Shared ride</span>
              <span class="text-ink-muted">
                {{ trip.sharing.route }} → {{ trip.sharing.farthest_stop }}
                · {{ trip.sharing.seats_left?.going ?? '—' }} seats left going,
                {{ trip.sharing.seats_left?.return ?? '—' }} on the return
              </span>
            </p>
            <ul v-if="trip.sharing.riders?.length" class="mt-2 flex flex-col gap-1">
              <li v-for="rider in trip.sharing.riders" :key="rider.id" class="flex flex-wrap items-center gap-x-2">
                <span class="font-medium text-ink">{{ rider.requester }}</span>
                <span v-if="rider.requester_id === auth.user?.id" class="text-xs text-primary-700">(your request)</span>
                <span class="text-ink-muted">
                  gets off at {{ rider.stop }} · {{ rider.number_of_passengers }}
                  {{ rider.number_of_passengers === 1 ? 'passenger' : 'passengers' }}
                </span>
                <span class="rounded-full bg-white px-2 py-0.5 text-xs font-medium text-primary-700 ring-1 ring-inset ring-primary-200">
                  {{ rider.leg_label }}
                </span>
              </li>
            </ul>
            <p v-else class="mt-1 text-xs text-ink-muted">No other requests are riding along yet.</p>
          </div>

          <!-- Drivers record each step here; faculty see the driver's latest step. -->
          <DriverStatusPanel
            v-if="auth.isDriver || trip.driver_status"
            :trip="trip"
            :can-update="auth.isDriver"
            :compact="!auth.isDriver"
            @updated="onStatusUpdated"
          />
          <div v-if="canModifyTrip(trip)" class="flex justify-end">
            <BaseButton
              size="sm"
              variant="outline"
              :disabled="Boolean(trip.modification_pending)"
              @click="openTripModification(trip)"
            >
              {{
                trip.modification_pending
                  ? 'Date Change Pending'
                  : trip.vehicle_request?.status === 'approved'
                    ? 'Request Date Change'
                    : 'Edit Trip'
              }}
            </BaseButton>
          </div>
        </li>
      </ul>
      <PaginationBar v-if="!loading" :meta="paginationMeta" @change="changePage" />
    </div>
    <TripModificationModal
      :trip="selectedTrip"
      @close="selectedTrip = null"
      @saved="onTripSaved"
    />
  </div>
</template>