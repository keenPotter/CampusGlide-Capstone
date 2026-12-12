import { formatDate, formatTime, parseDate, toDateString } from '@/lib/format'

/** Trip statuses that still block a vehicle or driver. */
export const ACTIVE_STATUSES = ['scheduled', 'in_progress']

export function allocationStatusLabel(status) {
  if (status === 'in_progress') return 'Ongoing'
  if (status === 'completed') return 'Completed'
  return status === 'scheduled' ? 'Scheduled' : (status ?? '—')
}

// First and last day of a trip. A one-day trip ends on the day it starts.
function tripRange(allocation) {
  const start = allocation.trip?.trip_date
  const end = allocation.trip?.trip_end_date || start
  return { start, end }
}

// Two trips overlap when they share at least one day.
function overlaps(a, b) {
  const firstDates = tripRange(a)
  const secondDates = tripRange(b)
  if (!firstDates.start || !secondDates.start) return false

  const first = {
    start: `${firstDates.start}T${String(a.trip?.departure_time || '00:00:00').slice(0, 8)}`,
    end: `${firstDates.end}T${String(a.trip?.estimated_return_time || '23:59:59').slice(0, 8)}`,
  }
  const second = {
    start: `${secondDates.start}T${String(b.trip?.departure_time || '00:00:00').slice(0, 8)}`,
    end: `${secondDates.end}T${String(b.trip?.estimated_return_time || '23:59:59').slice(0, 8)}`,
  }

  return first.start < second.end && second.start < first.end
}

/**
 * Finds active allocations that use a driver or vehicle during overlapping trip times.
 * Returns { [allocationId]: { text, driverId, vehicleId } }.
 */
export function findConflicts(allocations) {
  const map = {}

  for (let i = 0; i < allocations.length; i++) {
    for (let j = i + 1; j < allocations.length; j++) {
      const a = allocations[i]
      const b = allocations[j]
      if (!overlaps(a, b)) continue
      if (canReuseInclusiveTrip(a, b)) continue

      const sameDriver = a.driver?.id && a.driver.id === b.driver?.id
      const sameVehicle = a.vehicle?.id && a.vehicle.id === b.vehicle?.id
      if (!sameDriver && !sameVehicle) continue
      if (sameDriver && sameVehicle && canShareExclusiveTrip(a, b, allocations)) continue

      const who = sameDriver ? a.driver.name : a.vehicle.vehicle_model
      const text = `${who} is assigned to 2 trips on ${formatDate(a.trip.trip_date)}`

      for (const item of [a, b]) {
        const entry = (map[item.id] ??= { text, driverId: null, vehicleId: null })
        if (sameDriver) entry.driverId = a.driver.id
        if (sameVehicle) entry.vehicleId = a.vehicle.id
      }
    }
  }

  return map
}

function canReuseInclusiveTrip(a, b) {
  return a.vehicle_request?.trip_type === 'inclusive'
    || b.vehicle_request?.trip_type === 'inclusive'
}

function canShareExclusiveTrip(a, b, allocations) {
  if (
    a.vehicle_request?.trip_type !== 'exclusive'
    || b.vehicle_request?.trip_type !== 'exclusive'
  ) return false

  const group = allocations.filter((item) =>
    item.vehicle?.id === a.vehicle?.id
    && item.driver?.id === a.driver?.id
    && item.vehicle_request?.trip_type === 'exclusive'
    && overlaps(a, item),
  )
  const capacity = Number(a.vehicle?.capacity)
  const passengers = group.reduce(
    (total, item) => total + Number(item.vehicle_request?.number_of_passengers),
    0,
  )

  return group.length > 1
    && Number.isFinite(capacity)
    && capacity > 0
    && Number.isFinite(passengers)
    && passengers <= capacity
}

/**
 * State of a vehicle or driver on the allocation page, for TODAY.
 * green = available
 * orange = has a scheduled trip today (the trip's dates include today)
 * red = on a trip right now (in progress)
 * @param {'vehicle'|'driver'} kind
 * @param {string} today "YYYY-MM-DD"
 */
