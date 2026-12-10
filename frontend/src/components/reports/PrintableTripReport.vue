<script setup>
import { computed, ref } from 'vue'
import api, { errorMessage } from '@/lib/api'
import { formatDate, formatKm } from '@/lib/format'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'

const props = defineProps({
  filters: { type: Object, required: true },
  vehicleLabel: { type: String, default: '' },
  driverLabel: { type: String, default: '' },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['sent'])

const isOpen = ref(false)
const html = ref('')
const loading = ref(false)
const loadError = ref('')
const shareOpen = ref(false)
const recipients = ref([])
const recipientsLoaded = ref(false)
const recipientId = ref('')
const sending = ref(false)
const sendError = ref('')
const message = ref('')
const frame = ref(null)

const recipientOptions = computed(() =>
  recipients.value.map((recipient) => ({
    value: String(recipient.id),
    label: `${recipient.name} · ${recipient.username}`,
  })),
)

function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;')
}

function printableHtml(trips, summary) {
  const rows = trips.length
    ? trips.map((trip) => `
        <tr>
          <td>${escapeHtml(formatDate(trip.trip_date))}</td>
          <td>${escapeHtml(trip.destination)}</td>
          <td>${escapeHtml(trip.purpose || '—')}</td>
          <td>${escapeHtml(trip.trip_status.replace('_', ' '))}</td>
          <td>${escapeHtml(trip.vehicle?.plate_number || '—')}</td>
          <td>${escapeHtml(trip.driver?.name || '—')}</td>
          <td>${escapeHtml(trip.actual_departure_time || '—')} – ${escapeHtml(trip.actual_return_time || '—')}</td>
          <td class="number">${escapeHtml(formatKm(trip.actual_mileage))}</td>
        </tr>
      `).join('')
    : '<tr><td colspan="8" class="empty">No trips match the selected filters.</td></tr>'

  const filterParts = [
    props.filters.date_from ? `From ${formatDate(props.filters.date_from)}` : '',
    props.filters.date_to ? `To ${formatDate(props.filters.date_to)}` : '',
    props.filters.status ? `Status: ${props.filters.status.replace('_', ' ')}` : '',
    props.vehicleLabel ? `Vehicle: ${props.vehicleLabel}` : '',
    props.driverLabel ? `Driver: ${props.driverLabel}` : '',
  ].filter(Boolean)

  return `<!doctype html>
    <html>
      <head>
        <meta charset="utf-8">
        <title>Trip Activity Report</title>
        <style>
          @page { size: landscape; margin: 10mm; }
          body { color: #172033; font: 12px Arial, sans-serif; margin: 24px; }
          h1 { font-size: 22px; margin: 0 0 6px; }
          p { color: #526071; margin: 4px 0 14px; }
          .summary { display: flex; gap: 24px; margin: 18px 0; }
          .summary strong { display: block; color: #172033; font-size: 15px; margin-top: 4px; }
          table { border-collapse: collapse; width: 100%; }
          th, td { border: 1px solid #d5dbe3; padding: 7px; text-align: left; vertical-align: top; }
          th { background: #f1f4f7; }
          .number { text-align: right; white-space: nowrap; }
          .empty { color: #526071; text-align: center; padding: 18px; }
          @media print {
            body { margin: 10mm; }
            thead { display: table-header-group; }
            tr { break-inside: avoid; }
          }
        </style>
      </head>
      <body>
        <h1>Trip Activity Report</h1>
        <p>${escapeHtml(filterParts.join(' · ') || 'All trip dates and statuses')}</p>
        <p>Generated ${escapeHtml(new Date().toLocaleString())}</p>
        <div class="summary">
          <div>Trips in results<strong>${escapeHtml(summary.total_trips)}</strong></div>
          <div>Completed trips<strong>${escapeHtml(summary.completed_trips)}</strong></div>
          <div>Completed mileage<strong>${escapeHtml(formatKm(summary.completed_mileage))}</strong></div>
        </div>
        <table>
          <thead>
            <tr>
              <th>Date</th><th>Destination</th><th>Purpose</th><th>Status</th>
              <th>Vehicle</th><th>Driver</th><th>Actual times</th><th>Mileage</th>
            </tr>
          </thead>
          <tbody>${rows}</tbody>
        </table>
      </body>
    </html>`
}

