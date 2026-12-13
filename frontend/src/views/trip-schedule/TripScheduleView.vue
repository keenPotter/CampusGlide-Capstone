<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import LoadError from '@/components/ui/LoadError.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import {
  parseDate,
  STATUS_LABELS,
  TRIP_TYPE_DESCRIPTIONS,
} from '@/lib/format'
import { getTripStartDate } from '@/lib/trips'
import api from '@/lib/api'
import { useVehicles } from '@/composables/useVehicles'
import ScheduleSummary from '@/components/trip-schedule/ScheduleSummary.vue'
import MonthCalendar from '@/components/trip-schedule/MonthCalendar.vue'
import WeekCalendar from '@/components/trip-schedule/WeekCalendar.vue'
import TripList from '@/components/trip-schedule/TripList.vue'
import TripDetailsModal from '@/components/trip-schedule/TripDetailsModal.vue'
import { useTripSchedule } from '@/composables/useTripSchedule'

const typeOptions = computed(() => [
  {
    value: 'inclusive',
    label: `${TRIP_TYPE_DESCRIPTIONS.inclusive} (${inclusiveTripCount.value})`,
    dot: 'bg-primary',
  },
  {
    value: 'exclusive',
    label: `${TRIP_TYPE_DESCRIPTIONS.exclusive} (${exclusiveTripCount.value})`,
    dot: 'bg-secondary',
  },
])

const props = defineProps({
  driverMode: { type: Boolean, default: false },
})

const viewOptions = [
  { value: 'month', label: 'Month' },
  { value: 'week', label: 'Week' },
  { value: 'list', label: 'List' },
]
const highlightedDates = ref([])
let highlightTimer
let statusRefreshTimer
const MONTH_PAGE_SIZE = 10
const monthPage = ref(1)

// Same vehicle list and labels as every other page (not shown in a driver's own calendar).
const { vehicleOptions, loadVehicles } = useVehicles()
const drivers = ref([])
const driverOptions = computed(() =>
  drivers.value.map((driver) => ({ value: String(driver.id), label: driver.name })),
)

const listStatusOptions = [
  { value: 'scheduled', label: STATUS_LABELS.scheduled },
  { value: 'in_progress', label: 'Ongoing' },
]

const {
  currentView,
  currentTripType,
  currentDate,
  activeTrip,
  activeTrips,
  activeDateLabel,
  loading,
  loadError,
  currentTripTypeLabel,
  filteredTrips,
  listSearch,
  listStatus,
  listVehicle,
  listDriver,
  tripListItems,
  tripListMeta,
  tripListLoading,
  tripListError,
  fetchTripList,
  changeTripListPage,
  exclusiveTripCount,
  inclusiveTripCount,
  upcomingTripCount,
  newTripCount,
  monthName,
  daysInMonth,
  firstDayOfMonth,
  weekDays,
  weekRange,
  monthTrips,
  tripDetailRows,
  fetchTrips,
  changeMonth,
  changeWeek,
  isToday,
  isSelectedDate,
  getCalendarDateForDay,
  isScheduled,
  getTripCountForDate,
  getDepartureTimeForDate,
  hasNewTripOnDate,
  getTripsForDate,
  openDay,
  openDate,
  openTripModal,
  selectModalTrip,
  closeTripModal,
  isNewTrip,
} = useTripSchedule({ tripsEndpoint: props.driverMode ? '/my-trips' : '/trips' })

// After a driver status update, show the new status right away, then refresh the calendar.
function onStatusUpdated(updated) {
  const merge = (trip) => (Number(trip.id) === Number(updated.id) ? { ...trip, ...updated } : trip)
  activeTrip.value = merge(activeTrip.value)
  activeTrips.value = activeTrips.value.map(merge)
  fetchTrips()
}

const monthPaginationMeta = computed(() => ({
  current_page: monthPage.value,
  last_page: Math.max(1, Math.ceil(monthTrips.value.length / MONTH_PAGE_SIZE)),
  total: monthTrips.value.length,
}))

const pagedMonthTrips = computed(() =>
  monthTrips.value.slice(
    (monthPage.value - 1) * MONTH_PAGE_SIZE,
    monthPage.value * MONTH_PAGE_SIZE,
  ),
)

watch([currentDate, currentTripType], () => {
  monthPage.value = 1
})

watch(monthPaginationMeta, (meta) => {
  if (monthPage.value > meta.last_page) monthPage.value = meta.last_page
})

function showFirstUnviewedTrip() {
  const trip = filteredTrips.value
    .filter(isNewTrip)
    .sort((a, b) => getTripStartDate(a).localeCompare(getTripStartDate(b)))[0]
  if (!trip) return

  const date = getTripStartDate(trip)
  currentDate.value = parseDate(date)
  currentView.value = 'month'
  highlightedDates.value = Array.from({ length: daysInMonth.value }, (_, index) => index + 1)
    .filter(hasNewTripOnDate)
    .map(getCalendarDateForDay)

  if (highlightTimer) clearTimeout(highlightTimer)
  nextTick(() => {
    const firstDate = highlightedDates.value[0]
    const day = firstDate
      ? document.querySelector(`[data-calendar-date="${firstDate}"]`)
      : null
    day?.scrollIntoView({ behavior: 'smooth', block: 'center' })
    day?.focus({ preventScroll: true })
  })
  highlightTimer = setTimeout(() => {
    highlightedDates.value = []
  }, 1000)
}