export function resourceState(kind, id, activeAllocations, today) {
  // A trip whose driver reported "Back on campus" does not hold the vehicle or driver
  // until its planned pickup.
  const own = activeAllocations.filter(
    (allocation) =>
      allocation[kind]?.id === id && allocation.trip?.driver_status?.status !== 'back_on_campus',
  )

  if (own.some((allocation) => allocation.status === 'in_progress')) return 'red'

  const scheduledToday = own.some((allocation) => {
    const { start, end } = tripRange(allocation)
    return Boolean(start) && start <= today && today <= end
  })

  return scheduledToday ? 'orange' : 'green'
}

function tripContextDetails(context, counterpartLabel) {
  if (!context) return ''

  const tripType = context.trip_type
    ? `${context.trip_type.charAt(0).toUpperCase()}${context.trip_type.slice(1)}`
    : ''
  const destination = context.destination ? `Going to ${context.destination}` : ''
  const capacity = Number(context.capacity)
  const occupied = Number(context.occupied_seats ?? context.passengers)
  const hasSeatDetails = Number.isFinite(capacity) && capacity > 0 && Number.isFinite(occupied)
  const seats = hasSeatDetails
    ? `${occupied}/${capacity} seats used, ${Math.max(0, capacity - occupied)} left`
    : ''
  const counterpartName = counterpartLabel === 'Driver'
    ? context.driver_name
    : context.vehicle_label
  const counterpart = counterpartName ? `${counterpartLabel}: ${counterpartName}` : ''

  return [
    tripType,
    destination,
    seats,
    counterpart,
  ].filter(Boolean).join(' · ')
}

function allocationCountLabel(count) {
  return count > 0 ? ` (+${count})` : ''
}

/**
 * Turns the vehicle or driver list from /allocation-options into dropdown options.
 * Unavailable ones stay in the list but cannot be picked, and show the reason.
 */
export function availabilityOptions(items, selectedVehicle = null) {
  const requiredDriverId = selectedVehicle?.shared_trip?.driver_id

  return items.map((item) => {
    const matchesSharedTrip = Boolean(
      selectedVehicle?.shared_trip
      && String(item.id) === String(requiredDriverId)
      && String(item.shared_trip?.vehicle_id) === String(selectedVehicle.id),
    )
    const wrongDriverForVehicle = Boolean(selectedVehicle?.shared_trip && !matchesSharedTrip)
    const unavailable = (item.available === false && !matchesSharedTrip)
      || wrongDriverForVehicle
    const sharedTrip = item.shared_trip || item.active_trip
    const reason = selectedVehicle?.shared_trip && !matchesSharedTrip
      ? selectedVehicle.shared_trip.driver_name
        ? `Use ${selectedVehicle.shared_trip.driver_name} for the exclusive trip to ${selectedVehicle.shared_trip.destination || 'this destination'}`
        : `Choose the matching vehicle for the exclusive trip to ${selectedVehicle.shared_trip.destination || 'this destination'}`
      : item.unavailable_reason || ''
    const contactDetails = [
      item.contact_number,
      item.license_expiry_date ? `License expires ${formatDate(item.license_expiry_date)}` : null,
    ].filter(Boolean).join(' · ')
    const tripDetails = tripContextDetails(
      sharedTrip,
      'Vehicle',
    )
    const selectionDetail = selectedVehicle?.shared_trip && !matchesSharedTrip
      ? reason
      : unavailable && reason
        ? `Unavailable: ${reason}`
        : ''
    const detail = [
      contactDetails,
      tripDetails,
      selectionDetail,
      !tripDetails && item.availability_note,
    ].filter(Boolean).join(' · ')
    const primaryLabel = `${item.name || item.label}${allocationCountLabel(item.allocation_count || 0)}`

    return {
      value: item.id,
      primaryLabel,
      label: `${item.label}${allocationCountLabel(item.allocation_count || 0)}${unavailable
        ? ` — ${reason || 'Unavailable'}`
        : tripDetails
          ? ` — ${tripDetails}`
          : item.availability_note
            ? ` — ${item.availability_note}`
            : ''}`,
      detail,
      disabled: unavailable,
    }
  })
}

