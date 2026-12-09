<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import api, { errorMessage } from '@/lib/api'
import { formatDate, formatDateTime, formatKm, fullName } from '@/lib/format'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LoadError from '@/components/ui/LoadError.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import ConfirmInboxRemovalModal from '@/components/ui/ConfirmInboxRemovalModal.vue'
import PrintableTripReport from '@/components/reports/PrintableTripReport.vue'

const PAGE_SIZE = 15
const statusOptions = [
  { value: 'scheduled', label: 'Scheduled' },
  { value: 'in_progress', label: 'In progress' },
  { value: 'completed', label: 'Completed' },
  { value: 'cancelled', label: 'Cancelled' },
]

const trips = ref([])
const vehicles = ref([])
const drivers = ref([])
const sharedReports = ref([])
const sharedReportsMeta = ref({ current_page: 1, last_page: 1, total: 0 })
const vehiclesLoaded = ref(false)
const driversLoaded = ref(false)
const summary = ref({ total_trips: 0, completed_trips: 0, completed_mileage: 0 })
const pageMeta = ref({ current_page: 1, last_page: 1, total: 0 })
const dateFrom = ref('')
const dateTo = ref('')
const status = ref('')
const vehicleId = ref('')
const driverId = ref('')
const page = ref(1)
const loading = ref(true)
const loadError = ref('')
const shareLoadError = ref('')
const shareActionError = ref('')
const shareSuccess = ref('')
const sharesLoading = ref(true)
const shareToRemove = ref(null)
const removingShareId = ref(null)
const activeSharedReport = ref(null)
let activeLoad = 0
let suppressNextFilterLoad = false

const vehicleOptions = computed(() =>
  vehicles.value.map((vehicle) => ({
    value: String(vehicle.id),
    label: `${vehicle.plate_number} · ${vehicle.vehicle_model}`,
  })),
)
const driverOptions = computed(() =>
  drivers.value.map((driver) => ({
    value: String(driver.id),
    label: driver.name || fullName(driver),
  })),
)

function requestParams(requestPage = page.value) {
  return {
    date_from: dateFrom.value || undefined,
    date_to: dateTo.value || undefined,
    status: status.value || undefined,
    vehicle_id: vehicleId.value || undefined,
    driver_id: driverId.value || undefined,
    page: requestPage,
    per_page: PAGE_SIZE,
  }
}

