<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { errorMessage, unwrap } from '@/lib/api'
import { formatDateTime, MONTH_OPTIONS, vehicleLabel } from '@/lib/format'
import { maintenanceTypeLabel } from '@/lib/maintenance'
import { useVehicles } from '@/composables/useVehicles'
import { useNotificationStore } from '@/stores/notifications'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LoadError from '@/components/ui/LoadError.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import StatCard from '@/components/ui/StatCard.vue'
import ConfirmInboxRemovalModal from '@/components/ui/ConfirmInboxRemovalModal.vue'
import PrintableTripRequest from '@/components/allocations/PrintableTripRequest.vue'

// Everything other administrators sent to me, split into two tabs:
// trip requests (from Allocations) and trip activity reports (from Reports).
const route = useRoute()
const router = useRouter()

const TABS = ['requests', 'reports']
const tab = ref(TABS.includes(route.query.tab) ? route.query.tab : 'requests')

watch(tab, (value) => {
  router.replace({ query: { ...route.query, tab: value } })
})

// Each tab loads all of its shares (newest first) and pages through them here,
// so the tab can count unread items. The Reports tab merges trip and maintenance reports.
const PAGE_SIZE = 10
const SOURCES = {
  requests: [{ kind: 'request', endpoint: '/trip-request-shares', title: 'Trip request' }],
  reports: [
    { kind: 'trips', endpoint: '/trip-report-shares', title: 'Trip Activity Report' },
    { kind: 'maintenance', endpoint: '/maintenance-report-shares', title: 'Maintenance Report' },
  ],
}

function emptyInbox(label) {
  return {
    label,
    all: ref([]),
    items: ref([]),
    meta: ref({ current_page: 1, last_page: 1, total: 0 }),
    loading: ref(true),
    error: ref(''),
  }
}

const inboxes = {
  requests: emptyInbox('trip requests'),
  reports: emptyInbox('reports'),
}

function showPage(key, requestedPage) {
  const inbox = inboxes[key]
  const lastPage = Math.max(1, Math.ceil(inbox.all.value.length / PAGE_SIZE))
  const current = Math.min(Math.max(1, requestedPage), lastPage)
  inbox.items.value = inbox.all.value.slice((current - 1) * PAGE_SIZE, current * PAGE_SIZE)
  inbox.meta.value = { current_page: current, last_page: lastPage, total: inbox.all.value.length }
}

async function loadInbox(key, requestedPage = inboxes[key].meta.value.current_page) {
  const inbox = inboxes[key]
  inbox.loading.value = true
  inbox.error.value = ''

  try {
    const responses = await Promise.all(
      SOURCES[key].map((source) => api.get(source.endpoint, { params: { per_page: 100 } })),
    )
    inbox.all.value = responses
      .flatMap((response, index) =>
        (response.data?.data ?? []).map((share) => ({ ...share, ...SOURCES[key][index] })),
      )
      .sort((a, b) => String(b.created_at).localeCompare(String(a.created_at)))
    showPage(key, requestedPage)
  } catch (error) {
    inbox.error.value = errorMessage(error, `Unable to load ${inbox.label} shared with you.`)
  } finally {
    inbox.loading.value = false
  }
}

/* ================= UNREAD ================= */

const notifications = useNotificationStore()

function unreadIn(key) {
  return inboxes[key].all.value.filter((share) => !share.read_at).length
}

// Opening an item marks it read and updates the menu badge.
async function markRead(share) {
  if (share.read_at) return
  share.read_at = new Date().toISOString()
  try {
    await api.post(`/shares/${share.id}/read`)
  } catch {
    // Not critical: it stays "new" until it is opened again.
    share.read_at = null
  }
  notifications.refresh()
}

const admins = ref([])

async function loadAdmins() {
  try {
    admins.value = unwrap(await api.get('/admins')) ?? []
  } catch {
    // Only needed to forward a trip request; opening and printing still work.
    admins.value = []
  }
}

function loadAll() {
  loadInbox('requests')
  loadInbox('reports')
}

onMounted(() => {
  loadAll()
  loadAdmins()
  // Only used to name the vehicle in a shared report's filters.
  loadVehicles().catch(() => {})
})

const loading = computed(() => inboxes.requests.loading.value || inboxes.reports.loading.value)

function tabLabel(name, key) {
  const unread = unreadIn(key)
  return `${name} (${inboxes[key].meta.value.total ?? 0})${unread ? ` · ${unread} new` : ''}`
}

