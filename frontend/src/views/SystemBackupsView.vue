<script setup>
import { computed, onMounted, ref } from 'vue'
import api, { errorMessage } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
import { useToast } from '@/composables/useToast'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import LoadError from '@/components/ui/LoadError.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'

const toast = useToast()
const backups = ref([])
const loading = ref(true)
const creating = ref(false)
const downloading = ref('')
const loadError = ref('')
const restoreTarget = ref(null)
const restoreConfirmation = ref('')
const restoreJob = ref(null)

const restoreActive = computed(() => restoreJob.value?.state === 'running')

async function loadBackups() {
  loading.value = true
  loadError.value = ''

  try {
    const response = await api.get('/system-backups')
    backups.value = response.data?.data ?? []
  } catch (error) {
    loadError.value = errorMessage(error, 'Unable to load system backups.')
  } finally {
    loading.value = false
  }
}

async function createBackup() {
  creating.value = true

  try {
    await api.post('/system-backups')
    toast.success('Encrypted database backup created.')
    await loadBackups()
  } catch (error) {
    toast.error(errorMessage(error, 'Unable to create a database backup.'))
  } finally {
    creating.value = false
  }
}

function openRestore(backup) {
  restoreTarget.value = backup
  restoreConfirmation.value = ''
}

function canRestoreInWeb(backup) {
  return backup.name.toLowerCase().endsWith('.backup.gz.enc')
}

function closeRestore() {
  restoreTarget.value = null
  restoreConfirmation.value = ''
}

async function submitRestore() {
  if (!restoreTarget.value || restoreConfirmation.value !== 'RESTORE') return

  const backup = restoreTarget.value
  const confirmation = restoreConfirmation.value
  restoreJob.value = {
    backup: backup.name,
    state: 'running',
    message: 'Restore is running. Keep this page open until it finishes.',
  }
  restoreTarget.value = null
  restoreConfirmation.value = ''

  try {
    const response = await api.post(
      `/system-backups/${encodeURIComponent(backup.name)}/restore`,
      { confirmation },
      { timeout: 0 },
    )
    restoreJob.value = response.data?.data

    if (restoreJob.value.state === 'completed') {
      toast.success('Database restore completed.')
    } else if (restoreJob.value.state === 'completed_with_warnings') {
      toast.success('Restore completed with warnings. See the status details below.')
    } else {
      toast.error(restoreJob.value.message || 'Database restore failed.')
    }

    if (['completed', 'completed_with_warnings'].includes(restoreJob.value.state)) {
      await loadBackups()
    }
  } catch (error) {
    restoreJob.value = error.response?.data?.data ?? {
      backup: backup.name,
      state: 'failed',
      message: errorMessage(error, 'Restore failed. Check the server logs and database status.'),
    }
    toast.error(restoreJob.value.message)
  }
}

async function downloadBackup(backup) {
  downloading.value = backup.name

  try {
    const response = await api.get(`/system-backups/${encodeURIComponent(backup.name)}/download`, {
      responseType: 'blob',
    })
    const url = URL.createObjectURL(response.data)
    const link = document.createElement('a')
    link.href = url
    link.download = backup.name
    document.body.append(link)
    link.click()
    link.remove()
    window.setTimeout(() => URL.revokeObjectURL(url), 1000)
  } catch (error) {
    toast.error(errorMessage(error, 'Unable to download this backup.'))
  } finally {
    downloading.value = ''
  }
}

