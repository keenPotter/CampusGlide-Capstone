<script setup>
import { computed, ref, watch } from 'vue'
import { useAllocations } from '@/composables/useAllocations'
import { useToast } from '@/composables/useToast'
import { useNotificationStore } from '@/stores/notifications'
import { useAuthStore } from '@/stores/auth'
import api, { errorMessage } from '@/lib/api'
import {
  formatDate,
  requestDisplayStatus,
  TRIP_TYPE_DESCRIPTIONS,
  vehicleLabel,
} from '@/lib/format'
import {
  allocationStatusLabel,
  canPrint,
  canReassign,
  passengerText,
  requestNumber,
  whenText,
} from '@/lib/allocations'
import BaseButton from '@/components/ui/BaseButton.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LoadError from '@/components/ui/LoadError.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import StatCard from '@/components/ui/StatCard.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import TripTypeBadge from '@/components/ui/TripTypeBadge.vue'
import AllocationModal from '@/components/allocations/AllocationModal.vue'
import ApproveAssignModal from '@/components/requests/ApproveAssignModal.vue'
import PrintableTripRequest from '@/components/allocations/PrintableTripRequest.vue'
import QuickAddModal from '@/components/allocations/QuickAddModal.vue'
import EditResourceModal from '@/components/allocations/EditResourceModal.vue'
import RemoveResourcesModal from '@/components/allocations/RemoveResourcesModal.vue'
import ResourceAvailabilityModal from '@/components/allocations/ResourceAvailabilityModal.vue'
import TripSharingModal from '@/components/allocations/TripSharingModal.vue'
import RoutesModal from '@/components/allocations/RoutesModal.vue'
import { Pencil } from 'lucide-vue-next'

// The allocation page for administrators.
// New allocations are made when a vehicle request is approved (Vehicle Requests page).
const toast = useToast()
const notifications = useNotificationStore()
const auth = useAuthStore()
const canManageFleet = computed(() => auth.isSuperAdmin)

const {
  allocations,
  approvedRequests,
  admins,
  loading,
  loadError,
  counts,
  pendingByAllocation,
  conflicts,
  conflictedAllocations,
  conflictTexts,
  vehicleList,
  driverList,
  summaryRows,
  load,
  addVehicle,
  updateVehicle,
  removeVehicles,
  activeAllocations,
} = useAllocations()

const PAGE_SIZE = 10

// Same filters as the other work pages: search, trip type, status, vehicle, driver.
const search = ref('')
const typeFilter = ref('')
const statusFilter = ref('')
const vehicleFilter = ref('')
const driverFilter = ref('')
const page = ref(1)

// Trip requests shared by other administrators are on the Shared With Me page.
const modalOpen = ref(false)
const editing = ref(null)
const viewTarget = ref(null)
const printTarget = ref(null)
const assigningRequest = ref(null)

// Shared ride window: the allocation while open. Routes window: Admins only.
const sharingTarget = ref(null)
const routesOpen = ref(false)
const sharingRef = ref(null)

// Sharing applies to trips that have not finished yet.
function canShare(allocation) {
  return auth.isAdministratorOrStaff && ['scheduled', 'in_progress'].includes(allocation?.status)
}

function ridersOf(allocation) {
  return allocation?.trip?.sharing?.riders ?? []
}

function riderSeats(allocation) {
  return ridersOf(allocation).reduce((sum, rider) => sum + (Number(rider.number_of_passengers) || 0), 0)
}

// 'vehicle' or 'driver' while the "Add" window is open.
const quickAdd = ref('')

// Edit window: { kind, item } while open.
const editTarget = ref(null)
// 'vehicle' or 'driver' while the "Remove" window is open.
const removeKind = ref('')
const availabilityOpen = ref(false)
const historyVehicle = ref(null)
const vehicleHistory = ref([])
const vehicleHistoryMeta = ref(null)
const vehicleHistoryLoading = ref(false)
const vehicleHistoryError = ref('')

