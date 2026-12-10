<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useAuthStore } from '@/stores/auth'
import { useNotificationStore } from '@/stores/notifications'
import api, { errorMessage, unwrap } from '@/lib/api'
import { STATUS_LABELS, toDateString, TRIP_TYPE_DESCRIPTIONS } from '@/lib/format'
import { useToast } from '@/composables/useToast'
import { useVehicles } from '@/composables/useVehicles'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import StatCard from '@/components/ui/StatCard.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import LoadError from '@/components/ui/LoadError.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import ConflictModal from '@/components/allocations/ConflictModal.vue'
import DateChangeDecisionModal from '@/components/allocations/DateChangeDecisionModal.vue'
import RescheduleRequestDetailsModal from '@/components/allocations/RescheduleRequestDetailsModal.vue'
import RescheduleRequestCard from '@/components/allocations/RescheduleRequestCard.vue'

const auth = useAuthStore()
const notifications = useNotificationStore()
const toast = useToast()
const { vehicleOptions, loadVehicles } = useVehicles()

const PAGE_SIZE = 10
const requests = ref([])
const loading = ref(true)
const loadError = ref('')
const page = ref(1)
const decisionItem = ref(null)
const detailItem = ref(null)
const conflicts = ref([])

/* ================= FILTERS (same layout as the other modules) ================= */

const search = ref('')
const typeFilter = ref('')
const statusFilter = ref('')
const vehicleFilter = ref('')

// Administrators only see requests waiting for a decision, so they have no status filter.
const statusOptions = ['pending', 'approved', 'disapproved', 'cancelled', 'expired'].map((value) => ({
  value,
  label: STATUS_LABELS[value],
}))

function tripTypeOf(item) {
  return item.new_trip_type || item.old_trip_type || ''
}

const typeOptions = computed(() => {
  const count = (type) => requests.value.filter((item) => tripTypeOf(item) === type).length
  return [
    { value: '', label: `All (${requests.value.length})` },
    { value: 'inclusive', label: `${TRIP_TYPE_DESCRIPTIONS.inclusive} (${count('inclusive')})`, dot: 'bg-primary' },
    { value: 'exclusive', label: `${TRIP_TYPE_DESCRIPTIONS.exclusive} (${count('exclusive')})`, dot: 'bg-secondary' },
  ]
})

const hasFilters = computed(() =>
  Boolean(
    search.value || typeFilter.value || statusFilter.value || vehicleFilter.value
  ),
)

const visibleRequests = computed(() => {
  const query = search.value.trim().toLowerCase()

  return requests.value.filter((item) => {
    if (typeFilter.value && tripTypeOf(item) !== typeFilter.value) return false
    if (statusFilter.value && item.status !== statusFilter.value) return false
    if (vehicleFilter.value && String(item.trip?.vehicle?.id) !== vehicleFilter.value) return false
    if (!query) return true

    return [
      item.trip?.destination,
      item.new_destination,
      item.requested_by,
      item.reason,
      item.admin_reason,
      item.trip?.vehicle?.plate_number,
      item.trip?.vehicle?.vehicle_model,
      item.trip?.driver?.name,
    ]
      .join(' ')
      .toLowerCase()
      .includes(query)
  })
})

watch([search, typeFilter, statusFilter, vehicleFilter], () => {
  page.value = 1
})

const stats = computed(() => {
  const count = (status) => requests.value.filter((item) => item.status === status).length
  if (auth.canManageTrips) {
    const tomorrow = new Date()
    tomorrow.setDate(tomorrow.getDate() + 1)
    const tomorrowIso = toDateString(tomorrow)
    return [
      { label: 'Waiting for decision', value: requests.value.length, tone: 'secondary' },
      {
        label: 'Decide by tomorrow',
        value: requests.value.filter((item) => item.decision_deadline && item.decision_deadline <= tomorrowIso).length,
        tone: 'danger',
      },
    ]
  }
  return [
    { label: 'Pending', value: count('pending'), tone: 'secondary' },
    { label: 'Approved', value: count('approved'), tone: 'primary' },
    { label: 'Disapproved', value: count('disapproved'), tone: 'danger' },
  ]
})

/* ================= PAGINATION ================= */