export function vehicleAvailabilityOptions(items, passengerCount = null) {
  return items.map((item) => {
    const hasCapacity = item.capacity !== null
      && item.capacity !== undefined
      && String(item.capacity).trim() !== ''
    const exceedsCapacity = hasCapacity
      && passengerCount !== null
      && passengerCount !== undefined
      && passengerCount !== ''
      && Number(passengerCount) > Number(item.capacity)
    const label = `${item.vehicle_model} (${item.plate_number}) - ${
      hasCapacity ? `${item.capacity} seats` : 'Capacity not specified'
    }`
    const unavailableReason = item.available === false
      ? item.unavailable_reason
      : exceedsCapacity
        ? `Insufficient capacity: ${item.capacity} seats for ${passengerCount} passengers`
        : null
    const tripDetails = tripContextDetails(
      item.shared_trip || item.active_trip,
      'Driver',
    )
    const detail = [
      tripDetails,
      unavailableReason ? `Unavailable: ${unavailableReason}` : '',
      !tripDetails && !unavailableReason ? item.availability_note || 'Available' : '',
    ].filter(Boolean).join(' · ')
    const primaryLabel = `${item.vehicle_model} · ${item.plate_number}${
      hasCapacity ? ` · ${item.capacity} seats` : ''
    }${allocationCountLabel(item.allocation_count || 0)}`

    return {
      value: item.id,
      primaryLabel,
      label: `${label}${allocationCountLabel(item.allocation_count || 0)} — ${detail}`,
      detail,
      disabled: item.available === false || exceedsCapacity,
    }
  })
}

export function seatingCapacityWarning(passengerCount, capacity, remainingSeats = null) {
  if (
    passengerCount === null
    || passengerCount === undefined
    || passengerCount === ''
    || capacity === null
    || capacity === undefined
    || String(capacity).trim() === ''
  ) {
    return ''
  }

  const passengers = Number(passengerCount)
  const seats = Number(capacity)
  if (!Number.isFinite(passengers) || !Number.isFinite(seats) || seats <= 0) {
    return ''
  }

  if (remainingSeats !== null && remainingSeats !== undefined) {
    const remaining = Number(remainingSeats)
    if (Number.isFinite(remaining) && passengers === remaining) {
      return `This request will use all ${remaining} remaining seats on the shared exclusive trip.`
    }

    return ''
  }

  if (passengers === seats) return `This trip will use all ${seats} seats.`
  if (passengers < seats) return ''

  return `This vehicle has ${seats} seats, but this trip has ${passengers} passengers. Choose a vehicle with enough capacity.`
}

/**
 * The date range of a trip when it starts on `newStart` instead.
 * The end date moves by the same number of days.
 */
export function shiftedRange(start, end, newStart) {
  const shift = Math.round((parseDate(newStart) - parseDate(start)) / 86400000)
  const last = parseDate(end || start)
  last.setDate(last.getDate() + shift)

  return { start: newStart, end: toDateString(last) }
}

/** "Oct 12, 2026 · 7:30 AM" */
export function whenText(date, time) {
  return `${date ? formatDate(date) : '—'}${time ? ` · ${formatTime(time)}` : ''}`
}

/** 7 -> "REQ-007" */
export function requestNumber(id) {
  return `REQ-${String(id).padStart(3, '0')}`
}

/** 1 -> "1 passenger", 5 -> "5 passengers", missing -> "—" */
export function passengerText(count) {
  if (count === null || count === undefined || count === '') return '—'
  return `${count} ${Number(count) === 1 ? 'passenger' : 'passengers'}`
}

/**
 * The conflicts the backend sends with a 422 response, as a list, or null.
 * One response can hold a vehicle conflict and a driver conflict together.
 */
export function conflictOf(error) {
  if (error?.response?.status !== 422) return null

  const data = error.response.data
  if (Array.isArray(data?.conflicts) && data.conflicts.length) return data.conflicts
  if (data?.conflict) return [data.conflict]

  return null
}

/**
 * A trip request can be printed only for an approved request
 * that has a vehicle and a driver assigned. The backend checks this too.
 */
export function canPrint(allocation) {
  return (
    allocation?.vehicle_request?.status === 'approved' &&
    Boolean(allocation.vehicle?.id) &&
    Boolean(allocation.driver?.id)
  )
}

/**
 * Reassign is for scheduled trips only. A trip that is in progress or
 * completed can no longer be reassigned.
 */
export function canReassign(allocation) {
  return allocation?.status === 'scheduled'
}