onBeforeUnmount(() => {
  if (highlightTimer) clearTimeout(highlightTimer)
  if (statusRefreshTimer) window.clearInterval(statusRefreshTimer)
})

onMounted(() => {
  if (!props.driverMode) {
    loadVehicles().catch(() => {})
    api
      .get('/drivers')
      .then((response) => {
        drivers.value = response.data?.data ?? []
      })
      .catch(() => {})
  }

  statusRefreshTimer = window.setInterval(() => {
    if (document.visibilityState === 'hidden' || loading.value) return
    fetchTrips()
    if (currentView.value === 'list') fetchTripList()
  }, 60_000)
})
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">{{ driverMode ? 'My Trip Calendar' : 'Trip Schedule' }}</h1>
        <p class="mt-1 text-small text-ink-muted">
          {{ driverMode ? 'Calendar of trips assigned to you.' : 'View trips and allocations.' }}
        </p>
      </div>
      <div class="page-actions">
        <RefreshButton
          :loading="loading"
          :label="driverMode ? 'Refresh my trip calendar' : 'Refresh trip schedule'"
          @click="fetchTrips"
        />
      </div>
    </div>

    <LoadError :message="loadError" @retry="fetchTrips" />

    <ScheduleSummary
      :trip-type-label="currentTripTypeLabel"
      :total="filteredTrips.length"
      :upcoming="upcomingTripCount"
      :new-count="newTripCount"
      @open-unviewed="showFirstUnviewedTrip"
    />

    <SegmentedControl v-model="currentView" :options="viewOptions" label="Schedule view" />

    <!-- Filters: same layout as the other modules. Search and the dropdowns apply to the list view. -->
    <BaseCard>
      <div class="flex flex-col gap-3">
        <BaseInput v-if="currentView === 'list'" v-model="listSearch" type="search" placeholder="Search trips..." />
        <SegmentedControl v-model="currentTripType" :options="typeOptions" label="Trip type" />
        <div v-if="currentView === 'list'" class="filter-grid">
          <BaseSelect v-model="listStatus" :options="listStatusOptions" placeholder="All statuses" allow-empty />
          <template v-if="!driverMode">
            <BaseSelect v-model="listVehicle" :options="vehicleOptions" placeholder="All vehicles" allow-empty />
            <BaseSelect v-model="listDriver" :options="driverOptions" placeholder="All drivers" allow-empty />
          </template>
        </div>
      </div>
    </BaseCard>

    <div v-if="loading" class="flex justify-center p-12" aria-label="Loading trip schedule">
      <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
    </div>

    <template v-else-if="currentView === 'month'">
      <MonthCalendar
        :trip-type="currentTripType"
        :month-name="monthName"
        :year="currentDate.getFullYear()"
        :first-day-of-month="firstDayOfMonth"
        :days-in-month="daysInMonth"
        :is-scheduled="isScheduled"
        :get-trip-count-for-date="getTripCountForDate"
        :get-departure-time-for-date="getDepartureTimeForDate"
        :get-calendar-date-for-day="getCalendarDateForDay"
        :is-today="isToday"
        :is-selected-date="isSelectedDate"
        :has-new-trip-on-date="hasNewTripOnDate"
        :is-highlighted="(day) => highlightedDates.includes(getCalendarDateForDay(day))"
        @change-month="changeMonth"
        @open-day="openDay"
      />

      <TripList
        :title="`${currentTripTypeLabel} scheduled trips`"
        :subtitle="`${monthName} ${currentDate.getFullYear()}`"
        :empty-message="`No ${currentTripTypeLabel.toLowerCase()} scheduled trips for this month.`"
        :trips="pagedMonthTrips"
        :total-count="monthTrips.length"
        :is-new-trip="isNewTrip"
        @open-trip="openTripModal"
      />
      <PaginationBar :meta="monthPaginationMeta" @change="monthPage = $event" />
    </template>

    <WeekCalendar
      v-else-if="currentView === 'week'"
      :trip-type="currentTripType"
      :week-range="weekRange"
      :week-days="weekDays"
      :get-trips-for-date="getTripsForDate"
      :is-new-trip="isNewTrip"
      @change-week="changeWeek"
      @open-date="openDate"
      @open-trip="openTripModal"
    />

    <template v-else>
      <div v-if="tripListLoading" class="flex justify-center p-12" aria-label="Loading trip batch">
        <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
      </div>
      <LoadError v-else-if="tripListError" :message="tripListError" @retry="fetchTripList" />
      <template v-else>
        <TripList
          :title="`${currentTripTypeLabel} scheduled trips`"
          subtitle="All allocated trips of this type"
          :empty-message="`No ${currentTripTypeLabel.toLowerCase()} scheduled trips found.`"
          :trips="tripListItems"
          :is-new-trip="isNewTrip"
          @open-trip="openTripModal"
        />
        <PaginationBar :meta="tripListMeta" @change="changeTripListPage" />
      </template>
    </template>

    <TripDetailsModal
      :trip="activeTrip"
      :trips="activeTrips"
      :date-label="activeDateLabel"
      :rows="tripDetailRows"
      :is-new-trip="isNewTrip"
      can-update-status
      @select-trip="selectModalTrip"
      @close="closeTripModal"
      @status-updated="onStatusUpdated"
    />
  </div>
</template>