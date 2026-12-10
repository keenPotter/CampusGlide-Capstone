<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { errorMessage } from '@/lib/api'
import {
  formatDate,
  formatKm,
  fullName,
  MONTH_OPTIONS,
  TRIP_TYPE_DESCRIPTIONS,
  vehicleLabel,
  YEAR_OPTIONS,
} from '@/lib/format'
import { useVehicles } from '@/composables/useVehicles'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LoadError from '@/components/ui/LoadError.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import StatCard from '@/components/ui/StatCard.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import PrintableReport from '@/components/reports/PrintableReport.vue'

// Trip Activity tab of the Reports page.
// Reports shared by other administrators are listed on the Shared With Me page.
// Opening one comes here with its saved filters in the URL (and shared_by for the notice).
const route = useRoute()
const router = useRouter()
const { vehicleOptions, loadVehicles } = useVehicles()

const PAGE_SIZE = 15
const SEARCH_DELAY = 350
const FILTER_KEYS = [
  'search',
  'trip_type',
  'status',
  'vehicle_id',
  'driver_id',
  'month_from',
  'month_to',
  'year_from',
  'year_to',
  'date_from',
  'date_to',
]
const statusOptions = [
  { value: 'scheduled', label: 'Scheduled' },
  { value: 'in_progress', label: 'Ongoing' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
]
const tripTypeOptions = [
  { value: '', label: 'All' },
  { value: 'inclusive', label: TRIP_TYPE_DESCRIPTIONS.inclusive, dot: 'bg-primary' },
  { value: 'exclusive', label: TRIP_TYPE_DESCRIPTIONS.exclusive, dot: 'bg-secondary' },
]

function filtersFromQuery(query) {
  return Object.fromEntries(FILTER_KEYS.map((key) => [key, query[key] ? String(query[key]) : '']))
}

const filters = ref(filtersFromQuery(route.query))
const sharedBy = ref(route.query.shared_by ? String(route.query.shared_by) : '')
const searchText = ref(filters.value.search)

const trips = ref([])
const drivers = ref([])
const driversLoaded = ref(false)
const summary = ref({ total_trips: 0, completed_trips: 0, completed_mileage: 0 })
const pageMeta = ref({ current_page: 1, last_page: 1, total: 0 })
const page = ref(1)
const loading = ref(true)
const loadError = ref('')
const shareSuccess = ref('')
let activeLoad = 0

const driverOptions = computed(() =>
  drivers.value.map((driver) => ({
    value: String(driver.id),
    label: driver.name || fullName(driver),
  })),
)

function requestParams(requestPage = page.value) {
  const params = { page: requestPage, per_page: PAGE_SIZE }
  FILTER_KEYS.forEach((key) => {
    if (filters.value[key]) params[key] = filters.value[key]
  })
  return params
}

async function load() {
  const loadId = ++activeLoad
  loading.value = true
  loadError.value = ''

  try {
    const [reportResponse, driversResponse] = await Promise.all([
      api.get('/trip-reports', { params: requestParams() }),
      driversLoaded.value ? Promise.resolve(null) : api.get('/drivers'),
      loadVehicles(),
    ])

    if (loadId !== activeLoad) return

    trips.value = reportResponse.data?.data ?? []
    summary.value = reportResponse.data?.summary ?? summary.value
    pageMeta.value = reportResponse.data?.meta ?? pageMeta.value
    if (driversResponse) {
      drivers.value = driversResponse.data?.data ?? []
      driversLoaded.value = true
    }
  } catch (error) {
    if (loadId === activeLoad) {
      loadError.value = errorMessage(error, 'Unable to load trip reports.')
    }
  } finally {
    if (loadId === activeLoad) loading.value = false
  }
}

onMounted(load)

// Typing in the search box waits a moment before reloading.
let searchTimer = null
watch(searchText, (value) => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    filters.value.search = value.trim()
  }, SEARCH_DELAY)
})

watch(
  filters,
  () => {
    page.value = 1
    load()
  },
  { deep: true },
)

