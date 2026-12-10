<script setup>
import StatCard from '@/components/ui/StatCard.vue'

// Summary row for the schedule, in the same stat cards as the other modules.
defineProps({
  tripTypeLabel: { type: String, required: true },
  total: { type: Number, required: true },
  upcoming: { type: Number, required: true },
  newCount: { type: Number, required: true },
})

const emit = defineEmits(['open-unviewed'])
</script>

<template>
  <div class="stat-grid">
    <StatCard :label="`${tripTypeLabel} trips`" :value="total" />
    <StatCard label="Upcoming" :value="upcoming" tone="secondary" />
    <button
      type="button"
      class="rounded-card text-left transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
      :class="newCount ? 'cursor-pointer hover:shadow-card' : 'cursor-not-allowed opacity-60'"
      :disabled="newCount === 0"
      :aria-label="`${newCount} unviewed trips. Show the first unviewed trip.`"
      @click="emit('open-unviewed')"
    >
      <StatCard label="Unviewed" :value="newCount" tone="danger" class="h-full">
        <p v-if="newCount" class="mt-1 text-xs text-ink-muted">Click to show the first one</p>
      </StatCard>
    </button>
  </div>
</template>