const tabOptions = computed(() => [
  { value: 'requests', label: tabLabel('Trip requests', 'requests'), dot: unreadIn('requests') ? 'bg-secondary' : undefined },
  { value: 'reports', label: tabLabel('Reports', 'reports'), dot: unreadIn('reports') ? 'bg-secondary' : undefined },
])

const unreadTotal = computed(() => unreadIn('requests') + unreadIn('reports'))

const active = computed(() => inboxes[tab.value])

/* ================= OPEN ================= */

const printTarget = ref(null)
const printNotice = ref('')

function openTripRequest(share) {
  markRead(share)
  printNotice.value = `Shared by ${share.sender.name} · ${formatDateTime(share.created_at)}`
  printTarget.value = share.allocation
}

// The report opens on the Reports page with the sender's saved filters applied.
async function openReport(share) {
  await markRead(share)
  const query = { shared_by: share.sender.name }
  if (share.kind === 'maintenance') query.tab = 'maintenance'
  Object.entries(share.filters ?? {}).forEach(([key, value]) => {
    if (value !== null && value !== '') query[key] = String(value)
  })
  router.push({ name: 'reports', query })
}

const { vehicles, loadVehicles } = useVehicles()

function vehicleName(id) {
  const vehicle = vehicles.value.find((item) => String(item.id) === String(id))
  return vehicle ? vehicleLabel(vehicle) : ''
}

function reportFilterText(filters = {}) {
  const month = (value) => MONTH_OPTIONS.find((option) => option.value === String(value))?.label
  const parts = [
    filters.date_from || filters.date_to ? `${filters.date_from || '…'} to ${filters.date_to || '…'}` : '',
    filters.month_from || filters.month_to
      ? `${month(filters.month_from) || '…'} to ${month(filters.month_to) || '…'}`
      : '',
    filters.year_from || filters.year_to ? `${filters.year_from || '…'} to ${filters.year_to || '…'}` : '',
    filters.status ? filters.status.replace('_', ' ') : '',
    filters.trip_type ? `${filters.trip_type} trips` : '',
    filters.type ? maintenanceTypeLabel(filters.type) : '',
    filters.vehicle_id ? vehicleName(filters.vehicle_id) : '',
    filters.search ? `"${filters.search}"` : '',
  ].filter(Boolean)

  return parts.length ? parts.join(' · ') : 'All trips'
}

/* ================= REMOVE ================= */

const shareToRemove = ref(null)
const removingId = ref(null)
const removeError = ref('')

const removalName = computed(() => {
  const share = shareToRemove.value
  if (!share) return ''
  if (tab.value === 'reports') return share.title
  const destination = share.allocation?.trip?.destination
  return destination ? `trip request to ${destination}` : 'this trip request'
})

function requestRemoval(share) {
  shareToRemove.value = share
  removeError.value = ''
}

function cancelRemoval() {
  shareToRemove.value = null
  removeError.value = ''
}