// Changing a filter by hand leaves the shared report: drop the notice and the URL filters.
function updateFilter(key, value) {
  filters.value[key] = value ?? ''
  if (sharedBy.value || hasQueryFilters()) dismissShared()
}

function hasQueryFilters() {
  return Object.keys(route.query).some((key) => key !== 'tab')
}

function dismissShared() {
  sharedBy.value = ''
  // Older shared reports used a date range, which has no filter box on this page.
  filters.value.date_from = ''
  filters.value.date_to = ''
  // Keep only the open tab in the URL.
  if (hasQueryFilters()) router.replace({ query: route.query.tab ? { tab: route.query.tab } : {} })
}

// Opening another shared report while this page is open.
watch(
  () => route.query,
  (query) => {
    if (!query.shared_by) return
    sharedBy.value = String(query.shared_by)
    filters.value = filtersFromQuery(query)
    searchText.value = filters.value.search
  },
)

function changePage(nextPage) {
  page.value = nextPage
  load()
}

const selectedVehicleLabel = computed(() =>
  vehicleOptions.value.find((option) => option.value === filters.value.vehicle_id)?.label ?? '',
)
const selectedDriverLabel = computed(() =>
  driverOptions.value.find((option) => option.value === filters.value.driver_id)?.label ?? '',
)
</script>

