import { computed, onMounted, ref } from 'vue'
import api, { errorMessage, unwrap } from '@/lib/api'
import { useAuthStore } from '@/stores/auth'
import { todayIso } from '@/lib/format'
import { ACTIVE_STATUSES, findConflicts, resourceState } from '@/lib/allocations'
import { useVehicles } from '@/composables/useVehicles'

/**
 * Data for the allocation pages.
 * Faculty get their own allocations and Date Change Requests.
 * Administrators and staff also get the vehicle and driver lists.
 */
export function useAllocations() {
  const auth = useAuthStore()

  // Administrators and staff use the full allocation page.
  const canManage = computed(() => auth.isAdministratorOrStaff)

  const allocations = ref([])
  const dateChanges = ref([])
  const approvedRequests = ref([])

  // Administrators and staff only. Vehicles are the same list every page uses (GET /vehicles).
  const { vehicles, loadVehicles } = useVehicles()
  const drivers = ref([])
  const admins = ref([])

  const loading = ref(true)
  const loadError = ref('')

  /* ================= DATA ================= */

  async function load() {
    loading.value = true
    loadError.value = ''

    try {
      // The allocation list goes first. The backend also marks finished trips as completed
      // on this call, so the other lists below already show the updated status.
      const allocationRows = unwrap(await api.get('/allocations', { params: { per_page: 100 } }))

      const [, changeResponse, optionsResponse, adminsResponse, approvedResponse] = await Promise.all([
        canManage.value ? loadVehicles({ force: true }) : Promise.resolve(null),
        auth.canManageTrips ? api.get('/reschedule-requests') : Promise.resolve(null),
        canManage.value
          ? api.get('/allocation-options', { params: { skip_completion: 1 } })
          : Promise.resolve(null),
        canManage.value ? api.get('/admins') : Promise.resolve(null),
        canManage.value ? api.get('/vehicle-requests/approved') : Promise.resolve(null),
      ])
      const changeRows = changeResponse ? unwrap(changeResponse) : []

      allocations.value = allocationRows
      dateChanges.value = changeRows

      if (canManage.value) {
        const options = unwrap(optionsResponse)
        drivers.value = options.drivers
        admins.value = unwrap(adminsResponse)
        approvedRequests.value = unwrap(approvedResponse)
      }
    } catch (error) {
      loadError.value = errorMessage(error, 'Unable to load allocations.')
    } finally {
      loading.value = false
    }
  }

  onMounted(load)

  // A vehicle added, edited or removed on the allocation page updates the list right away.
  // (Drivers are managed with their Driver accounts on the Users page.)
  function addVehicle(vehicle) {
    vehicles.value = [...vehicles.value, vehicle]
  }

  function updateVehicle(vehicle) {
    vehicles.value = vehicles.value.map((item) => (item.id === vehicle.id ? { ...item, ...vehicle } : item))
  }

  function removeVehicles(ids) {
    const gone = new Set(ids)
    vehicles.value = vehicles.value.filter((item) => !gone.has(item.id))
  }

  /* ================= DERIVED DATA ================= */

  const activeAllocations = computed(() =>
    allocations.value.filter((allocation) => ACTIVE_STATUSES.includes(allocation.status)),
  )

  const counts = computed(() => {
    const result = { scheduled: 0, in_progress: 0, completed: 0 }
    allocations.value.forEach((allocation) => {
      if (result[allocation.status] !== undefined) result[allocation.status]++
    })
    return result
  })

  const pendingDateChanges = computed(() =>
    dateChanges.value.filter((item) => item.status === 'pending'),
  )

  // allocation id -> its pending Date Change Request
  const pendingByAllocation = computed(() =>
    Object.fromEntries(pendingDateChanges.value.map((item) => [item.allocation_id, item])),
  )

  /* ================= CONFLICTS (administrators and staff) ================= */

  const conflicts = computed(() => findConflicts(activeAllocations.value))

  const conflictedAllocations = computed(() =>
    allocations.value.filter((allocation) => conflicts.value[allocation.id]),
  )

  const conflictTexts = computed(() => [
    ...new Set(conflictedAllocations.value.map((allocation) => conflicts.value[allocation.id].text)),
  ])

  // Availability is checked for today; admin-set periods and maintenance take precedence.
  const vehicleList = computed(() => {
    const today = todayIso()
    return vehicles.value.map((vehicle) => ({
      ...vehicle,
      // Vehicles under maintenance (or retired) cannot be assigned: grey dot.
      state: vehicle.available === false
        ? 'unavailable'
        : ['maintenance', 'retired'].includes(vehicle.status)
          ? 'grey'
          : resourceState('vehicle', vehicle.id, activeAllocations.value, today),
    }))
  })

  const driverList = computed(() => {
    const today = todayIso()
    return drivers.value.map((driver) => ({
      ...driver,
      state: driver.available === false
        ? 'unavailable'
        : resourceState('driver', driver.id, activeAllocations.value, today),
    }))
  })

  /* ================= SUMMARY (administrators and staff) ================= */

  // Only trips with an allocation belong on this page.
  const summaryRows = computed(() => {
    const fromAllocation = (allocation, extra) => ({
      allocation,
      requestId: allocation.vehicle_request?.id,
      destination: allocation.trip?.destination,
      requester: allocation.vehicle_request?.requester,
      bookingSource: allocation.vehicle_request?.booking_source,
      requesterDepartment: allocation.vehicle_request?.requester_department,
      requesterContact: allocation.vehicle_request?.requester_contact,
      // The trip type is the one the faculty member chose on the request form.
      tripType: allocation.vehicle_request?.trip_type,
      passengers: allocation.vehicle_request?.number_of_passengers,
      date: allocation.trip?.trip_date,
      time: allocation.trip?.departure_time,
      ...extra,
    })

    return allocations.value.map((allocation) =>
      fromAllocation(allocation, { key: `a${allocation.id}`, kind: 'allocation' }),
    )
  })

  return {
    allocations,
    dateChanges,
    approvedRequests,
    vehicles,
    drivers,
    admins,
    loading,
    loadError,
    activeAllocations,
    counts,
    pendingDateChanges,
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
  }
}