const pageCount = computed(() => Math.max(1, Math.ceil(visibleRequests.value.length / PAGE_SIZE)))
const pagedRequests = computed(() =>
  visibleRequests.value.slice((page.value - 1) * PAGE_SIZE, page.value * PAGE_SIZE),
)
const paginationMeta = computed(() => ({
  current_page: page.value,
  last_page: pageCount.value,
  total: visibleRequests.value.length,
}))

watch(pageCount, (count) => {
  if (page.value > count) page.value = count
})

async function load() {
  loading.value = true
  loadError.value = ''

  try {
    const params = auth.canManageTrips ? { status: 'pending' } : {}
    const data = unwrap(await api.get('/trip-modification-requests', { params }))
    requests.value = data
  } catch (error) {
    loadError.value = errorMessage(error, 'Unable to load Date Change Requests.')
  } finally {
    loading.value = false
  }
}

function changePage(value) {
  page.value = value
}

function review(item) {
  decisionItem.value = item
}

function viewDetails(item) {
  detailItem.value = item
}

function closeDecision() {
  decisionItem.value = null
}

async function onDecided(message) {
  closeDecision()
  await load()
  notifications.refresh()
  toast.success(message)
}

function onDecisionConflict(found) {
  closeDecision()
  conflicts.value = found
}

onMounted(() => {
  load()
  // The vehicle list is for motorpool roles only.
  if (auth.canManageTrips) loadVehicles().catch(() => {})
})
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">Date Change Requests</h1>
        <p class="mt-1 text-small text-ink-muted">
          {{
            auth.canManageTrips
              ? 'Review requests to change trip dates.'
              : "Track your requests and read the administrator's decision notes."
          }}
        </p>
      </div>
      <div class="page-actions">
        <RefreshButton :loading="loading" label="Refresh Date Change Requests" @click="load" />
      </div>
    </div>

    <LoadError :message="loadError" @retry="load" />

    <div class="stat-grid">
      <StatCard v-for="stat in stats" :key="stat.label" :label="stat.label" :value="stat.value" :tone="stat.tone" />
    </div>

    <!-- Filters: same layout as the other modules -->
    <BaseCard>
      <div class="flex flex-col gap-3">
        <BaseInput v-model="search" type="search" placeholder="Search date change requests..." />
        <SegmentedControl v-model="typeFilter" :options="typeOptions" label="Trip type" />
        <div class="filter-grid">
          <BaseSelect
            v-if="!auth.canManageTrips"
            v-model="statusFilter"
            :options="statusOptions"
            placeholder="All statuses"
            allow-empty
          />
          <BaseSelect
            v-if="auth.canManageTrips"
            v-model="vehicleFilter"
            :options="vehicleOptions"
            placeholder="All vehicles"
            allow-empty
          />
        </div>
      </div>
    </BaseCard>

    <div v-if="loading" class="flex justify-center p-12">
      <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
    </div>

    <EmptyState
      v-else-if="!visibleRequests.length"
      :title="hasFilters
        ? 'Nothing found'
        : auth.canManageTrips ? 'No pending Date Change Requests' : 'No Date Change Requests'"
      :message="hasFilters
        ? 'No date change requests match your filters.'
        : auth.canManageTrips
          ? 'Faculty date change requests for approved trips will appear here.'
          : 'Date change requests you submit will appear here with their decision notes.'"
    />

    <template v-else>
      <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
        <RescheduleRequestCard
          v-for="item in pagedRequests"
          :key="item.id"
          :item="item"
          :is-admin="auth.canManageTrips"
          @review="review"
          @view="viewDetails"
        />
      </div>
      <PaginationBar :meta="paginationMeta" @change="changePage" />
    </template>

    <DateChangeDecisionModal
      v-if="auth.canManageTrips"
      :item="decisionItem"
      @close="closeDecision"
      @saved="onDecided"
      @conflict="onDecisionConflict"
    />
    <RescheduleRequestDetailsModal
      :item="detailItem"
      @close="detailItem = null"
    />
    <ConflictModal
      :conflicts="conflicts"
      hint="Choose an available vehicle or driver, or disapprove the request if none are available."
      @close="conflicts = []"
    />
  </div>
</template>