async function confirmRemoval() {
  const share = shareToRemove.value
  if (!share || removingId.value !== null) return

  const key = tab.value
  const inbox = inboxes[key]
  removingId.value = share.id
  removeError.value = ''

  try {
    await api.delete(`${share.endpoint}/${share.id}`)
    shareToRemove.value = null
    const currentPage = inbox.meta.value.current_page
    const nextPage = inbox.items.value.length === 1 && currentPage > 1 ? currentPage - 1 : currentPage
    await loadInbox(key, nextPage)
    // A removed item no longer counts on the menu badge.
    notifications.refresh()
  } catch (error) {
    removeError.value = errorMessage(error, 'Unable to remove the shared item.')
  } finally {
    removingId.value = null
  }
}
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">Shared With Me</h1>
        <p class="mt-1 text-small text-ink-muted">
          Trip requests and reports other administrators sent to you.
        </p>
      </div>
      <div class="page-actions">
        <RefreshButton :loading="loading" label="Refresh shared items" @click="loadAll" />
      </div>
    </div>

    <div class="stat-grid">
      <StatCard label="Shared trip requests" :value="inboxes.requests.meta.value.total ?? 0" />
      <StatCard label="Shared reports" :value="inboxes.reports.meta.value.total ?? 0" />
      <StatCard label="Not opened yet" :value="unreadTotal" tone="secondary" />
    </div>

    <SegmentedControl v-model="tab" :options="tabOptions" label="Shared item type" />

    <BaseCard
      :title="tab === 'requests' ? 'Trip requests shared with me' : 'Reports shared with me'"
      :subtitle="
        tab === 'requests'
          ? 'Open or print a request. Removing a share only hides it from your inbox.'
          : 'Open a report on the Reports page with its saved filters. Removing a share only hides it from your inbox.'
      "
      :padded="false"
    >
      <div v-if="active.loading.value" class="flex justify-center p-12">
        <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
      </div>
      <LoadError v-else-if="active.error.value" :message="active.error.value" @retry="loadInbox(tab)" />
      <template v-else>
        <EmptyState
          v-if="!active.items.value.length"
          :title="tab === 'requests' ? 'No shared trip requests' : 'No shared reports'"
          :message="
            tab === 'requests'
              ? 'Trip requests sent by other administrators will appear here.'
              : 'Reports sent by other administrators will appear here.'
          "
        />

        <ul v-else-if="tab === 'requests'" class="divide-y divide-line">
          <li
            v-for="share in active.items.value"
            :key="share.id"
            class="flex flex-col gap-3 p-card sm:flex-row sm:items-center sm:justify-between"
            :class="{ 'bg-secondary-50/40': !share.read_at }"
          >
            <div class="min-w-0">
              <p class="flex flex-wrap items-center gap-2 break-words font-medium text-ink">
                {{ share.allocation?.trip?.destination || 'Trip request' }}
                <span v-if="!share.read_at" class="rounded-full bg-secondary px-2 py-0.5 text-xs font-semibold text-white">New</span>
              </p>
              <p class="mt-1 break-words text-small text-ink-muted">
                {{ share.allocation?.vehicle ? vehicleLabel(share.allocation.vehicle) : 'Vehicle not specified' }}
                · {{ share.allocation?.driver?.name || 'Driver not specified' }}
              </p>
              <p class="mt-1 break-words text-small text-ink-muted">
                From {{ share.sender.name }} · {{ formatDateTime(share.created_at) }}
              </p>
            </div>
            <div class="flex flex-wrap gap-2 sm:shrink-0">
              <BaseButton size="sm" variant="outline" @click="openTripRequest(share)">Open / Print</BaseButton>
              <BaseButton
                size="sm"
                variant="outline"
                :disabled="removingId !== null"
                @click="requestRemoval(share)"
              >
                Remove
              </BaseButton>
            </div>
          </li>
        </ul>

        <ul v-else class="divide-y divide-line">
          <li
            v-for="share in active.items.value"
            :key="share.id"
            class="flex flex-col gap-3 p-card sm:flex-row sm:items-center sm:justify-between"
            :class="{ 'bg-secondary-50/40': !share.read_at }"
          >
            <div class="min-w-0">
              <p class="flex flex-wrap items-center gap-2 font-medium text-ink">
                {{ share.title }}
                <span v-if="!share.read_at" class="rounded-full bg-secondary px-2 py-0.5 text-xs font-semibold text-white">New</span>
              </p>
              <p class="mt-1 break-words text-small text-ink-muted">{{ reportFilterText(share.filters) }}</p>
              <p class="mt-1 break-words text-small text-ink-muted">
                From {{ share.sender.name }} · {{ formatDateTime(share.created_at) }}
              </p>
            </div>
            <div class="flex flex-wrap gap-2 sm:shrink-0">
              <BaseButton size="sm" variant="outline" @click="openReport(share)">Open report</BaseButton>
              <BaseButton
                size="sm"
                variant="outline"
                :disabled="removingId !== null"
                @click="requestRemoval(share)"
              >
                Remove
              </BaseButton>
            </div>
          </li>
        </ul>

        <PaginationBar
          v-if="active.items.value.length"
          :meta="active.meta.value"
          @change="(value) => showPage(tab, value)"
        />
      </template>
    </BaseCard>

    <ConfirmInboxRemovalModal
      :open="Boolean(shareToRemove)"
      :document-name="removalName"
      :loading="removingId !== null"
      :error="removeError"
      @cancel="cancelRemoval"
      @confirm="confirmRemoval"
    />

    <PrintableTripRequest
      :allocation="printTarget"
      :notice="printNotice"
      :admins="admins"
      @close="printTarget = null"
      @sent="loadInbox('requests')"
    />
  </div>
</template>