// Vehicles and drivers on a scheduled or ongoing trip cannot be removed.
const busyIds = computed(() => {
  const ids = { vehicle: new Set(), driver: new Set() }
  activeAllocations.value.forEach((allocation) => {
    if (allocation.vehicle?.id) ids.vehicle.add(allocation.vehicle.id)
    if (allocation.driver?.id) ids.driver.add(allocation.driver.id)
  })
  return ids
})

const stats = computed(() => [
  { label: 'Scheduled trips', value: counts.value.scheduled, tone: 'primary' },
  { label: 'Ongoing trips', value: counts.value.in_progress, tone: 'secondary' },
  { label: 'Completed trips', value: counts.value.completed, tone: 'primary' },
])

// Availability is for today.
const dotClass = {
  green: 'bg-primary',
  orange: 'bg-secondary',
  red: 'bg-red-500',
  unavailable: 'bg-neutral-400',
  grey: 'bg-neutral-400',
}
const dotLabel = {
  green: 'Available',
  orange: 'Scheduled today',
  red: 'On a trip now',
  unavailable: 'Unavailable today',
  grey: 'Under maintenance',
}

function resourceStateLabel(item) {
  return item.available === false
    ? `${dotLabel.unavailable}: ${item.unavailable_reason}`
    : dotLabel[item.state]
}

const kindLabel = {
  allocation: 'Trip',
}

// The first conflicted trip that can still be reassigned (scheduled trips only).
const resolvableConflict = computed(() =>
  conflictedAllocations.value.find((allocation) => canReassign(allocation)),
)

/* ================= SUMMARY ================= */

// Same vehicle list and labels as every other page.
const vehicleOptions = computed(() =>
  vehicleList.value.map((vehicle) => ({ value: String(vehicle.id), label: vehicleLabel(vehicle) })),
)
const driverOptions = computed(() =>
  driverList.value.map((driver) => ({ value: String(driver.id), label: driver.name })),
)

// Trip history by month and year is on the Reports page.
const dateRows = summaryRows

function countOf(type) {
  return dateRows.value.filter((row) => row.tripType === type).length
}

const typeOptions = computed(() => [
  { value: '', label: `All (${dateRows.value.length})` },
  {
    value: 'inclusive',
    label: `${TRIP_TYPE_DESCRIPTIONS.inclusive} (${countOf('inclusive')})`,
    dot: 'bg-primary',
  },
  {
    value: 'exclusive',
    label: `${TRIP_TYPE_DESCRIPTIONS.exclusive} (${countOf('exclusive')})`,
    dot: 'bg-secondary',
  },
])

const statusOptions = computed(() => {
  const countOfStatus = (status) =>
    dateRows.value.filter((row) => row.allocation.status === status).length

  return [
    { value: 'scheduled', label: `Scheduled (${countOfStatus('scheduled')})` },
    { value: 'in_progress', label: `Ongoing (${countOfStatus('in_progress')})` },
    { value: 'completed', label: `Completed (${countOfStatus('completed')})` },
  ]
})

// The trip type is the one the faculty member chose on the request form.
// The order of the rows is set in useAllocations.
const visibleRows = computed(() => {
  const query = search.value.trim().toLowerCase()

  return dateRows.value.filter((row) => {
    if (typeFilter.value && row.tripType !== typeFilter.value) return false
    if (statusFilter.value && row.allocation.status !== statusFilter.value) return false
    if (vehicleFilter.value && String(row.allocation?.vehicle?.id) !== vehicleFilter.value) return false
    if (driverFilter.value && String(row.allocation?.driver?.id) !== driverFilter.value) return false
    if (!query) return true

    const item = row.allocation
    return [
      row.destination,
      row.requester,
      row.requesterDepartment,
      row.requesterContact,
      row.bookingSource === 'on_site' ? 'on-site' : 'online',
      item?.driver?.name,
      item?.vehicle?.plate_number,
      item?.vehicle?.vehicle_model,
    ]
      .join(' ')
      .toLowerCase()
      .includes(query)
  })
})

/* ================= PAGINATION ================= */

const pageCount = computed(() => Math.max(1, Math.ceil(visibleRows.value.length / PAGE_SIZE)))

