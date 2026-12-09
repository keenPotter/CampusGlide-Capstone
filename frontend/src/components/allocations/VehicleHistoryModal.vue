<script setup>
import { ref, watch } from 'vue'
import api, { errorMessage } from '@/lib/api'
import { formatDate, formatDateTime } from '@/lib/format'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import LoadError from '@/components/ui/LoadError.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'

const props = defineProps({
  open: { type: Boolean, default: false },
  vehicle: { type: Object, default: null },
})

const emit = defineEmits(['close'])

const events = ref([])
const meta = ref({ current_page: 1, last_page: 1, total: 0 })
const loading = ref(false)
const loadError = ref('')
let activeLoad = 0

const typeLabels = {
  audit: 'Vehicle change',
  trip: 'Trip',
  maintenance: 'Maintenance',
  fuel: 'Fuel',
  inspection: 'Inspection',
  post_travel: 'Post-travel report',
}

function formatEventDate(event) {
  return event.type === 'audit'
    ? formatDateTime(event.occurred_at)
    : formatDate(event.occurred_at)
}

async function loadHistory(page = 1) {
  if (!props.vehicle?.id) return

  const loadId = ++activeLoad
  loading.value = true
  loadError.value = ''

  try {
    const response = await api.get(`/vehicles/${props.vehicle.id}/history`, {
      params: { page },
    })
    if (loadId !== activeLoad) return

    events.value = response.data?.data ?? []
    meta.value = response.data?.meta ?? meta.value
  } catch (error) {
    if (loadId === activeLoad) {
      loadError.value = errorMessage(error, 'Unable to load vehicle history.')
    }
  } finally {
    if (loadId === activeLoad) loading.value = false
  }
}

watch(
  () => [props.open, props.vehicle?.id],
  ([isOpen, vehicleId]) => {
    if (isOpen && vehicleId) {
      loadHistory()
    } else {
      activeLoad += 1
      loading.value = false
    }
  },
  { immediate: true },
)
</script>

<template>
  <BaseModal
    :open="open"
    title="Vehicle history"
    :subtitle="vehicle ? `${vehicle.vehicle_model} · ${vehicle.plate_number}` : ''"
    @close="emit('close')"
  >
    <div v-if="loading" class="flex justify-center py-10" aria-label="Loading vehicle history">
      <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
    </div>
    <LoadError v-else-if="loadError" :message="loadError" @retry="loadHistory(meta.current_page)" />
    <EmptyState
      v-else-if="!events.length"
      title="No history found"
      message="Trips, maintenance, fuel, inspections, and vehicle changes will appear here."
    />
    <div v-else class="max-h-[55vh] overflow-y-auto">
      <ol class="divide-y divide-line">
        <li v-for="event in events" :key="event.id" class="py-4 first:pt-0 last:pb-0">
          <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
            <div class="min-w-0">
              <p class="text-small font-semibold text-ink">{{ event.title }}</p>
              <p class="mt-1 break-words text-small text-ink-muted">
                {{ event.description || typeLabels[event.type] }}
              </p>
              <p v-if="event.actor" class="mt-1 text-small text-ink-muted">
                Recorded by {{ event.actor }}
              </p>
            </div>
            <span class="shrink-0 text-small text-ink-muted">
              {{ formatEventDate(event) }}
            </span>
          </div>
        </li>
      </ol>
    </div>
    <PaginationBar v-if="!loading && events.length" :meta="meta" @change="loadHistory" />

    <template #footer>
      <BaseButton @click="emit('close')">Close</BaseButton>
    </template>
  </BaseModal>
</template>
