<script setup>
import { computed, onMounted, ref } from 'vue'
import api, { errorMessage } from '@/lib/api'
import {
  formatDate,
  formatTime,
  todayIso,
  TRIP_TYPE_DESCRIPTIONS,
  TRIP_TYPE_LABELS,
} from '@/lib/format'
import {
  dateIsWithinTrip,
  getTripEndDate,
  getTripStartDate,
  rangesOverlap,
  requesterName,
  tripDateRange,
  tripType,
  vehicleName,
} from '@/lib/trips'
import BaseCard from '@/components/ui/BaseCard.vue'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import LoadError from '@/components/ui/LoadError.vue'
import TripList from '@/components/trip-schedule/TripList.vue'
import MonthCalendar from '@/components/trip-schedule/MonthCalendar.vue'
import WeekCalendar from '@/components/trip-schedule/WeekCalendar.vue'
import TripDetailsModal from '@/components/trip-schedule/TripDetailsModal.vue'

const trips = ref([])
const loading = ref(true)
const loadError = ref('')
const currentDate = ref(new Date())
const currentView = ref('month')
const currentTripType = ref('all')
const selectedDate = ref('')
const weekStart = ref(getSunday(new Date()))
const activeTrip = ref(null)
const activeTrips = ref([])
const activeDateLabel = ref('')

const viewOptions = [
  { value: 'month', label: 'Month' },
  { value: 'week', label: 'Week' },
]

const currentTripTypeLabel = computed(() =>
  currentTripType.value === 'all'
    ? 'All trips'
    : TRIP_TYPE_LABELS[currentTripType.value],
)
const calendarTheme = computed(() => currentTripType.value === 'exclusive' ? 'exclusive' : 'inclusive')
const tripTypeOptions = computed(() => [
  { value: 'all', label: `All trips (${trips.value.length})` },
  ...['inclusive', 'exclusive'].map((type) => ({
    value: type,
    label: `${TRIP_TYPE_DESCRIPTIONS[type]} (${trips.value.filter((trip) => tripType(trip) === type).length})`,
    dot: type === 'inclusive' ? 'bg-primary' : 'bg-secondary',
  })),
])

const filteredTrips = computed(() =>
  trips.value.filter((trip) => currentTripType.value === 'all' || tripType(trip) === currentTripType.value),
)
const monthName = computed(() => currentDate.value.toLocaleString('en-PH', { month: 'long' }))
const daysInMonth = computed(() =>
  new Date(currentDate.value.getFullYear(), currentDate.value.getMonth() + 1, 0).getDate(),
)
const firstDayOfMonth = computed(() =>
  new Date(currentDate.value.getFullYear(), currentDate.value.getMonth(), 1).getDay(),
)
const monthTrips = computed(() => {
  const year = currentDate.value.getFullYear()
  const month = currentDate.value.getMonth()
  const monthStart = toDateString(new Date(year, month, 1))
  const monthEnd = toDateString(new Date(year, month + 1, 0))

  return filteredTrips.value
    .filter((trip) => rangesOverlap(getTripStartDate(trip), getTripEndDate(trip), monthStart, monthEnd))
    .sort((a, b) =>
      getTripStartDate(a).localeCompare(getTripStartDate(b))
      || String(a.departure_time).localeCompare(String(b.departure_time)),
    )
})
const weekDays = computed(() =>
  Array.from({ length: 7 }, (_, index) => {
    const date = new Date(weekStart.value)
    date.setDate(date.getDate() + index)
    return {
      date: toDateString(date),
      number: date.getDate(),
      name: date.toLocaleDateString('en-PH', { weekday: 'short' }),
    }
  }),
)
const weekRange = computed(() => {
  const end = new Date(weekStart.value)
  end.setDate(end.getDate() + 6)
  const startLabel = weekStart.value.toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
  const endLabel = end.toLocaleDateString('en-PH', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
  })
  return `${startLabel}–${endLabel}`
})
const upcomingCount = computed(() => {
  const today = todayIso()
  return filteredTrips.value.filter((trip) =>
    ['scheduled', 'in_progress'].includes(trip.trip_status)
      && getTripEndDate(trip) >= today,
  ).length
})
const inProgressCount = computed(() =>
  filteredTrips.value.filter((trip) => trip.trip_status === 'in_progress').length,
)
const tripDetailRows = computed(() => {
  const trip = activeTrip.value
  if (!trip) return []

  return [
    { label: 'Trip type', value: TRIP_TYPE_LABELS[tripType(trip)] ?? '—' },
    { label: 'Date', value: tripDateRange(trip) },
    { label: 'Departure', value: formatTime(trip.departure_time) },
    { label: 'Estimated return', value: formatTime(trip.estimated_return_time) },
    { label: 'Vehicle', value: vehicleName(trip) },
    { label: 'Destination', value: trip.destination || '—' },
    { label: 'Purpose', value: trip.purpose || '—' },
    { label: 'Requester', value: requesterName(trip) },
    { label: 'Passengers', value: trip.vehicle_request?.number_of_passengers ?? '—' },
  ]
})

function getSunday(date) {
  const result = new Date(date)
  result.setHours(0, 0, 0, 0)
  result.setDate(result.getDate() - result.getDay())
  return result
}

function toDateString(date) {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}