const pageRows = computed(() =>
  visibleRows.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE),
)

const paginationMeta = computed(() => ({
  current_page: page.value,
  last_page: pageCount.value,
  total: visibleRows.value.length,
}))

// Go back to the first page when the search or filter changes.
const hasFilters = computed(() =>
  Boolean(
    search.value || typeFilter.value || statusFilter.value || vehicleFilter.value || driverFilter.value,
  ),
)

watch([search, typeFilter, statusFilter, vehicleFilter, driverFilter], () => {
  page.value = 1
})

// If the list gets shorter (for example after a reload), stay on a page that exists.
watch(pageCount, (count) => {
  if (page.value > count) page.value = count
})

/* ================= ACTIONS ================= */

// Reload the page data and the menu badges.
async function reload() {
  await load()
  notifications.refresh()
}

async function onAvailabilityChanged() {
  await reload()
  toast.success('Resource availability updated.')
}

function openEdit(allocation) {
  editing.value = allocation
  modalOpen.value = true
}

async function onSaved() {
  modalOpen.value = false
  await reload()
  toast.success('Allocation updated.')
}

async function onAssigned() {
  const request = assigningRequest.value
  assigningRequest.value = null
  await reload()
  toast.success(`Request #${request.id} scheduled.`)
}

// Removing a rider puts its request back in the approved list, so the page data is reloaded.
async function onSharingSaved(updated, { keepOpen = false } = {}) {
  allocations.value = allocations.value.map((item) => (item.id === updated.id ? updated : item))
  if (keepOpen) {
    sharingTarget.value = updated
    toast.success('Rider removed.')
  } else {
    sharingTarget.value = null
    toast.success(updated.trip?.sharing?.is_shareable ? 'Trip marked as shareable.' : 'Sharing turned off.')
  }
  await reload()
}

function onRoutesChanged() {
  sharingRef.value?.loadRoutes()
}

function openPrint(allocation) {
  printTarget.value = allocation
}

function openView(row) {
  viewTarget.value = row
}

function openRequestForm(row) {
  viewTarget.value = null
  openPrint(row.allocation)
}

// Clicking a trip row opens its details; buttons keep doing their own job.
function onRowClick(event, row) {
  if (event.target.closest('a, button')) return

  if (row.allocation) openView(row)
}

// Vehicles only; drivers are managed with their Driver accounts on the Users page.
function onQuickAdded({ item }) {
  addVehicle(item)
  toast.success('Vehicle added.')
  quickAdd.value = ''
}

function onResourceUpdated({ item }) {
  updateVehicle(item)
  toast.success('Vehicle updated.')
  editTarget.value = null
}

function onResourcesRemoved({ ids }) {
  removeVehicles(ids)
  toast.success(`${ids.length} vehicle${ids.length === 1 ? '' : 's'} removed.`)
  removeKind.value = ''
}

async function loadVehicleHistory(page = 1) {
  const vehicle = historyVehicle.value
  if (!vehicle) return

  vehicleHistoryLoading.value = true
  vehicleHistoryError.value = ''

  try {
    const response = await api.get(`/vehicles/${vehicle.id}/history`, { params: { page } })
    if (historyVehicle.value?.id !== vehicle.id) return
    vehicleHistory.value = response.data.data
    vehicleHistoryMeta.value = response.data.meta
  } catch (error) {
    if (historyVehicle.value?.id === vehicle.id) {
      vehicleHistoryError.value = errorMessage(error, 'Unable to load vehicle history.')
    }
  } finally {
    if (historyVehicle.value?.id === vehicle.id) {
      vehicleHistoryLoading.value = false
    }
  }
}

function openVehicleHistory(vehicle) {
  historyVehicle.value = vehicle
  vehicleHistory.value = []
  vehicleHistoryMeta.value = null
  loadVehicleHistory()
}

</script>