function formatSize(bytes) {
  if (bytes < 1024) return `${bytes} B`
  if (bytes < 1024 * 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${(bytes / (1024 * 1024)).toFixed(1)} MB`
}

onMounted(loadBackups)
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">Backup &amp; Restore</h1>
        <p class="mt-1 text-small text-ink-muted">Create and download encrypted database backups.</p>
      </div>
      <div class="page-actions">
        <RefreshButton :loading="loading" label="Refresh backups" @click="loadBackups" />
        <BaseButton size="sm" :loading="creating" :disabled="restoreActive" @click="createBackup">Create backup</BaseButton>
      </div>
    </div>

    <BaseCard title="Database backups" subtitle="Automatic backups are scheduled daily at 2:00 AM. Backups older than 14 days are removed.">
      <div v-if="loading" class="flex justify-center p-12" aria-label="Loading backups">
        <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
      </div>
      <LoadError v-else-if="loadError" :message="loadError" @retry="loadBackups" />
      <div v-else-if="!backups.length" class="py-8 text-center text-ink-muted">
        No backups are available yet. Create one now or wait for the next scheduled backup.
      </div>
      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[760px] text-left text-small">
          <thead class="border-b border-line text-xs uppercase tracking-wide text-ink-muted">
            <tr>
              <th scope="col" class="px-3 py-3">Created</th>
              <th scope="col" class="px-3 py-3">File</th>
              <th scope="col" class="px-3 py-3">Size</th>
              <th scope="col" class="px-3 py-3 text-right">Action</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-line">
            <tr v-for="backup in backups" :key="backup.name">
              <td class="whitespace-nowrap px-3 py-3">{{ formatDateTime(backup.created_at) }}</td>
              <td class="break-all px-3 py-3 font-mono text-xs">{{ backup.name }}</td>
              <td class="whitespace-nowrap px-3 py-3">{{ formatSize(backup.size_bytes) }}</td>
              <td class="px-3 py-3">
                <div class="flex flex-wrap justify-end gap-2">
                  <BaseButton
                    size="sm"
                    variant="outline"
                    :loading="downloading === backup.name"
                    :disabled="Boolean(downloading) || restoreActive"
                    @click="downloadBackup(backup)"
                  >
                    Download
                  </BaseButton>
                  <BaseButton
                    v-if="canRestoreInWeb(backup)"
                    size="sm"
                    variant="danger"
                    :disabled="restoreActive || Boolean(downloading)"
                    @click="openRestore(backup)"
                  >
                    Restore
                  </BaseButton>
                  <span v-else class="text-xs text-ink-muted">CLI restore</span>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </BaseCard>

    <BaseCard v-if="restoreJob" title="Restore status">
      <div class="space-y-2 text-small" role="status" aria-live="polite">
        <p class="font-medium text-ink">{{ restoreJob.message || 'Checking restore status…' }}</p>
        <p class="break-all text-ink-muted">Backup: <code class="font-mono">{{ restoreJob.backup || restoreTarget?.name }}</code></p>
        <p v-if="restoreJob.safety_backup" class="break-all text-ink-muted">
          Safety backup: <code class="font-mono">{{ restoreJob.safety_backup }}</code>
        </p>
        <p v-if="restoreJob.status_error" class="text-amber-700">{{ restoreJob.status_error }}</p>
      </div>
    </BaseCard>

    <BaseCard title="Restore a backup">
      <div class="space-y-3 text-small text-ink-muted">
        <p>
          Select Restore beside a backup to run it immediately in this request. The application enters
          maintenance mode during the restore and automatically creates a safety backup first. Keep this
          page open until the restore finishes.
        </p>
        <p>Restoring replaces the configured database. No queue worker is required, but large restores may exceed web-server or proxy request timeouts.</p>
        <p>Keep a downloaded copy somewhere separate from the server. The backup is encrypted with the app key; preserve the same <code class="font-mono">APP_KEY</code> for restoration.</p>
      </div>
    </BaseCard>

    <BaseModal
      :open="Boolean(restoreTarget)"
      title="Restore database backup?"
      subtitle="This replaces the configured database."
      @close="closeRestore"
    >
      <div class="space-y-3 text-small text-ink">
        <p class="break-all">Selected backup: <code class="font-mono">{{ restoreTarget?.name }}</code></p>
        <p>The server will create a safety backup, then replace the database. The application may be unavailable until the restore finishes.</p>
        <label for="restore-confirmation" class="field-label block font-medium">Type RESTORE to confirm</label>
        <input
          id="restore-confirmation"
          v-model="restoreConfirmation"
          type="text"
          autocomplete="off"
          class="h-control w-full rounded-card border border-line px-3 text-body"
          @keydown.enter.prevent="submitRestore"
        />
      </div>
      <template #footer>
        <BaseButton variant="outline" @click="closeRestore">Cancel</BaseButton>
        <BaseButton
          variant="danger"
          :disabled="restoreConfirmation !== 'RESTORE'"
          @click="submitRestore"
        >
          Start restore
        </BaseButton>
      </template>
    </BaseModal>
  </div>
</template>
