<script setup>
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import SegmentedControl from '@/components/ui/SegmentedControl.vue'
import TripActivityReport from '@/components/reports/TripActivityReport.vue'
import MaintenanceReport from '@/components/reports/MaintenanceReport.vue'

// Reports page: one tab per report. Each tab has its own filters, totals and Print / Send,
// and puts its buttons in this header (#report-actions).
// The open tab is kept in the URL (?tab=maintenance) so shared reports open on the right tab.
const route = useRoute()
const router = useRouter()

const tabs = [
  { value: 'trips', label: 'Trip activity' },
  { value: 'maintenance', label: 'Maintenance' },
]

const tab = computed({
  get: () => (route.query.tab === 'maintenance' ? 'maintenance' : 'trips'),
  // Switching tabs starts fresh: filters from a shared report belong to its own tab.
  set: (value) => router.replace({ query: value === 'trips' ? {} : { tab: value } }),
})

const subtitle = computed(() =>
  tab.value === 'maintenance'
    ? 'Review maintenance history, print a report, or send it to another administrator.'
    : 'Review trips, print a report, or send it to another administrator.',
)
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">Reports</h1>
        <p class="mt-1 text-small text-ink-muted">{{ subtitle }}</p>
      </div>
      <div id="report-actions" class="page-actions" />
    </div>

    <SegmentedControl v-model="tab" :options="tabs" label="Report" />

    <MaintenanceReport v-if="tab === 'maintenance'" key="maintenance" />
    <TripActivityReport v-else key="trips" />
  </div>
</template>