<template>
  <div class="flex flex-col gap-page">
    <!-- Header -->
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">Vehicle-Driver Allocation</h1>
        <p class="mt-1 text-small text-ink-muted">
          {{
            auth.isAdministratorOrStaff
              ? 'Manage scheduled, ongoing, and completed trips.'
              : 'View scheduled, ongoing, and completed trips.'
          }}
        </p>
      </div>
      <div class="page-actions">
        <BaseButton v-if="auth.isAdmin" size="sm" variant="outline" @click="availabilityOpen = true">
          Manage availability
        </BaseButton>
        <RefreshButton :loading="loading" label="Refresh allocations" @click="reload" />
      </div>
    </div>

    <LoadError :message="loadError" @retry="reload" />

    <BaseCard
      v-if="auth.isAdministratorOrStaff && approvedRequests.length"
      title="Approved requests awaiting allocation"
      subtitle="Assign an available vehicle and driver to an approved request."
      :padded="false"
    >
      <ul class="divide-y divide-line">
        <li
          v-for="request in approvedRequests"
          :key="request.id"
          class="flex flex-col gap-3 p-card sm:flex-row sm:items-center sm:justify-between"
        >
          <div class="min-w-0">
            <p class="font-medium">{{ request.destination || 'Destination not specified' }}</p>
            <p class="text-small text-ink-muted">
              {{ formatDate(request.trip_date) }} · {{ request.requester_name || 'Requester unavailable' }}
            </p>
          </div>
          <BaseButton size="sm" @click="assigningRequest = request">Allocate trip</BaseButton>
        </li>
      </ul>
    </BaseCard>

    <!-- Conflict banner -->
    <div
      v-if="conflictedAllocations.length"
      role="alert"
      class="flex flex-wrap items-center justify-between gap-3 rounded-card border border-red-200 bg-red-50 p-card text-small text-red-800"
    >
      <p class="min-w-0 flex-1 font-medium">
        {{ conflictTexts.length }} conflict{{ conflictTexts.length > 1 ? 's' : '' }} detected:
        {{ conflictTexts.join(' · ') }}.
        {{
          auth.canManageTrips
            ? 'Please resolve before confirming the schedule.'
            : 'Please contact an administrator to resolve this conflict.'
        }}
      </p>
      <BaseButton
        v-if="auth.canManageTrips && resolvableConflict"
        size="sm"
        variant="outline"
        @click="openEdit(resolvableConflict)"
      >
        Resolve
      </BaseButton>
    </div>

    <!-- Vehicles and drivers -->
    <div class="grid grid-cols-1 gap-page lg:grid-cols-2">
      <BaseCard title="Vehicles" subtitle="Availability today" :padded="false">
        <template #actions>
          <div v-if="canManageFleet" class="flex flex-wrap gap-2">
            <BaseButton
              size="sm"
              variant="outline"
              :disabled="!vehicleList.length"
              @click="removeKind = 'vehicle'"
            >
              Remove
            </BaseButton>
            <BaseButton size="sm" @click="quickAdd = 'vehicle'">+ Add vehicle</BaseButton>
          </div>
        </template>

        <EmptyState v-if="!loading && !vehicleList.length" title="No vehicles found" />
        <ul v-else class="max-h-80 divide-y divide-line overflow-y-auto">
          <li v-for="item in vehicleList" :key="item.id" class="flex items-center gap-3 px-card py-3">
            <div class="min-w-0 flex-1">
              <p class="truncate text-small font-medium text-ink">{{ vehicleLabel(item) }}</p>
              <p class="text-small text-ink-muted">Capacity: {{ item.capacity ?? '—' }}</p>
            </div>
            <BaseButton
              v-if="auth.isAdmin"
              size="sm"
              variant="ghost"
              @click="openVehicleHistory(item)"
            >
              History
            </BaseButton>
            <button
              v-if="canManageFleet"
              type="button"
              class="shrink-0 rounded-card p-1.5 text-ink-muted hover:bg-neutral-100 hover:text-ink"
              :title="`Edit ${item.plate_number}`"
              :aria-label="`Edit ${item.plate_number}`"
              @click="editTarget = { kind: 'vehicle', item }"
            >
              <Pencil class="h-4 w-4" />
            </button>
            <span
              class="h-2.5 w-2.5 shrink-0 rounded-full"
              :class="dotClass[item.state]"
              :title="resourceStateLabel(item)"
              :aria-label="resourceStateLabel(item)"
            />
          </li>
        </ul>
      </BaseCard>

      <BaseCard title="Drivers" subtitle="Availability today" :padded="false">
        <!-- Display only: drivers are added, edited and deactivated with their Driver accounts on the Users page. -->
        <template v-if="canManageFleet" #actions>
          <RouterLink :to="{ name: 'users.index' }" class="text-small font-medium text-primary hover:underline">
            Manage in Users
          </RouterLink>
        </template>

        <EmptyState v-if="!loading && !driverList.length" title="No drivers found" />
        <ul v-else class="max-h-80 divide-y divide-line overflow-y-auto">
          <li v-for="item in driverList" :key="item.id" class="flex items-center gap-3 px-card py-3">
            <div class="min-w-0 flex-1">
              <p class="truncate text-small font-medium text-ink">{{ item.name }}</p>
              <p class="truncate text-small text-ink-muted">
                {{ item.contact_number || 'No contact number'
                }}{{ item.license_expiry_date ? ` · Lic. exp. ${formatDate(item.license_expiry_date)}` : '' }}
              </p>
            </div>
            <span
              class="h-2.5 w-2.5 shrink-0 rounded-full"
              :class="dotClass[item.state]"
              :title="resourceStateLabel(item)"
              :aria-label="resourceStateLabel(item)"
            />
          </li>
        </ul>
      </BaseCard>
    </div>

    <p class="flex flex-wrap gap-4 text-small text-ink-muted">
      <span v-for="(label, key) in dotLabel" :key="key" class="inline-flex items-center gap-1.5">
        <i class="h-2.5 w-2.5 rounded-full" :class="dotClass[key]" /> {{ label }}
      </span>
    </p>

    <!-- Trip status summary -->
    <div class="stat-grid">
      <StatCard v-for="stat in stats" :key="stat.label" :label="stat.label" :value="stat.value" :tone="stat.tone" />
    </div>

    <!-- Filters: same layout as the other modules -->
    <BaseCard>
      <div class="flex flex-col gap-3">
        <BaseInput v-model="search" type="search" placeholder="Search allocations..." />
        <SegmentedControl v-model="typeFilter" :options="typeOptions" label="Trip type" />
        <div class="filter-grid">
          <BaseSelect v-model="statusFilter" :options="statusOptions" placeholder="All statuses" allow-empty />
          <BaseSelect v-model="vehicleFilter" :options="vehicleOptions" placeholder="All vehicles" allow-empty />
          <BaseSelect v-model="driverFilter" :options="driverOptions" placeholder="All drivers" allow-empty />
        </div>
      </div>
    </BaseCard>

    <!-- Allocated trip details -->
    <BaseCard title="Allocated Trip Details" :padded="false">

      <div v-if="loading" class="flex justify-center p-12">
        <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
      </div>

      <EmptyState
        v-else-if="!visibleRows.length"
        title="Nothing found"
        :message="
          hasFilters
            ?'No trips match your filters.'
            : 'Scheduled, ongoing, and completed trips will appear here.'
        "
      />

      <div
        v-if="!loading && visibleRows.length"
        class="hidden grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_7rem_12rem] items-center gap-3 border-b border-line bg-neutral-50 px-card py-3 text-small font-semibold uppercase tracking-wide text-ink-muted lg:grid"
      >
        <div class="min-w-0">Trip / Status</div>
        <div class="min-w-0">Vehicle / Driver</div>
        <div class="min-w-0">Date / Conflict</div>
        <div class="min-w-0">Passengers</div>
        <div class="min-w-0 text-right">Action</div>
      </div>

      <ul v-if="!loading && visibleRows.length" class="divide-y divide-line">
        <li
          v-for="row in pageRows"
          :key="row.key"
          class="flex cursor-pointer flex-col gap-3 p-card transition-colors hover:bg-neutral-50 lg:grid lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,1fr)_7rem_12rem] lg:items-center"
          tabindex="0"
          @click="onRowClick($event, row)"
          @keydown.enter="onRowClick($event, row)"
        >
          <!-- Trip -->
          <div class="min-w-0">
            <p class="truncate font-medium text-ink">
              {{ requestNumber(row.requestId ?? row.allocation?.id) }} · {{ row.destination ?? '—' }}
            </p>
            <p class="truncate text-small text-ink-muted">
              {{ row.requester ?? '—' }}
            </p>
            <div class="mt-1.5 flex flex-wrap items-center gap-2">
              <span class="text-small text-ink-muted">{{ kindLabel[row.kind] }}</span>
              <span
                class="rounded-full px-2 py-1 text-xs font-medium"
                :class="row.bookingSource === 'on_site' ? 'bg-secondary-50 text-secondary-700' : 'bg-neutral-100 text-ink-muted'"
              >
                {{ row.bookingSource === 'on_site' ? 'On-Site' : 'Online' }}
              </span>
              <TripTypeBadge :type="row.tripType" />
              <StatusBadge
                v-if="row.allocation"
                :status="row.allocation.status ?? 'scheduled'"
                :label="allocationStatusLabel(row.allocation.status ?? 'scheduled')"
              />
              <StatusBadge
                v-else-if="row.request"
                :status="requestDisplayStatus(row.request)"
              />
              <span
                v-if="row.allocation?.trip?.sharing?.is_shareable"
                class="rounded-full bg-primary-50 px-2 py-1 text-xs font-medium text-primary-700"
                :title="`${row.allocation.trip.sharing.route} → ${row.allocation.trip.sharing.farthest_stop}`"
              >
                Shared<template v-if="ridersOf(row.allocation).length"> · {{ ridersOf(row.allocation).length }} riding</template>
              </span>
            </div>
          </div>

          <!-- Vehicle and driver -->
          <div class="min-w-0 text-small">
            <template v-if="row.allocation">
              <p class="truncate text-ink">
                {{ vehicleLabel(row.allocation.vehicle) }}
              </p>
              <p class="truncate text-ink-muted">{{ row.allocation.driver?.name ?? '—' }}</p>
            </template>
            <p v-else class="italic text-ink-muted">Not yet assigned</p>
          </div>

          <!-- Date and conflict -->
          <div class="min-w-0 text-small">
            <p class="text-ink">{{ whenText(row.date, row.time) }}</p>
            <p v-if="row.allocation && pendingByAllocation[row.allocation.id]" class="text-secondary-700">
              Date change requested
            </p>
            <p
              v-if="row.allocation"
              class="font-medium"
              :class="conflicts[row.allocation.id] ? 'text-red-600' : 'text-primary-700'"
            >
              {{ conflicts[row.allocation.id] ? '⚠ Conflict' : '✓ No conflict' }}
            </p>
          </div>

          <!-- Number of passengers -->
          <div class="min-w-0 text-small">
            <p class="text-ink">{{ passengerText(row.passengers) }}</p>
            <p v-if="riderSeats(row.allocation)" class="text-xs text-ink-muted">+{{ riderSeats(row.allocation) }} riding along</p>
            <p v-if="row.allocation?.trip?.sharing?.is_shareable" class="text-xs text-primary-700">
              {{ row.allocation.trip.sharing.seats_left?.going ?? '—' }} seats left
            </p>
          </div>

          <!-- Actions -->
          <div class="flex min-w-0 flex-wrap items-center gap-2 lg:justify-end">
            <template v-if="row.kind === 'allocation'">
              <!-- Reassign is for scheduled trips only. It turns red when there is a conflict. -->
              <BaseButton
                v-if="auth.canManageTrips && canReassign(row.allocation)"
                size="sm"
                :variant="conflicts[row.allocation.id] ? 'danger' : 'outline'"
                @click="openEdit(row.allocation)"
              >
                Reassign
              </BaseButton>
              <BaseButton
                v-if="canShare(row.allocation)"
                size="sm"
                variant="ghost"
                @click="sharingTarget = row.allocation"
              >
                Share
              </BaseButton>
              <BaseButton size="sm" variant="ghost" @click="openView(row)">
                View
              </BaseButton>
              <BaseButton
                v-if="canPrint(row.allocation)"
                size="sm"
                variant="ghost"
                @click="openPrint(row.allocation)"
              >
                Print / Send
              </BaseButton>
            </template>

          </div>
        </li>
      </ul>

      <PaginationBar v-if="!loading" :meta="paginationMeta" @change="(value) => (page = value)" />
    </BaseCard>

    <BaseModal
      :open="Boolean(viewTarget)"
      title="Trip details"
      subtitle="Allocated trip information"
      @close="viewTarget = null"
    >
      <div v-if="viewTarget" class="grid grid-cols-1 gap-4 text-small sm:grid-cols-2">
        <div>
          <p class="text-ink-muted">Request</p>
          <p class="font-medium">{{ requestNumber(viewTarget.requestId) }}</p>
        </div>
        <div>
          <p class="text-ink-muted">Status</p>
          <StatusBadge
            :status="viewTarget.allocation.status ?? 'scheduled'"
            :label="allocationStatusLabel(viewTarget.allocation.status ?? 'scheduled')"
          />
        </div>
        <div>
          <p class="text-ink-muted">Destination</p>
          <p class="font-medium">{{ viewTarget.destination ?? '—' }}</p>
        </div>
        <div>
          <p class="text-ink-muted">Requester</p>
          <p class="font-medium">{{ viewTarget.requester ?? '—' }}</p>
        </div>
        <div>
          <p class="text-ink-muted">Booking source</p>
          <p class="font-medium">{{ viewTarget.bookingSource === 'on_site' ? 'On-Site' : 'Online' }}</p>
        </div>
        <template v-if="viewTarget.bookingSource === 'on_site'">
          <div>
            <p class="text-ink-muted">Office/Department</p>
            <p class="font-medium">{{ viewTarget.requesterDepartment ?? '—' }}</p>
          </div>
          <div>
            <p class="text-ink-muted">Contact Number</p>
            <p class="font-medium">{{ viewTarget.requesterContact ?? '—' }}</p>
          </div>
        </template>
        <div>
          <p class="text-ink-muted">Date and time</p>
          <p class="font-medium">{{ whenText(viewTarget.date, viewTarget.time) }}</p>
        </div>
        <div>
          <p class="text-ink-muted">Passengers</p>
          <p class="font-medium">{{ passengerText(viewTarget.passengers) }}</p>
        </div>
        <div>
          <p class="text-ink-muted">Vehicle</p>
          <p class="font-medium">
            {{ vehicleLabel(viewTarget.allocation.vehicle) }}
          </p>
        </div>
        <div>
          <p class="text-ink-muted">Driver</p>
          <p class="font-medium">{{ viewTarget.allocation.driver?.name ?? '—' }}</p>
        </div>
        <div class="sm:col-span-2">
          <p class="text-ink-muted">Purpose</p>
          <p class="font-medium">{{ viewTarget.allocation.trip?.purpose ?? '—' }}</p>
        </div>
        <div v-if="viewTarget.allocation.trip?.sharing?.is_shareable" class="sm:col-span-2">
          <p class="text-ink-muted">Shared ride</p>
          <p class="font-medium">
            {{ viewTarget.allocation.trip.sharing.route }} → {{ viewTarget.allocation.trip.sharing.farthest_stop }}
            · {{ viewTarget.allocation.trip.sharing.seats_left?.going ?? '—' }} seats left going,
            {{ viewTarget.allocation.trip.sharing.seats_left?.return ?? '—' }} on the return
          </p>
          <ul v-if="ridersOf(viewTarget.allocation).length" class="mt-1 list-disc pl-5 text-ink">
            <li v-for="rider in ridersOf(viewTarget.allocation)" :key="rider.id">
              #{{ rider.vehicle_request_id }} {{ rider.requester }} — gets off at {{ rider.stop }},
              {{ rider.leg_label.toLowerCase() }}, {{ passengerText(rider.number_of_passengers) }}
            </li>
          </ul>
        </div>
      </div>
      <template #footer>
        <BaseButton
          v-if="viewTarget && canPrint(viewTarget.allocation)"
          size="sm"
          variant="outline"
          @click="openRequestForm(viewTarget)"
        >
          View / Print request
        </BaseButton>
        <BaseButton size="sm" @click="viewTarget = null">Close</BaseButton>
      </template>
    </BaseModal>

    <AllocationModal
      v-if="auth.canManageTrips"
      :open="modalOpen"
      :allocation="editing"
      :can-change-date="auth.canManageTrips"
      @close="modalOpen = false"
      @saved="onSaved"
    />

    <ApproveAssignModal
      :request="assigningRequest"
      :approve-request="false"
      @close="assigningRequest = null"
      @done="onAssigned"
    />

    <QuickAddModal
      v-if="canManageFleet"
      :kind="quickAdd"
      @close="quickAdd = ''"
      @created="onQuickAdded"
    />

    <EditResourceModal
      v-if="canManageFleet"
      :kind="editTarget?.kind ?? ''"
      :item="editTarget?.item ?? null"
      @close="editTarget = null"
      @updated="onResourceUpdated"
    />

    <RemoveResourcesModal
      v-if="canManageFleet"
      :kind="removeKind"
      :items="vehicleList"
      :busy-ids="busyIds.vehicle"
      @close="removeKind = ''"
      @removed="onResourcesRemoved"
    />

    <ResourceAvailabilityModal
      :open="availabilityOpen"
      :vehicles="vehicleList"
      :drivers="driverList"
      @close="availabilityOpen = false"
      @changed="onAvailabilityChanged"
    />

    <BaseModal
      :open="Boolean(historyVehicle)"
      :title="historyVehicle ? `${vehicleLabel(historyVehicle)} history` : 'Vehicle history'"
      subtitle="Trips, maintenance, fuel, inspections, reports, and vehicle changes."
      @close="historyVehicle = null"
    >
      <div class="space-y-3">
        <div v-if="vehicleHistoryLoading" class="flex justify-center p-8" role="status">
          <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
        </div>
        <div
          v-else-if="vehicleHistoryError"
          class="rounded-card border border-red-200 bg-red-50 p-3 text-small text-red-800"
          role="alert"
        >
          {{ vehicleHistoryError }}
        </div>
        <EmptyState
          v-else-if="!vehicleHistory.length"
          title="No vehicle history found"
          message="Trips and vehicle records will appear here."
        />
        <ul v-else class="divide-y divide-line">
          <li v-for="event in vehicleHistory" :key="event.id" class="py-3">
            <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
              <p class="font-medium">{{ event.title }}</p>
              <time class="text-small text-ink-muted">{{ formatDate(event.occurred_at) }}</time>
            </div>
            <p v-if="event.description" class="mt-1 text-small text-ink-muted">
              {{ event.description }}
            </p>
            <p v-if="event.actor" class="mt-1 text-xs text-ink-muted">By {{ event.actor }}</p>
          </li>
        </ul>
        <PaginationBar
          v-if="vehicleHistoryMeta && !vehicleHistoryLoading && !vehicleHistoryError"
          :meta="vehicleHistoryMeta"
          @change="loadVehicleHistory"
        />
      </div>
      <template #footer>
        <BaseButton variant="outline" @click="historyVehicle = null">Close</BaseButton>
      </template>
    </BaseModal>

    <TripSharingModal
      ref="sharingRef"
      :allocation="sharingTarget"
      :can-manage-routes="auth.isAdmin"
      @close="sharingTarget = null"
      @saved="onSharingSaved"
      @manage-routes="routesOpen = true"
    />

    <RoutesModal
      v-if="auth.isAdmin"
      :open="routesOpen"
      @close="routesOpen = false"
      @changed="onRoutesChanged"
    />

    <PrintableTripRequest
      :allocation="printTarget"
      :admins="admins"
      @close="printTarget = null"
      @sent="reload"
    />


  </div>
</template>