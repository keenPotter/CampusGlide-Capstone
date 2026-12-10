<script setup>
import { computed, ref } from 'vue'
import api, { errorMessage } from '@/lib/api'
import {
  formatDate,
  formatDateTime,
  formatKm,
  formatMoney,
  MONTH_OPTIONS,
  STATUS_LABELS,
  TRIP_TYPE_DESCRIPTIONS,
  vehicleLabel,
} from '@/lib/format'
import { maintenanceDisplayStatus, maintenanceTypeLabel } from '@/lib/maintenance'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'

// "Print / Send" for the Reports page. One component for both report tabs:
// it loads every page of the filtered results, shows a printable preview,
// and can send the report (its filters) to another administrator.
const props = defineProps({
  kind: { type: String, default: 'trips' }, // 'trips' | 'maintenance'
  filters: { type: Object, required: true },
  // Display names for filters that hold ids, for example { vehicle: 'Toyota Vios · AEF 6098' }.
  labels: { type: Object, default: () => ({}) },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['sent'])

function monthName(value) {
  return MONTH_OPTIONS.find((option) => option.value === String(value))?.label ?? value
}

function statusText(status) {
  return STATUS_LABELS[status] ?? String(status ?? '—').replace('_', ' ')
}

const REPORTS = {
  trips: {
    title: 'Trip Activity Report',
    noun: 'trip report',
    endpoint: '/trip-reports',
    shareEndpoint: '/trip-report-shares',
    extraParams: {},
    filterKeys: [
      'date_from', 'date_to', 'status', 'vehicle_id', 'driver_id',
      'trip_type', 'month_from', 'month_to', 'year_from', 'year_to', 'search',
    ],
    emptyText: 'No trips match the selected filters.',
    allText: 'All trip dates and statuses',
    headers: ['Date', 'Destination', 'Purpose', 'Status', 'Vehicle', 'Driver', 'Actual times', 'Mileage'],
    row: (trip) => [
      formatDate(trip.trip_date),
      trip.destination,
      trip.purpose || '—',
      statusText(trip.trip_status),
      vehicleLabel(trip.vehicle),
      trip.driver?.name || '—',
      `${trip.actual_departure_time || '—'} – ${trip.actual_return_time || '—'}`,
      { value: formatKm(trip.actual_mileage), number: true },
    ],
    summary: (data) => {
      const summary = data?.summary ?? {}
      return [
        ['Trips in results', summary.total_trips ?? 0],
        ['Completed trips', summary.completed_trips ?? 0],
        ['Completed mileage', formatKm(summary.completed_mileage)],
      ]
    },
  },
  maintenance: {
    title: 'Maintenance Report',
    noun: 'maintenance report',
    endpoint: '/maintenance-logs',
    shareEndpoint: '/maintenance-report-shares',
    extraParams: { sort: 'date' },
    filterKeys: ['status', 'vehicle_id', 'type', 'month_from', 'month_to', 'year_from', 'year_to', 'search'],
    emptyText: 'No maintenance records match the selected filters.',
    allText: 'All maintenance dates and statuses',
    headers: ['Date', 'Vehicle', 'Work type', 'Description', 'Status', 'Completed', 'Next due', 'Cost'],
    row: (log) => [
      formatDate(log.date_performed),
      vehicleLabel(log.vehicle),
      maintenanceTypeLabel(log.type),
      log.description || '—',
      statusText(maintenanceDisplayStatus(log)),
      log.completion_date ? formatDate(log.completion_date) : '—',
      log.next_due_date ? formatDate(log.next_due_date) : '—',
      { value: formatMoney(log.cost), number: true },
    ],
    summary: (data) => {
      const results = data?.results ?? {}
      return [
        ['Records in results', results.total ?? 0],
        ['Completed', results.completed ?? 0],
        ['Completed cost', formatMoney(results.completed_cost ?? 0)],
      ]
    },
  },
  // Super Admin only. Print only: no other account may read audit logs, so there is no Send.
  audit: {
    title: 'Audit Log Report',
    noun: 'audit log report',
    endpoint: '/audit-logs',
    shareEndpoint: null,
    // Audit logs grow quickly; the printout stops at 2,000 rows (20 pages of 100).
    maxPages: 20,
    extraParams: {},
    filterKeys: ['action', 'username', 'month_from', 'month_to', 'year_from', 'year_to'],
    emptyText: 'No audit records match the selected filters.',
    allText: 'All actions and users',
    headers: ['Timestamp', 'User', 'Username', 'Action', 'Target', 'IP address'],
    row: (log) => [
      formatDateTime(log.created_at),
      log.user?.name || (log.user_id === null ? 'System' : 'Unavailable account'),
      log.user?.username || '—',
      String(log.action ?? '').replaceAll('_', ' '),
      [log.target_table?.replaceAll('_', ' '), log.target_id ? `#${log.target_id}` : ''].filter(Boolean).join(' ') || '—',
      log.ip_address || '—',
    ],
    summary: (data) => [['Records in results', data?.meta?.total ?? 0]],
  },
}

const canSend = computed(() => Boolean(report.value.shareEndpoint))

const report = computed(() => REPORTS[props.kind] ?? REPORTS.trips)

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

function filterText() {
  const f = props.filters
  return [
    f.date_from ? `From ${formatDate(f.date_from)}` : '',
    f.date_to ? `To ${formatDate(f.date_to)}` : '',
    f.trip_type ? `Trip type: ${TRIP_TYPE_DESCRIPTIONS[f.trip_type] ?? f.trip_type}` : '',
    f.type ? `Work type: ${maintenanceTypeLabel(f.type)}` : '',
    f.month_from ? `Month from: ${monthName(f.month_from)}` : '',
    f.month_to ? `Month to: ${monthName(f.month_to)}` : '',
    f.year_from ? `Year from: ${f.year_from}` : '',
    f.year_to ? `Year to: ${f.year_to}` : '',
    f.search ? `Search: "${f.search}"` : '',
    f.action ? `Action: ${String(f.action).replaceAll('_', ' ').toLowerCase()}` : '',
    f.username ? `Username: "${f.username}"` : '',
    f.status ? `Status: ${statusText(f.status)}` : '',
    props.labels.vehicle ? `Vehicle: ${props.labels.vehicle}` : '',
    props.labels.driver ? `Driver: ${props.labels.driver}` : '',
  ].filter(Boolean)
}

function printableHtml(items, firstPage, truncated = false) {
  const config = report.value
  const cell = (value) =>
    typeof value === 'object' && value !== null
      ? `<td class="number">${escapeHtml(value.value)}</td>`
      : `<td>${escapeHtml(value)}</td>`
  const rows = items.length
    ? items.map((item) => `<tr>${config.row(item).map(cell).join('')}</tr>`).join('')
    : `<tr><td colspan="${config.headers.length}" class="empty">${escapeHtml(config.emptyText)}</td></tr>`
  const summary = config
    .summary(firstPage)
    .map(([label, value]) => `<div>${escapeHtml(label)}<strong>${escapeHtml(value)}</strong></div>`)
    .join('')

  return `<!doctype html>
    <html>
      <head>
        <meta charset="utf-8">
        <title>${escapeHtml(config.title)}</title>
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
        <h1>${escapeHtml(config.title)}</h1>
        <p>${escapeHtml(filterText().join(' · ') || config.allText)}</p>
        <p>Generated ${escapeHtml(new Date().toLocaleString())}</p>
        ${truncated ? `<p><strong>Only the newest ${escapeHtml(items.length.toLocaleString())} records are printed. Narrow the filters to print the rest.</strong></p>` : ''}
        <div class="summary">${summary}</div>
        <table>
          <thead>
            <tr>${config.headers.map((header) => `<th>${escapeHtml(header)}</th>`).join('')}</tr>
          </thead>
          <tbody>${rows}</tbody>
        </table>
      </body>
    </html>`
}

function shareableFilters() {
  return Object.fromEntries(
    report.value.filterKeys
      .filter((key) => props.filters[key])
      .map((key) => [key, props.filters[key]]),
  )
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

  const config = report.value
  const params = { ...shareableFilters(), ...config.extraParams, page: 1, per_page: 100 }

  try {
    const firstResponse = await api.get(config.endpoint, { params })
    const items = [...(firstResponse.data?.data ?? [])]
    const lastPage = Number(firstResponse.data?.meta?.last_page ?? 1)
    const pagesToLoad = config.maxPages ? Math.min(lastPage, config.maxPages) : lastPage

    for (let page = 2; page <= pagesToLoad; page += 1) {
      const response = await api.get(config.endpoint, { params: { ...params, page } })
      items.push(...(response.data?.data ?? []))
    }

    html.value = printableHtml(items, firstResponse.data, pagesToLoad < lastPage)
  } catch (error) {
    loadError.value = errorMessage(error, `Unable to prepare the ${config.noun}.`)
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
    await api.post(report.value.shareEndpoint, {
      recipient_id: Number(recipientId.value),
      filters: shareableFilters(),
    })
    const recipient = recipients.value.find((user) => String(user.id) === recipientId.value)
    const noun = report.value.noun
    message.value = `${noun[0].toUpperCase()}${noun.slice(1)} sent to ${recipient?.name ?? 'the selected administrator'}.`
    shareOpen.value = false
    recipientId.value = ''
    emit('sent', message.value)
  } catch (error) {
    sendError.value = errorMessage(error, `Unable to send the ${report.value.noun}.`)
  } finally {
    sending.value = false
  }
}
</script>

<template>
  <BaseButton variant="outline" size="sm" :disabled="disabled || loading" @click="openPreview">
    {{ canSend ? 'Print / Send' : 'Print' }}
  </BaseButton>

  <Teleport to="body">
    <div
      v-if="isOpen"
      class="fixed inset-0 z-[55] flex items-start justify-center overflow-y-auto bg-ink/40 p-0 sm:p-page"
    >
      <div class="w-full max-w-4xl bg-surface p-card shadow-pop sm:rounded-card">
        <div class="flex flex-wrap items-center justify-between gap-3">
          <h2 class="text-section-title">{{ report.title }}</h2>
          <div class="flex flex-wrap gap-2">
            <BaseButton
              v-if="html && canSend"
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
              :label="`Send this ${report.noun} to`"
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
          :title="report.title"
          class="mt-3 h-[70vh] w-full rounded-card border border-line bg-white"
        />
      </div>
    </div>
  </Teleport>
</template>