async function loadRecipients() {
  if (recipientsLoaded.value) return

  try {
    const response = await api.get('/trip-report-recipients')
    recipients.value = response.data?.data ?? []
    recipientsLoaded.value = true
  } catch (error) {
    sendError.value = errorMessage(error, 'Unable to load administrator accounts.')
  }
}

async function openPreview() {
  if (loading.value || props.disabled) return

  isOpen.value = true
  loading.value = true
  html.value = ''
  loadError.value = ''
  sendError.value = ''
  message.value = ''
  shareOpen.value = false
  recipientId.value = ''

  const params = { ...props.filters, page: 1, per_page: 100 }

  try {
    const firstResponse = await api.get('/trip-reports', { params })
    const trips = [...(firstResponse.data?.data ?? [])]
    const summary = firstResponse.data?.summary ?? {}
    const lastPage = Number(firstResponse.data?.meta?.last_page ?? 1)

    for (let page = 2; page <= lastPage; page += 1) {
      const response = await api.get('/trip-reports', {
        params: { ...params, page },
      })
      trips.push(...(response.data?.data ?? []))
    }

    html.value = printableHtml(trips, summary)
  } catch (error) {
    loadError.value = errorMessage(error, 'Unable to prepare the trip report.')
  } finally {
    loading.value = false
  }
}

function printNow() {
  const win = frame.value?.contentWindow
  win?.focus()
  win?.print()
}

async function send() {
  if (!recipientId.value || sending.value) return

  sending.value = true
  sendError.value = ''

  try {
    const filters = Object.fromEntries(
      ['date_from', 'date_to', 'status', 'vehicle_id', 'driver_id']
        .filter((key) => props.filters[key])
        .map((key) => [key, props.filters[key]]),
    )
    await api.post('/trip-report-shares', {
      recipient_id: Number(recipientId.value),
      filters,
    })
    const recipient = recipients.value.find(
      (user) => String(user.id) === recipientId.value,
    )

    message.value = `Trip report sent to ${recipient?.name ?? 'the selected administrator'}.`
    shareOpen.value = false
    recipientId.value = ''
    emit('sent', message.value)
  } catch (error) {
    sendError.value = errorMessage(error, 'Unable to send the trip report.')
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <BaseButton variant="outline" size="sm" :disabled="disabled || loading" @click="openPreview">
    Print / Send
  </BaseButton>

  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[55] flex items-start justify-center overflow-y-auto bg-ink/40 p-0 sm:p-page"
    >
      <div class="w-full max-w-4xl bg-surface p-card shadow-pop sm:rounded-card">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h2 class="text-section-title">Trip Activity Report</h2>
          <div class="flex flex-wrap gap-2">
            <BaseButton
              v-if="html"
              variant="outline"
              size="sm"
              @click="shareOpen = !shareOpen; loadRecipients()"
            >
              Send to admin
            </BaseButton>
            <BaseButton size="sm" :disabled="!html" @click="printNow">
              Print / Save as PDF
            </BaseButton>
            <BaseButton variant="outline" size="sm" @click="isOpen = false">
              Close
            </BaseButton>
          </div>
        </div>

        <div
          v-if="shareOpen"
          class="mt-3 flex flex-col gap-3 rounded-card border border-line bg-white p-card"
        >
          <template v-if="recipientOptions.length">
            <BaseSelect
              v-model="recipientId"
              label="Send this trip report to"
              :options="recipientOptions"
              placeholder="Select an administrator"
              :disabled="sending"
              allow-empty
            />
            <div class="flex justify-end">
              <BaseButton size="sm" :disabled="!recipientId" :loading="sending" @click="send">
                Send report
              </BaseButton>
            </div>
          </template>
          <p v-else-if="!sendError" class="text-small text-ink-muted">
            No other active Admin or Super Admin accounts are available.
          </p>
        </div>

        <p v-if="sendError" class="mt-3 text-small text-red-700">{{ sendError }}</p>
        <p
          v-if="message"
          class="mt-3 rounded-card border border-secondary-200 bg-secondary-50 p-3 text-small text-secondary-700"
          role="status"
        >
          {{ message }}
        </p>

        <p v-if="loading" class="mt-3 text-small text-ink-muted">Preparing report...</p>
        <p v-else-if="loadError" class="mt-3 text-small text-red-700">{{ loadError }}</p>

        <iframe
          v-if="html"
          ref="frame"
          :srcdoc="html"
          title="Trip activity report"
          class="mt-3 h-[70vh] w-full rounded-card border border-line bg-white"
        />
      </div>
    </div>
  </Teleport>
</template>
