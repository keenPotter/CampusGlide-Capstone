<script setup>
import BaseCard from '@/components/ui/BaseCard.vue'
import CalendarHeader from '@/components/trip-schedule/CalendarHeader.vue'
import { formatCompactTime, formatTime } from '@/lib/format'

const props = defineProps({
  tripType: { type: String, required: true },
  monthName: { type: String, required: true },
  year: { type: Number, required: true },
  firstDayOfMonth: { type: Number, required: true },
  daysInMonth: { type: Number, required: true },
  isScheduled: { type: Function, required: true },
  getTripCountForDate: { type: Function, required: true },
  getDepartureTimeForDate: { type: Function, required: true },
  getCalendarDateForDay: { type: Function, required: true },
  isToday: { type: Function, required: true },
  isSelectedDate: { type: Function, required: true },
  hasNewTripOnDate: { type: Function, required: true },
  isHighlighted: { type: Function, required: true },
})

const emit = defineEmits(['change-month', 'open-day'])

const weekdayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']

const scheduledTone = {
  inclusive: 'border-primary-200 bg-primary-50 text-primary-800 hover:bg-primary-100',
  exclusive: 'border-secondary-200 bg-secondary-50 text-secondary-700 hover:bg-secondary-100',
}

function dayClass(day) {
  return [
    props.isScheduled(day)
      ? scheduledTone[props.tripType]
      : 'border-transparent bg-white text-ink-muted/60',
    props.isSelectedDate(day)
      ? 'ring-2 ring-ink-muted'
      : props.isToday(day)
        ? 'font-bold ring-2 ring-primary-600'
        : '',
    props.isHighlighted(day) ? 'z-10 animate-pulse ring-4 ring-yellow-400 ring-offset-2' : '',
  ]
}

function departureLabel(day) {
  return formatTime(props.getDepartureTimeForDate(day))
}

function departureBadge(day) {
  return formatCompactTime(props.getDepartureTimeForDate(day))
}
</script>

<template>
  <BaseCard>
    <CalendarHeader
      :title="`${monthName} ${year}`"
      :trip-type="tripType"
      prev-label="Previous month"
      next-label="Next month"
      @prev="emit('change-month', -1)"
      @next="emit('change-month', 1)"
    />

    <div class="mb-1 grid grid-cols-7 text-center text-small font-semibold text-ink">
      <span v-for="name in weekdayNames" :key="name">{{ name }}</span>
    </div>

    <div class="grid grid-cols-7 gap-1">
      <div v-for="blank in firstDayOfMonth" :key="'blank-' + blank" />

      <button
        v-for="day in daysInMonth"
        :key="day"
        type="button"
        class="group relative flex h-12 flex-col items-center justify-start rounded-card border pt-1.5 text-small transition disabled:cursor-default sm:h-14 sm:pt-2 sm:text-body"
        :class="dayClass(day)"
        :data-calendar-date="getCalendarDateForDay(day)"
        :disabled="!isScheduled(day)"
        @click="emit('open-day', day)"
      >
        <span>{{ day }}</span>

        <span
          v-if="isScheduled(day)"
          class="pointer-events-none absolute bottom-0.5 left-1/2 -translate-x-1/2 whitespace-nowrap rounded-full bg-green-700 px-1 py-0.5 text-[8px] font-semibold tabular-nums leading-3 text-white shadow-sm sm:px-1.5 sm:text-[9px]"
          :aria-label="getTripCountForDate(day) === 1
            ? `Scheduled departure ${departureLabel(day)}`
            : `${getTripCountForDate(day)} scheduled trips. Earliest departure ${departureLabel(day)}`"
          :title="getTripCountForDate(day) === 1
            ? `Scheduled departure: ${departureLabel(day)}`
            : `Earliest departure: ${departureLabel(day)} (${getTripCountForDate(day)} trips)`"
        >
          {{ departureBadge(day) }}
        </span>

        <span
          v-if="hasNewTripOnDate(day)"
          class="absolute right-1 top-1 h-2 w-2 rounded-full bg-red-500"
          title="New scheduled trip"
          aria-label="New scheduled trip"
        />
      </button>
    </div>
  </BaseCard>
</template>