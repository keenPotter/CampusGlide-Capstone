import { computed, onMounted, ref, watch } from 'vue'
import api, { errorMessage } from '@/lib/api'
import { formatDate, formatTime, parseDate, toDateString, TRIP_TYPE_LABELS } from '@/lib/format'
import {
  dateIsWithinTrip,
  driverContact,
  driverName,
  getTripEndDate,
  getTripStartDate,
  isScheduledTrip,
  rangesOverlap,
  requesterName,
  tripDateRange,
  tripType,
  vehicleName,
} from '@/lib/trips'

function getSunday(date) {
  const result = new Date(date)
  result.setHours(0, 0, 0, 0)
  result.setDate(result.getDate() - result.getDay())
  return result
}

function monthShort(date) {
  return date.toLocaleString('en-PH', { month: 'short' })
}

export function useTripSchedule({ tripsEndpoint = '/trips' } = {}) {
  const PAGE_SIZE = 10
  const currentView = ref('month')
  const currentTripType = ref('inclusive')
  const currentDate = ref(new Date())
  const selectedDate = ref('')
  const weekStart = ref(getSunday(new Date()))
  const scheduledTrips = ref([])
  const activeTrip = ref(null)
  const activeTrips = ref([])
  const activeDateLabel = ref('')
  const listSearch = ref('')
  const listStatus = ref('')
  const listMonth = ref('')
  const listYear = ref('')
  const listMonthFrom = ref('')
  const listMonthTo = ref('')
  const listYearFrom = ref('')
  const listYearTo = ref('')
  const listPage = ref(1)
  const tripListItems = ref([])
  const tripListMeta = ref({ current_page: 1, last_page: 1, total: 0 })
  const tripListLoading = ref(false)
  const tripListError = ref('')
  const loading = ref(true)
  const loadError = ref('')

  const viewedIds = ref([])

  const currentTripTypeLabel = computed(() => TRIP_TYPE_LABELS[currentTripType.value])

  /* ================= DATA ================= */

  async function fetchTrips() {
    loading.value = true
    loadError.value = ''
    try {
      const [trips, { data: viewPayload }] = await Promise.all([
        fetchAllTrips(),
        api.get('/trip-views'),
      ])
      if (!Array.isArray(viewPayload?.trip_ids)) {
        loadError.value = 'The trip views API returned an unexpected response format.'
        return
      }

      viewedIds.value = viewPayload.trip_ids.map(Number)

      const normalizeTrip = (trip) => ({
        ...trip,
        vehicle_request: trip?.vehicle_request || trip?.vehicleRequest || null,
      })
      const normalizedTrips = trips.map(normalizeTrip)
      const refreshedById = new Map(normalizedTrips.map((trip) => [Number(trip.id), trip]))
      scheduledTrips.value = normalizedTrips
      activeTrips.value = activeTrips.value.map(
        (trip) => refreshedById.get(Number(trip.id)) || trip,
      )

      const activeTripId = Number(activeTrip.value?.id)
      if (activeTripId) {
        const refreshedActiveTrip = refreshedById.get(activeTripId)
        if (refreshedActiveTrip) {
          activeTrip.value = refreshedActiveTrip
        } else if (tripsEndpoint === '/trips') {
          const { data: payload } = await api.get(`/trips/${activeTripId}`)
          const detailTrip = normalizeTrip(payload?.data ?? payload)
          if (Number(detailTrip?.id) === activeTripId) {
            activeTrip.value = detailTrip
            activeTrips.value = activeTrips.value.map((trip) =>
              Number(trip.id) === activeTripId ? detailTrip : trip,
            )
          }
        }
      }

      const invalidTypeTrips = scheduledTrips.value.filter((trip) => !tripType(trip))
      if (invalidTypeTrips.length) {
        console.warn(
          'Trip Schedule: trips excluded because their vehicle request has no valid trip_type:',
          invalidTypeTrips.map((trip) => trip.id),
        )
      }
    } catch (error) {
      console.error(error)
      loadError.value = errorMessage(error, 'Unable to load scheduled trips.')
    } finally {
      loading.value = false
    }
  }

  async function fetchAllTrips() {
    const pageSize = 100
    const trips = []
    let page = 1
    let lastPage = 1

    do {
      const { data: payload } = await api.get(tripsEndpoint, {
        params: { page, per_page: pageSize },
      })
      const rows = Array.isArray(payload?.data)
        ? payload.data
        : Array.isArray(payload)
          ? payload
          : Array.isArray(payload?.trips)
            ? payload.trips
            : null

      if (!rows) {
        throw new Error('The trips API returned an unexpected response format.')
      }

      trips.push(...rows)
      lastPage = Number(payload?.meta?.last_page ?? 1)
      if (!Number.isInteger(lastPage) || lastPage < page) {
        throw new Error('The trips API returned invalid pagination metadata.')
      }
      page += 1
    } while (page <= lastPage)

    return trips
  }

  const filteredTrips = computed(() =>
    scheduledTrips.value.filter((trip) => {
      const type = tripType(trip)
      return isScheduledTrip(trip) && type !== null && type === currentTripType.value
    }),
  )

  // Totals for the Inclusive/Exclusive switch.
  // Count only trips that qualify for the schedule.
  const exclusiveTripCount = computed(() =>
    scheduledTrips.value.filter(
      (trip) => isScheduledTrip(trip) && tripType(trip) === 'exclusive',
    ).length,
  )
  const inclusiveTripCount = computed(() =>
    scheduledTrips.value.filter(
      (trip) => isScheduledTrip(trip) && tripType(trip) === 'inclusive',
    ).length,
  )

  const scheduledTripList = computed(() =>
    // Newest first (higher id = created later).
    [...filteredTrips.value].sort((a, b) => Number(b.id) - Number(a.id)),
  )

  async function fetchTripList() {
    tripListLoading.value = true
    tripListError.value = ''

    try {
      const { data } = await api.get(tripsEndpoint, {
        params: {
          per_page: PAGE_SIZE,
          page: listPage.value,
          trip_type: currentTripType.value,
          status: listStatus.value || undefined,
          month: listMonth.value || undefined,
          year: listYear.value || undefined,
          month_from: listMonthFrom.value || undefined,
          month_to: listMonthTo.value || undefined,
          year_from: listYearFrom.value || undefined,
          year_to: listYearTo.value || undefined,
          search: listSearch.value.trim() || undefined,
        },
      })

      tripListItems.value = (data?.data ?? []).map((trip) => ({
        ...trip,
        vehicle_request: trip?.vehicle_request || trip?.vehicleRequest || null,
      }))
      tripListMeta.value = data?.meta ?? { current_page: 1, last_page: 1, total: 0 }
    } catch (error) {
      tripListError.value = errorMessage(error, 'Unable to load scheduled trips.')
    } finally {
      tripListLoading.value = false
    }
  }

  watch([currentView, currentTripType, listSearch, listStatus, listMonth, listYear, listMonthFrom, listMonthTo, listYearFrom, listYearTo], () => {
    if (listPage.value !== 1) {
      listPage.value = 1
    } else if (currentView.value === 'list') {
      fetchTripList()
    }
  })

  watch(listPage, (nextPage, previousPage) => {
    if (nextPage !== previousPage && currentView.value === 'list') fetchTripList()
  })

  function changeTripListPage(page) {
    listPage.value = page
  }

  const upcomingTripCount = computed(() => {
    const today = parseDate(toDateString(new Date()))
    return filteredTrips.value.filter((trip) => parseDate(getTripEndDate(trip)) >= today).length
  })

  const newTripCount = computed(() => filteredTrips.value.filter(isNewTrip).length)

  onMounted(fetchTrips)

  function isNewTrip(trip) {
    return !viewedIds.value.includes(Number(trip?.id))
  }

  function markTripViewed(trip) {
    if (!trip?.id) return
    const tripId = Number(trip.id)
    if (viewedIds.value.includes(tripId)) return

    viewedIds.value = [...viewedIds.value, tripId]
    api.post(`/trips/${tripId}/view`).catch((error) => {
      viewedIds.value = viewedIds.value.filter((id) => id !== tripId)
      loadError.value = errorMessage(error, 'Unable to record that you viewed this trip.')
    })
  }

  /* ================= MONTH ================= */

  const monthName = computed(() =>
    currentDate.value.toLocaleString('en-PH', { month: 'long' }),
  )
  const daysInMonth = computed(() =>
    new Date(currentDate.value.getFullYear(), currentDate.value.getMonth() + 1, 0).getDate(),
  )
  const firstDayOfMonth = computed(() =>
    new Date(currentDate.value.getFullYear(), currentDate.value.getMonth(), 1).getDay(),
  )

  function dateForDay(day) {
    return toDateString(
      new Date(currentDate.value.getFullYear(), currentDate.value.getMonth(), day),
    )
  }

  function changeMonth(offset) {
    currentDate.value = new Date(
      currentDate.value.getFullYear(),
      currentDate.value.getMonth() + offset,
      1,
    )
  }

  function isToday(day) {
    return dateForDay(day) === toDateString(new Date())
  }

  function isSelectedDate(day) {
    return dateForDay(day) === selectedDate.value
  }

  function getTripsForDate(date) {
    return filteredTrips.value.filter((trip) => dateIsWithinTrip(date, trip))
  }

  function isScheduled(day) {
    return getTripsForDate(dateForDay(day)).length > 0
  }

  function hasNewTripOnDate(day) {
    return getTripsForDate(dateForDay(day)).some(isNewTrip)
  }

  function getTripCountForDate(day) {
    return getTripsForDate(dateForDay(day)).length
  }

  function openDate(date) {
    const trips = getTripsForDate(date)
    if (!trips.length) return

    activeTrips.value = trips
    activeTrip.value = trips[0]
    activeDateLabel.value = formatDate(date)
    selectedDate.value = date
    // Opening a date means the user has seen every trip listed for that date.
    trips.forEach(markTripViewed)
  }

  function openDay(day) {
    openDate(dateForDay(day))
  }

  const monthTrips = computed(() => {
    const year = currentDate.value.getFullYear()
    const month = currentDate.value.getMonth()
    const monthStart = toDateString(new Date(year, month, 1))
    const monthEnd = toDateString(new Date(year, month + 1, 0))

    return scheduledTripList.value.filter((trip) =>
      rangesOverlap(getTripStartDate(trip), getTripEndDate(trip), monthStart, monthEnd),
    )
  })

  /* ================= WEEK ================= */

  const weekDays = computed(() =>
    Array.from({ length: 7 }, (_, i) => {
      const date = new Date(weekStart.value)
      date.setDate(weekStart.value.getDate() + i)
      return {
        date: toDateString(date),
        number: date.getDate(),
        name: date.toLocaleDateString('en-PH', { weekday: 'short' }),
      }
    }),
  )

  const weekRange = computed(() => {
    const start = weekStart.value
    const end = new Date(start)
    end.setDate(start.getDate() + 6)
    const endLabel =
      start.getMonth() === end.getMonth() ? end.getDate() : `${monthShort(end)} ${end.getDate()}`
    return `${monthShort(start)} ${start.getDate()}–${endLabel}, ${end.getFullYear()}`
  })

  function changeWeek(offset) {
    const date = new Date(weekStart.value)
    date.setDate(date.getDate() + offset * 7)
    weekStart.value = getSunday(date)
  }

  /* ================= MODAL ================= */

  function openTripModal(trip) {
    if (!trip) return
    activeTrips.value = [trip]
    activeTrip.value = trip
    activeDateLabel.value = tripDateRange(trip)
    markTripViewed(trip)
  }

  function selectModalTrip(trip) {
    if (!trip) return
    activeTrip.value = trip
    markTripViewed(trip)
  }

  function closeTripModal() {
    activeTrip.value = null
    activeTrips.value = []
    activeDateLabel.value = ''
  }

  const tripDetailRows = computed(() => {
    const trip = activeTrip.value
    if (!trip) return []

    return [
      { label: 'Trip type', value: TRIP_TYPE_LABELS[tripType(trip)] ?? 'Unknown type' },
      { label: 'Requester', value: requesterName(trip) },
      { label: 'Date', value: tripDateRange(trip) },
      { label: 'Departure', value: formatTime(trip.departure_time) },
      { label: 'Estimated return', value: formatTime(trip.estimated_return_time) },
      { label: 'Vehicle', value: vehicleName(trip) },
      { label: 'Driver', value: driverName(trip) },
      { label: 'Driver contact', value: driverContact(trip) },
      { label: 'Destination', value: trip.destination || '—' },
      { label: 'Purpose', value: trip.purpose || '—' },
      { label: 'Passengers', value: trip.vehicle_request?.number_of_passengers ?? '—' },
    ]
  })

  return {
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
    exclusiveTripCount,
    inclusiveTripCount,
    scheduledTripList,
    listSearch,
    listStatus,
    listMonth,
    listYear,
    listMonthFrom,
    listMonthTo,
    listYearFrom,
    listYearTo,
    tripListItems,
    tripListMeta,
    tripListLoading,
    tripListError,
    fetchTripList,
    changeTripListPage,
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
    getCalendarDateForDay: dateForDay,
    isScheduled,
    getTripCountForDate,
    hasNewTripOnDate,
    getTripsForDate,
    openDay,
    openDate,
    openTripModal,
    selectModalTrip,
    closeTripModal,
    isNewTrip,
  }
}