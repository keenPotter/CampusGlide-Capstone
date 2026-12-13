<script setup>
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import TripTypeBadge from '@/components/ui/TripTypeBadge.vue'
import DriverStatusPanel from '@/components/trip-schedule/DriverStatusPanel.vue'
import { formatTime } from '@/lib/format'
import { driverName, tripType, vehicleName } from '@/lib/trips'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()

defineProps({
  trip: { type: Object, default: null },
  trips: { type: Array, default: () => [] },
  dateLabel: { type: String, default: '' },
  rows: { type: Array, default: () => [] },
  isNewTrip: { type: Function, required: true },
  // Admins and staff (and the assigned driver) can send driver status updates from here.
  canUpdateStatus: { type: Boolean, default: false },
})

defineEmits(['close', 'select-trip', 'status-updated'])
</script>

<template>
  <BaseModal
    :open="Boolean(trip)"
    :title="dateLabel || trip?.destination || 'Trip details'"
    :subtitle="trips.length > 1 ? `${trips.length} trips scheduled for this date` : 'Scheduled trip'"
    @close="$emit('close')"
  >
    <template v-if="trip">
      <div v-if="trips.length > 1" class="mb-4 flex max-h-56 flex-col gap-2 overflow-y-auto">
        <button
          v-for="item in trips"
          :key="item.id"
          type="button"
          class="flex w-full items-center gap-3 rounded-card border p-3 text-left"
          :class="
            item.id === trip.id
              ? 'border-primary bg-primary-50'
              : 'border-line bg-white hover:bg-neutral-50'
          "
          @click="$emit('select-trip', item)"
        >
          <TripTypeBadge :type="tripType(item)" />
          <span class="min-w-0 flex-1">
            <strong class="block truncate text-small">
              {{ item.destination || 'Destination not specified' }}
            </strong>
            <span class="block truncate text-small text-ink-muted">
              {{ formatTime(item.departure_time) }} · {{ vehicleName(item) }} · {{ driverName(item) }}
            </span>
          </span>
          <span
            v-if="isNewTrip(item)"
            class="h-2 w-2 shrink-0 rounded-full bg-red-500"
            aria-label="Unviewed trip"
          />
          <svg class="h-4 w-4 shrink-0 text-ink-muted transition-transform duration-200" :class="item.id === trip.id ? 'rotate-90' : ''" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="m7 4 6 6-6 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
          </svg>
        </button>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <TripTypeBadge :type="tripType(trip)" />
        <StatusBadge :status="trip.trip_status || 'scheduled'" />
      </div>

      <h3 class="mt-2 text-section-title">{{ trip.destination || 'Trip details' }}</h3>

      <dl class="mt-3 divide-y divide-line border-t border-line">
        <div v-for="row in rows" :key="row.label" class="flex items-start justify-between gap-4 py-2.5">
          <dt class="text-small text-ink-muted">{{ row.label }}</dt>
          <dd class="max-w-[62%] break-words text-right text-small font-medium">{{ row.value }}</dd>
        </div>
      </dl>

      <!-- Shared ride: the stops the driver makes and who rides along. -->
      <div v-if="trip.sharing?.is_shareable" class="mt-4 rounded-card border border-line p-3 text-small">
        <p class="font-semibold text-ink">Shared ride · {{ trip.sharing.route }} → {{ trip.sharing.farthest_stop }}</p>
        <p class="mt-1 text-ink-muted">
          Seats left: {{ trip.sharing.seats_left?.going ?? '—' }} going, {{ trip.sharing.seats_left?.return ?? '—' }} on the return
        </p>
        <ul v-if="trip.sharing.riders?.length" class="mt-2 flex flex-col gap-1">
          <li
            v-for="rider in trip.sharing.riders"
            :key="rider.id"
            class="rounded-card px-2 py-1"
            :class="rider.requester_id === auth.user?.id ? 'bg-primary-50 text-primary-800' : 'bg-surface text-ink'"
          >
            <strong>{{ rider.stop }}</strong> · {{ rider.requester }}
            <template v-if="rider.requester_id === auth.user?.id"> (your request)</template>
            · {{ rider.number_of_passengers }} pax · {{ rider.leg_label }}
          </li>
        </ul>
      </div>

      <DriverStatusPanel
        v-if="['scheduled', 'in_progress', 'completed'].includes(trip.trip_status)"
        class="mt-4"
        :trip="trip"
        :can-update="canUpdateStatus"
        @updated="$emit('status-updated', $event)"
      />
    </template>

    <template #footer>
      <BaseButton variant="outline" @click="$emit('close')">Close</BaseButton>
    </template>
  </BaseModal>
</template>