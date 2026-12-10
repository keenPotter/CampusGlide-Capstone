import { MAINTENANCE_TYPES, STATUS_LABELS, todayIso } from '@/lib/format'

/**
 * Status shown for a maintenance record. A scheduled record is "upcoming",
 * or "overdue" once its planned date has passed. Used by the Maintenance page and its report.
 */
export function maintenanceDisplayStatus(log, today = todayIso()) {
  if (['completed', 'cancelled', 'in_progress'].includes(log?.status)) return log.status
  if (log?.status === 'scheduled') {
    return log.date_performed && log.date_performed < today ? 'overdue' : 'upcoming'
  }
  return 'upcoming'
}

export function maintenanceTypeLabel(type) {
  return MAINTENANCE_TYPES.find((item) => item.value === type)?.label ?? type ?? '—'
}

export const MAINTENANCE_STATUS_OPTIONS = ['completed', 'upcoming', 'overdue', 'in_progress', 'cancelled'].map(
  (value) => ({ value, label: STATUS_LABELS[value] }),
)