<template>
  <div class="flex flex-col gap-page">
    <!-- This tab's buttons go in the Reports page header. -->
    <Teleport defer to="#report-actions">
      <RefreshButton :loading="loading" label="Refresh trip report" @click="load" />
      <PrintableReport
        kind="trips"
        :filters="requestParams(1)"
        :labels="{ vehicle: selectedVehicleLabel, driver: selectedDriverLabel }"
        :disabled="loading"
        @sent="shareSuccess = $event"
      />
    </Teleport>

    <LoadError :message="loadError" @retry="load" />
    <p
      v-if="shareSuccess"
      class="rounded-card border border-green-200 bg-green-50 p-3 text-small text-green-800"
      role="status"
    >
      {{ shareSuccess }}
    </p>

    <p
      v-if="sharedBy"
      class="flex flex-wrap items-center justify-between gap-2 rounded-card border border-primary-200 bg-primary-50 p-3 text-small text-primary-800"
    >
      <span>Opened report shared by {{ sharedBy }}. Its saved filters are applied below.</span>
      <button type="button" class="font-medium underline" @click="dismissShared">Dismiss</button>
    </p>

    <div class="stat-grid">
      <StatCard label="Trips in results" :value="summary.total_trips" />
      <StatCard label="Completed trips" :value="summary.completed_trips" />
      <StatCard label="Completed mileage" :value="formatKm(summary.completed_mileage)" tone="secondary" />
    </div>

    <!-- Filters: same layout as the other modules. They apply to the totals, list, print view, and shared report. -->
    <BaseCard>
      <div class="flex flex-col gap-3">
        <BaseInput v-model="searchText" type="search" placeholder="Search trips..." @update:model-value="sharedBy && dismissShared()" />
        <SegmentedControl
          :model-value="filters.trip_type"
          :options="tripTypeOptions"
          label="Trip type"
          @update:model-value="updateFilter('trip_type', $event)"
        />
        <div class="filter-grid">
          <BaseSelect :model-value="filters.status" :options="statusOptions" placeholder="All statuses" allow-empty @update:model-value="updateFilter('status', $event)" />
          <BaseSelect :model-value="filters.vehicle_id" :options="vehicleOptions" placeholder="All vehicles" allow-empty @update:model-value="updateFilter('vehicle_id', $event)" />
          <BaseSelect :model-value="filters.driver_id" :options="driverOptions" placeholder="All drivers" allow-empty @update:model-value="updateFilter('driver_id', $event)" />
          <BaseSelect :model-value="filters.month_from" :options="MONTH_OPTIONS" placeholder="Month from" allow-empty @update:model-value="updateFilter('month_from', $event)" />
          <BaseSelect :model-value="filters.month_to" :options="MONTH_OPTIONS" placeholder="Month to" allow-empty @update:model-value="updateFilter('month_to', $event)" />
          <BaseSelect :model-value="filters.year_from" :options="YEAR_OPTIONS" placeholder="Year from" allow-empty @update:model-value="updateFilter('year_from', $event)" />
          <BaseSelect :model-value="filters.year_to" :options="YEAR_OPTIONS" placeholder="Year to" allow-empty @update:model-value="updateFilter('year_to', $event)" />
        </div>
      </div>
    </BaseCard>

    <BaseCard title="Trips" subtitle="Completed mileage only includes trips with a recorded mileage." :padded="false">
      <div v-if="loading" class="flex justify-center p-12" aria-label="Loading trip report">
        <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
      </div>

      <EmptyState
        v-else-if="!trips.length"
        title="No trips found"
        message="Try adjusting the report filters."
      />

      <div v-else>
        <ul class="divide-y divide-line xl:hidden">
          <li v-for="trip in trips" :key="trip.id" class="px-card py-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <p class="break-words font-medium text-ink">{{ trip.destination }}</p>
                <p class="mt-1 break-words text-small text-ink-muted">{{ trip.purpose || '—' }}</p>
              </div>
              <StatusBadge :status="trip.trip_status" class="shrink-0" />
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-x-3 gap-y-3 text-small">
              <div>
                <dt class="text-ink-muted">Trip date</dt>
                <dd class="mt-1">{{ formatDate(trip.trip_date) }}</dd>
              </div>
              <div>
                <dt class="text-ink-muted">Mileage</dt>
                <dd class="mt-1">{{ formatKm(trip.actual_mileage) }}</dd>
              </div>
              <div class="min-w-0">
                <dt class="text-ink-muted">Vehicle</dt>
                <dd class="mt-1 break-words">{{ vehicleLabel(trip.vehicle) }}</dd>
              </div>
              <div class="min-w-0">
                <dt class="text-ink-muted">Driver</dt>
                <dd class="mt-1 break-words">{{ trip.driver?.name || fullName(trip.driver) || '—' }}</dd>
              </div>
              <div class="col-span-2">
                <dt class="text-ink-muted">Actual times</dt>
                <dd class="mt-1 break-words">
                  {{ trip.actual_departure_time || '—' }} – {{ trip.actual_return_time || '—' }}
                </dd>
              </div>
            </dl>
          </li>
        </ul>

        <div class="hidden overflow-x-auto xl:block">
          <table class="w-full min-w-[900px] text-left text-small">
            <thead class="border-b border-line bg-neutral-50 text-ink-muted">
              <tr>
                <th class="px-card py-3 font-medium">Trip date</th>
                <th class="px-card py-3 font-medium">Destination</th>
                <th class="px-card py-3 font-medium">Status</th>
                <th class="px-card py-3 font-medium">Vehicle</th>
                <th class="px-card py-3 font-medium">Driver</th>
                <th class="px-card py-3 font-medium">Actual times</th>
                <th class="px-card py-3 text-right font-medium">Mileage</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-line">
              <tr v-for="trip in trips" :key="trip.id" class="align-top">
                <td class="whitespace-nowrap px-card py-3">{{ formatDate(trip.trip_date) }}</td>
                <td class="px-card py-3">
                  <p class="font-medium text-ink">{{ trip.destination }}</p>
                  <p class="mt-1 text-ink-muted">{{ trip.purpose || '—' }}</p>
                </td>
                <td class="px-card py-3">
                  <StatusBadge :status="trip.trip_status" />
                </td>
                <td class="px-card py-3">{{ vehicleLabel(trip.vehicle) }}</td>
                <td class="px-card py-3">{{ trip.driver?.name || fullName(trip.driver) || '—' }}</td>
                <td class="whitespace-nowrap px-card py-3">
                  {{ trip.actual_departure_time || '—' }} – {{ trip.actual_return_time || '—' }}
                </td>
                <td class="whitespace-nowrap px-card py-3 text-right">{{ formatKm(trip.actual_mileage) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      <PaginationBar v-if="!loading" :meta="pageMeta" @change="changePage" />
    </BaseCard>
  </div>
</template>