async function load() {
  const loadId = ++activeLoad
  loading.value = true
  loadError.value = ''

  try {
    const [reportResponse, vehiclesResponse, driversResponse] = await Promise.all([
      api.get('/trip-reports', { params: requestParams() }),
      vehiclesLoaded.value ? Promise.resolve(null) : api.get('/vehicles'),
      driversLoaded.value ? Promise.resolve(null) : api.get('/drivers'),
    ])

    if (loadId !== activeLoad) return

    trips.value = reportResponse.data?.data ?? []
    summary.value = reportResponse.data?.summary ?? summary.value
    pageMeta.value = reportResponse.data?.meta ?? pageMeta.value
    if (vehiclesResponse) {
      vehicles.value = vehiclesResponse.data?.data ?? []
      vehiclesLoaded.value = true
    }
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

onMounted(() => {
  load()
  loadSharedReports()
})

watch([dateFrom, dateTo, status, vehicleId, driverId], () => {
  if (suppressNextFilterLoad) {
    suppressNextFilterLoad = false
    return
  }
  activeSharedReport.value = null
  page.value = 1
  load()
})

function changePage(nextPage) {
  page.value = nextPage
  load()
}

async function loadSharedReports(requestedPage = sharedReportsMeta.value.current_page) {
  sharesLoading.value = true
  shareLoadError.value = ''

  try {
    const response = await api.get('/trip-report-shares', {
      params: { page: requestedPage },
    })
    sharedReports.value = response.data?.data ?? []
    sharedReportsMeta.value = response.data?.meta ?? sharedReportsMeta.value
  } catch (error) {
    shareLoadError.value = errorMessage(error, 'Unable to load reports shared with you.')
  } finally {
    sharesLoading.value = false
  }
}

function changeSharedReportsPage(nextPage) {
  loadSharedReports(nextPage)
}

function requestReportRemoval(share) {
  shareToRemove.value = share
  shareActionError.value = ''
}

async function confirmReportRemoval() {
  const share = shareToRemove.value
  if (!share || removingShareId.value !== null) return

  removingShareId.value = share.id
  shareActionError.value = ''

  try {
    await api.delete(`/trip-report-shares/${share.id}`)
    shareToRemove.value = null
    const currentPage = sharedReportsMeta.value.current_page
    const nextPage =
      sharedReports.value.length === 1 && currentPage > 1 ? currentPage - 1 : currentPage
    await loadSharedReports(nextPage)
  } catch (error) {
    shareActionError.value = errorMessage(error, 'Unable to remove the shared report.')
  } finally {
    removingShareId.value = null
  }
}

function openSharedReport(share) {
  const filters = share.filters ?? {}
  suppressNextFilterLoad = true
  dateFrom.value = filters.date_from ?? ''
  dateTo.value = filters.date_to ?? ''
  status.value = filters.status ?? ''
  vehicleId.value = filters.vehicle_id ? String(filters.vehicle_id) : ''
  driverId.value = filters.driver_id ? String(filters.driver_id) : ''
  page.value = 1
  activeSharedReport.value = share

  nextTick(() => {
    if (suppressNextFilterLoad) {
      suppressNextFilterLoad = false
      load()
    }
  })
}

function clearSharedReport() {
  activeSharedReport.value = null
}

const selectedVehicleLabel = computed(() =>
  vehicleOptions.value.find((option) => option.value === vehicleId.value)?.label ?? '',
)
const selectedDriverLabel = computed(() =>
  driverOptions.value.find((option) => option.value === driverId.value)?.label ?? '',
)

const statCards = computed(() => [
  { label: 'Trips in results', value: summary.value.total_trips },
  { label: 'Completed trips', value: summary.value.completed_trips },
  { label: 'Completed mileage', value: formatKm(summary.value.completed_mileage) },
])
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">Trip Activity Report</h1>
        <p class="mt-1 text-small text-ink-muted">
          Review trips, print a report, or send it to another administrator.
        </p>
      </div>
      <div class="page-actions">
        <RefreshButton :loading="loading" label="Refresh report" @click="load" />
        <PrintableTripReport
          :filters="requestParams(1)"
          :vehicle-label="selectedVehicleLabel"
          :driver-label="selectedDriverLabel"
          :disabled="loading"
          @sent="shareSuccess = $event"
        />
      </div>
    </div>

    <LoadError :message="loadError" @retry="load" />
    <p
      v-if="shareSuccess"
      class="rounded-card border border-green-200 bg-green-50 p-3 text-small text-green-800"
      role="status"
    >
      {{ shareSuccess }}
    </p>

    <BaseCard
      title="Reports shared with me"
      subtitle="Open to review or print. Removing a share only hides it from your inbox."
      :padded="false"
    >
      <div v-if="sharesLoading" class="p-card text-small text-ink-muted">
        Loading shared reports...
      </div>
      <LoadError v-else-if="shareLoadError" :message="shareLoadError" @retry="loadSharedReports" />
      <template v-else>
        <EmptyState
          v-if="!sharedReports.length"
          title="No reports shared with you"
          message="Reports sent by other administrators will appear here."
        />
        <ul v-else class="divide-y divide-line">
          <li
            v-for="share in sharedReports"
            :key="share.id"
            class="flex flex-col gap-3 px-card py-4 sm:flex-row sm:items-center sm:justify-between"
          >
            <div class="min-w-0">
              <p class="font-medium text-ink">Trip Activity Report</p>
              <p class="mt-1 break-words text-small text-ink-muted">
                From {{ share.sender.name }} · {{ formatDateTime(share.created_at) }}
              </p>
            </div>
            <div class="flex flex-wrap gap-2 sm:shrink-0">
              <BaseButton size="sm" variant="outline" @click="openSharedReport(share)">
                Open report
              </BaseButton>
              <BaseButton
                size="sm"
                variant="outline"
                :disabled="removingShareId !== null"
                @click="requestReportRemoval(share)"
              >
                Remove
              </BaseButton>
            </div>
          </li>
        </ul>
        <PaginationBar
          v-if="sharedReports.length"
          :meta="sharedReportsMeta"
          @change="changeSharedReportsPage"
        />
      </template>
    </BaseCard>

    <ConfirmInboxRemovalModal
      :open="Boolean(shareToRemove)"
      document-name="Trip Activity Report"
      :loading="removingShareId !== null"
      :error="shareActionError"
      @cancel="shareToRemove = null; shareActionError = ''"
      @confirm="confirmReportRemoval"
    />

    <p
      v-if="activeSharedReport"
      class="flex flex-wrap items-center justify-between gap-2 rounded-card border border-primary-200 bg-primary-50 p-3 text-small text-primary-800"
    >
      <span>
        Opened report shared by {{ activeSharedReport.sender.name }}.
        Its saved filters are applied below.
      </span>
      <button type="button" class="font-medium underline" @click="clearSharedReport">
        Dismiss
      </button>
    </p>

    <div class="responsive-grid">
      <div v-for="stat in statCards" :key="stat.label" class="stat-card">
        <span class="text-small font-medium text-ink-muted">{{ stat.label }}</span>
        <p class="mt-2 text-2xl font-bold">{{ stat.value }}</p>
      </div>
    </div>

    <BaseCard title="Filters" subtitle="Filters apply to the totals, trip list, print view, and shared report.">
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-5">
        <BaseInput v-model="dateFrom" type="date" label="Trip date from" :max="dateTo || undefined" />
        <BaseInput v-model="dateTo" type="date" label="Trip date to" :min="dateFrom || undefined" />
        <BaseSelect v-model="status" :options="statusOptions" label="Status" placeholder="All statuses" allow-empty />
        <BaseSelect v-model="vehicleId" :options="vehicleOptions" label="Vehicle" placeholder="All vehicles" allow-empty />
        <BaseSelect v-model="driverId" :options="driverOptions" label="Driver" placeholder="All drivers" allow-empty />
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
                <dd class="mt-1 break-words">{{ trip.vehicle?.plate_number || '—' }}</dd>
                <dd class="break-words text-ink-muted">{{ trip.vehicle?.vehicle_model || '' }}</dd>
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
                <td class="px-card py-3">
                  <p>{{ trip.vehicle?.plate_number || '—' }}</p>
                  <p class="mt-1 text-ink-muted">{{ trip.vehicle?.vehicle_model || '' }}</p>
                </td>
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
