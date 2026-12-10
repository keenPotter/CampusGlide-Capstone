<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { errorMessage } from '@/lib/api'
import {
  formatDate,
  formatMoney,
  MAINTENANCE_TYPES,
  MONTH_OPTIONS,
  vehicleLabel,
  YEAR_OPTIONS,
} from '@/lib/format'
import {
  MAINTENANCE_STATUS_OPTIONS,
  maintenanceDisplayStatus,
  maintenanceTypeLabel,
} from '@/lib/maintenance'
import { useVehicles } from '@/composables/useVehicles'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LoadError from '@/components/ui/LoadError.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import StatCard from '@/components/ui/StatCard.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import PrintableReport from '@/components/reports/PrintableReport.vue'

// Maintenance tab of the Reports page: maintenance history for a period, to review, print or send.
// A shared maintenance report opens here with its saved filters in the URL (and shared_by for the notice).
const route = useRoute()
const router = useRouter()
const { vehicleOptions, loadVehicles } = useVehicles()

const PAGE_SIZE = 15
const SEARCH_DELAY = 350
const FILTER_KEYS = ['search', 'status', 'vehicle_id', 'type', 'month_from', 'month_to', 'year_from', 'year_to']

function filtersFromQuery(query) {
  return Object.fromEntries(FILTER_KEYS.map((key) => [key, query[key] ? String(query[key]) : '']))
}

const filters = ref(filtersFromQuery(route.query))
const sharedBy = ref(route.query.shared_by ? String(route.query.shared_by) : '')
const searchText = ref(filters.value.search)

const logs = ref([])
const results = ref({ total: 0, completed: 0, completed_cost: 0 })
const pageMeta = ref({ current_page: 1, last_page: 1, total: 0 })
const page = ref(1)
const loading = ref(true)
const loadError = ref('')
const shareSuccess = ref('')
let activeLoad = 0