async function fetchTrips() {
  loading.value = true
  loadError.value = ''

  try {
    const pageSize = 100
    let page = 1
    let lastPage = 1
    const assignedTrips = []

    do {
      const response = await api.get('/my-trips', {
        params: { page, per_page: pageSize },
      })
      const pageTrips = response.data?.data
      if (!Array.isArray(pageTrips)) {
        throw new Error('The My Trips API returned an unexpected response format.')
      }

      assignedTrips.push(...pageTrips)
      lastPage = Number(response.data?.meta?.last_page ?? 1)
      if (!Number.isInteger(lastPage) || lastPage < page) {
        throw new Error('The My Trips API returned invalid pagination metadata.')
      }
      page += 1
    } while (page <= lastPage)

    trips.value = assignedTrips
  } catch (error) {
    loadError.value = errorMessage(error, 'Unable to load your trip calendar.')
  } finally {
    loading.value = false
  }
}

function dateForDay(day) {
  return toDateString(new Date(currentDate.value.getFullYear(), currentDate.value.getMonth(), day))
}

function getTripsForDate(date) {
  return filteredTrips.value.filter((trip) => dateIsWithinTrip(date, trip))
}

function isScheduled(day) {
  return getTripsForDate(dateForDay(day)).length > 0
}

function getTripCountForDate(day) {
  return getTripsForDate(dateForDay(day)).length
}

function isToday(day) {
  return dateForDay(day) === todayIso()
}

function isSelectedDate(day) {
  return dateForDay(day) === selectedDate.value
}

function openDate(date) {
  const dateTrips = getTripsForDate(date)
  if (!dateTrips.length) return

  selectedDate.value = date
  activeTrips.value = dateTrips
  activeTrip.value = dateTrips[0]
  activeDateLabel.value = formatDate(date)
}

function openDay(day) {
  openDate(dateForDay(day))
}

function openTripModal(trip) {
  activeTrips.value = [trip]
  activeTrip.value = trip
  activeDateLabel.value = tripDateRange(trip)
}

function selectModalTrip(trip) {
  activeTrip.value = trip
}

function closeTripModal() {
  activeTrip.value = null
  activeTrips.value = []
  activeDateLabel.value = ''
}

function changeMonth(offset) {
  currentDate.value = new Date(
    currentDate.value.getFullYear(),
    currentDate.value.getMonth() + offset,
    1,
  )
}

function changeWeek(offset) {
  const nextWeek = new Date(weekStart.value)
  nextWeek.setDate(nextWeek.getDate() + offset * 7)
  weekStart.value = getSunday(nextWeek)
  currentDate.value = new Date(weekStart.value)
}

function isNewTrip() {
  return false
}

onMounted(fetchTrips)
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">My Trip Calendar</h1>
        <p class="mt-1 text-small text-ink-muted">Calendar of trips assigned to you.</p>
      </div>
      <div class="page-actions">
        <RefreshButton :loading="loading" label="Refresh my trip calendar" @click="fetchTrips" />
      </div>
    </div>

    <div class="responsive-grid">
      <div class="stat-card">
        <span class="text-small text-ink-muted">Assigned trips</span>
        <p class="mt-2 text-2xl font-bold">{{ filteredTrips.length }}</p>
      </div>
      <div class="stat-card">
        <span class="text-small text-ink-muted">Upcoming trips</span>
        <p class="mt-2 text-2xl font-bold">{{ upcomingCount }}</p>
      </div>
      <div class="stat-card">
        <span class="text-small text-ink-muted">In progress</span>
        <p class="mt-2 text-2xl font-bold">{{ inProgressCount }}</p>
      </div>
    </div>

    <SegmentedControl v-model="currentTripType" :options="tripTypeOptions" label="Trip type" />
    <SegmentedControl v-model="currentView" :options="viewOptions" label="Calendar view" />

    <LoadError :message="loadError" @retry="fetchTrips" />

    <div v-if="loading" class="flex justify-center p-12" aria-label="Loading assigned trips">
      <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
    </div>

    <template v-else-if="currentView === 'month'">
      <MonthCalendar
        :trip-type="calendarTheme"
        :month-name="monthName"
        :year="currentDate.getFullYear()"
        :first-day-of-month="firstDayOfMonth"
        :days-in-month="daysInMonth"
        :is-scheduled="isScheduled"
        :get-trip-count-for-date="getTripCountForDate"
        :get-calendar-date-for-day="dateForDay"
        :is-today="isToday"
        :is-selected-date="isSelectedDate"
        :has-new-trip-on-date="() => false"
        :is-highlighted="() => false"
        multiple-trip-label="View trips"
        @change-month="changeMonth"
        @open-day="openDay"
      />
      <TripList
        :title="`${currentTripTypeLabel} assigned trips`"
        :subtitle="`${monthName} ${currentDate.getFullYear()}`"
        empty-message="No assigned trips for this month."
        :trips="monthTrips"
        :total-count="monthTrips.length"
        :is-new-trip="isNewTrip"
        @open-trip="openTripModal"
      />
    </template>

    <WeekCalendar
      v-else
      :trip-type="calendarTheme"
      :week-range="weekRange"
      :week-days="weekDays"
      :get-trips-for-date="getTripsForDate"
      :is-new-trip="isNewTrip"
      @change-week="changeWeek"
      @open-date="openDate"
      @open-trip="openTripModal"
    />

    <TripDetailsModal
      :trip="activeTrip"
      :trips="activeTrips"
      :date-label="activeDateLabel"
      :rows="tripDetailRows"
      :is-new-trip="isNewTrip"
      @select-trip="selectModalTrip"
      @close="closeTripModal"
    />
  </div>
</template>
