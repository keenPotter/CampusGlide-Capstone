import { computed, ref } from 'vue'
import api, { unwrap } from '@/lib/api'
import { vehicleLabel } from '@/lib/format'

// One vehicle list for every page (filters, forms, the Allocations fleet card).
// It comes from GET /vehicles: active vehicles, sorted by plate number.
const vehicles = ref([])
let pending = null

function toList(data) {
  return Array.isArray(data) ? data : (data?.data ?? [])
}

export function useVehicles() {
  async function loadVehicles({ force = false } = {}) {
    if (pending && !force) return pending

    pending = api
      .get('/vehicles')
      .then((response) => {
        vehicles.value = toList(unwrap(response))
        return vehicles.value
      })
      .catch((error) => {
        pending = null
        throw error
      })

    return pending
  }

  const vehicleOptions = computed(() =>
    vehicles.value.map((vehicle) => ({ value: String(vehicle.id), label: vehicleLabel(vehicle) })),
  )

  return { vehicles, vehicleOptions, loadVehicles }
}