function requestParams(requestPage = page.value) {
  const params = { page: requestPage, per_page: PAGE_SIZE, sort: 'date' }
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
    const [response] = await Promise.all([
      api.get('/maintenance-logs', { params: requestParams() }),
      loadVehicles(),
    ])
    if (loadId !== activeLoad) return

    logs.value = response.data?.data ?? []
    results.value = response.data?.results ?? results.value
    pageMeta.value = response.data?.meta ?? pageMeta.value
  } catch (error) {
    if (loadId === activeLoad) {
      loadError.value = errorMessage(error, 'Unable to load the maintenance report.')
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

function hasQueryFilters() {
  return Object.keys(route.query).some((key) => key !== 'tab')
}

// Changing a filter by hand leaves the shared report: drop the notice and the URL filters.
function updateFilter(key, value) {
  filters.value[key] = value ?? ''
  if (sharedBy.value || hasQueryFilters()) dismissShared()
}

function dismissShared() {
  sharedBy.value = ''
  if (hasQueryFilters()) router.replace({ query: { tab: 'maintenance' } })
}

// Opening another shared maintenance report while this tab is open.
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
</script>

<template>
  <div class="flex flex-col gap-page">
    <!-- This tab's buttons go in the Reports page header. -->
    <Teleport defer to="#report-actions">
      <RefreshButton :loading="loading" label="Refresh maintenance report" @click="load" />
      <PrintableReport
        kind="maintenance"
        :filters="requestParams(1)"
        :labels="{ vehicle: selectedVehicleLabel }"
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
      <span>Opened maintenance report shared by {{ sharedBy }}. Its saved filters are applied below.</span>
      <button type="button" class="font-medium underline" @click="dismissShared">Dismiss</button>
    </p>

    <div class="stat-grid">
      <StatCard label="Records in results" :value="results.total ?? 0" />
      <StatCard label="Completed" :value="results.completed ?? 0" />
      <StatCard label="Completed cost" :value="formatMoney(results.completed_cost ?? 0)" tone="secondary" />
    </div>

    <!-- Filters: same layout as the other modules. They apply to the totals, list, print view, and shared report. -->
    <BaseCard>
      <div class="flex flex-col gap-3">
        <BaseInput
          v-model="searchText"
          type="search"
          placeholder="Search maintenance..."
          @update:model-value="sharedBy && dismissShared()"
        />
        <div class="filter-grid">
          <BaseSelect :model-value="filters.status" :options="MAINTENANCE_STATUS_OPTIONS" placeholder="All statuses" allow-empty @update:model-value="updateFilter('status', $event)" />
          <BaseSelect :model-value="filters.vehicle_id" :options="vehicleOptions" placeholder="All vehicles" allow-empty @update:model-value="updateFilter('vehicle_id', $event)" />
          <BaseSelect :model-value="filters.type" :options="MAINTENANCE_TYPES" placeholder="All types" allow-empty @update:model-value="updateFilter('type', $event)" />
          <BaseSelect :model-value="filters.month_from" :options="MONTH_OPTIONS" placeholder="Month from" allow-empty @update:model-value="updateFilter('month_from', $event)" />
          <BaseSelect :model-value="filters.month_to" :options="MONTH_OPTIONS" placeholder="Month to" allow-empty @update:model-value="updateFilter('month_to', $event)" />
          <BaseSelect :model-value="filters.year_from" :options="YEAR_OPTIONS" placeholder="Year from" allow-empty @update:model-value="updateFilter('year_from', $event)" />
          <BaseSelect :model-value="filters.year_to" :options="YEAR_OPTIONS" placeholder="Year to" allow-empty @update:model-value="updateFilter('year_to', $event)" />
        </div>
      </div>
    </BaseCard>

    <BaseCard title="Maintenance records" subtitle="Completed cost only includes completed records with a recorded cost." :padded="false">
      <div v-if="loading" class="flex justify-center p-12" aria-label="Loading maintenance report">
        <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
      </div>

      <EmptyState
        v-else-if="!logs.length"
        title="No maintenance records found"
        message="Try adjusting the report filters."
      />

      <div v-else>
        <ul class="divide-y divide-line xl:hidden">
          <li v-for="log in logs" :key="log.id" class="px-card py-4">
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <p class="break-words font-medium text-ink">{{ vehicleLabel(log.vehicle) }}</p>
                <p class="mt-1 break-words text-small text-ink-muted">
                  {{ log.description || maintenanceTypeLabel(log.type) }}
                </p>
              </div>
              <StatusBadge :status="maintenanceDisplayStatus(log)" class="shrink-0" />
            </div>
            <dl class="mt-4 grid grid-cols-2 gap-x-3 gap-y-3 text-small">
              <div>
                <dt class="text-ink-muted">Date</dt>
                <dd class="mt-1">{{ formatDate(log.date_performed) }}</dd>
              </div>
              <div>
                <dt class="text-ink-muted">Cost</dt>
                <dd class="mt-1">{{ formatMoney(log.cost) }}</dd>
              </div>
              <div>
                <dt class="text-ink-muted">Work type</dt>
                <dd class="mt-1">{{ maintenanceTypeLabel(log.type) }}</dd>
              </div>
              <div>
                <dt class="text-ink-muted">Next due</dt>
                <dd class="mt-1">{{ log.next_due_date ? formatDate(log.next_due_date) : '—' }}</dd>
              </div>
            </dl>
          </li>
        </ul>

        <div class="hidden overflow-x-auto xl:block">
          <table class="w-full min-w-[900px] text-left text-small">
            <thead class="border-b border-line bg-neutral-50 text-ink-muted">
              <tr>
                <th class="px-card py-3 font-medium">Date</th>
                <th class="px-card py-3 font-medium">Vehicle</th>
                <th class="px-card py-3 font-medium">Work type</th>
                <th class="px-card py-3 font-medium">Description</th>
                <th class="px-card py-3 font-medium">Status</th>
                <th class="px-card py-3 font-medium">Completed</th>
                <th class="px-card py-3 font-medium">Next due</th>
                <th class="px-card py-3 text-right font-medium">Cost</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-line">
              <tr v-for="log in logs" :key="log.id" class="align-top">
                <td class="whitespace-nowrap px-card py-3">{{ formatDate(log.date_performed) }}</td>
                <td class="px-card py-3">{{ vehicleLabel(log.vehicle) }}</td>
                <td class="px-card py-3">{{ maintenanceTypeLabel(log.type) }}</td>
                <td class="px-card py-3 text-ink-muted">{{ log.description || '—' }}</td>
                <td class="px-card py-3"><StatusBadge :status="maintenanceDisplayStatus(log)" /></td>
                <td class="whitespace-nowrap px-card py-3">
                  {{ log.completion_date ? formatDate(log.completion_date) : '—' }}
                </td>
                <td class="whitespace-nowrap px-card py-3">
                  {{ log.next_due_date ? formatDate(log.next_due_date) : '—' }}
                </td>
                <td class="whitespace-nowrap px-card py-3 text-right">{{ formatMoney(log.cost) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
      <PaginationBar v-if="!loading" :meta="pageMeta" @change="changePage" />
    </BaseCard>
  </div>
</template>
