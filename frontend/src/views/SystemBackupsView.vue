<script setup>
import { onMounted, ref } from 'vue'
import api, { errorMessage } from '@/lib/api'
import { formatDateTime } from '@/lib/format'
import { useToast } from '@/composables/useToast'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseCard from '@/components/ui/BaseCard.vue'
import LoadError from '@/components/ui/LoadError.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'

const toast = useToast()
const backups = ref([])
const loading = ref(true)
const creating = ref(false)
const downloading = ref('')
const loadError = ref('')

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
        <BaseButton size="sm" :loading="creating" @click="createBackup">Create backup</BaseButton>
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
        <table class="w-full min-w-[640px] text-left text-small">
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
              <td class="px-3 py-3 text-right">
                <BaseButton
                  size="sm"
                  variant="outline"
                  :loading="downloading === backup.name"
                  :disabled="Boolean(downloading)"
                  @click="downloadBackup(backup)"
                >
                  Download
                </BaseButton>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </BaseCard>

    <BaseCard title="Restore a backup">
      <div class="space-y-3 text-small text-ink-muted">
        <p>
          Restoring replaces the current database, so it is only available from the server command line.
          The restore command automatically enters maintenance mode and first saves a safety backup.
        </p>
        <p>
          In the backend directory, run
          <code class="break-all rounded bg-neutral-100 px-1.5 py-1 font-mono text-ink">
            php artisan backups:restore &lt;backup-filename&gt; --force
          </code>
          using the exact filename shown above. If a restore fails, inspect the server logs and keep the
          application in maintenance mode until the database has been checked.
        </p>
        <p>Keep a downloaded copy somewhere separate from the server. The backup is encrypted with the app key; preserve the same <code class="font-mono">APP_KEY</code> for restoration.</p>
      </div>
    </BaseCard>
  </div>
</template>
