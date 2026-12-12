<script setup>
import { computed, reactive, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import { formatDateRange, todayIso } from '@/lib/format'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'

const props = defineProps({
  open: { type: Boolean, default: false },
  vehicles: { type: Array, default: () => [] },
  drivers: { type: Array, default: () => [] },
})

const emit = defineEmits(['close', 'changed'])

const form = reactive({
  resource_type: 'vehicle',
  resource_id: '',
  start_date: todayIso(),
  end_date: todayIso(),
  reason: '',
})
const errors = ref({})
const formError = ref('')
const periods = ref([])
const loading = ref(false)
const saving = ref(false)
const removingId = ref(null)
const confirmRemoveId = ref(null)

const resourceOptions = computed(() => {
  const resources = form.resource_type === 'vehicle' ? props.vehicles : props.drivers

  return resources.map((resource) => ({
    value: resource.id,
    label: form.resource_type === 'vehicle'
      ? `${resource.vehicle_model} (${resource.plate_number})`
      : (resource.name || `${resource.first_name ?? ''} ${resource.last_name ?? ''}`.trim()),
  }))
})

const periodTypeLabel = (period) => period.resource_type === 'vehicle' ? 'Vehicle' : 'Driver'

function resetForm() {
  Object.assign(form, {
    resource_type: 'vehicle',
    resource_id: '',
    start_date: todayIso(),
    end_date: todayIso(),
    reason: '',
  })
  errors.value = {}
  formError.value = ''
  confirmRemoveId.value = null
}

async function loadPeriods() {
  loading.value = true
  formError.value = ''
  try {
    periods.value = unwrap(await api.get('/resource-unavailabilities')) ?? []
  } catch (error) {
    formError.value = errorMessage(error, 'Unable to load unavailable periods.')
  } finally {
    loading.value = false
  }
}

watch(
  () => props.open,
  (open) => {
    if (open) {
      resetForm()
      loadPeriods()
    }
  },
)

watch(
  [() => form.resource_type, resourceOptions],
  () => {
    form.resource_id = resourceOptions.value[0]?.value ?? ''
  },
  { immediate: true },
)

async function save() {
  errors.value = {}
  formError.value = ''

  if (!form.resource_id) {
    errors.value = { resource_id: `Select a ${form.resource_type}.` }
    return
  }

  saving.value = true
  try {
    await api.post('/resource-unavailabilities', {
      ...form,
      resource_id: Number(form.resource_id),
      reason: form.reason.trim(),
    })
    form.reason = ''
    await loadPeriods()
    emit('changed')
  } catch (error) {
    errors.value = validationErrors(error)
    if (!Object.keys(errors.value).length) {
      formError.value = errorMessage(error, 'Unable to set this resource unavailable.')
    }
  } finally {
    saving.value = false
  }
}

async function removePeriod(period) {
  removingId.value = period.id
  formError.value = ''
  try {
    await api.delete(`/resource-unavailabilities/${period.id}`)
    periods.value = periods.value.filter((item) => item.id !== period.id)
    confirmRemoveId.value = null
    emit('changed')
  } catch (error) {
    formError.value = errorMessage(error, 'Unable to remove the unavailable period.')
  } finally {
    removingId.value = null
  }
}
</script>

<template>
  <BaseModal
    :open="open"
    title="Manage resource availability"
    subtitle="Dates are inclusive. Admin-set unavailability ends after the through date; vehicle maintenance remains a separate block."
    @close="emit('close')"
  >
    <div class="flex flex-col gap-5">
      <form class="flex flex-col gap-4 rounded-card border border-line p-4" @submit.prevent="save">
        <p class="text-small font-semibold text-ink">Add an unavailable period</p>

        <BaseSelect
          v-model="form.resource_type"
          label="Resource type"
          :options="[
            { value: 'vehicle', label: 'Vehicle' },
            { value: 'driver', label: 'Driver' },
          ]"
          required
        />
        <BaseSelect
          v-model="form.resource_id"
          :label="form.resource_type === 'vehicle' ? 'Vehicle' : 'Driver'"
          :options="resourceOptions"
          :placeholder="resourceOptions.length ? 'Select a resource' : `No ${form.resource_type}s available`"
          :error="errors.resource_id"
          :disabled="!resourceOptions.length"
          required
        />

        <div class="grid gap-4 sm:grid-cols-2">
          <BaseInput
            v-model="form.start_date"
            label="Unavailable from"
            type="date"
            :min="todayIso()"
            :error="errors.start_date"
            required
          />
          <BaseInput
            v-model="form.end_date"
            label="Unavailable through"
            type="date"
            :min="form.start_date || todayIso()"
            :error="errors.end_date"
            required
          />
        </div>

        <BaseInput
          v-model="form.reason"
          label="Reason"
          placeholder="For example, driver leave or vehicle repair"
          :error="errors.reason"
          :max-length="255"
          required
        />

        <p class="text-xs text-ink-muted">
          Existing scheduled or ongoing trips must be reassigned first. Vehicle maintenance remains a separate block.
        </p>

        <p v-if="formError" role="alert" class="rounded-card bg-red-50 p-3 text-small font-medium text-red-700">
          {{ formError }}
        </p>

        <div class="flex justify-end">
          <BaseButton type="submit" :loading="saving" :disabled="loading || !resourceOptions.length">
            Set unavailable
          </BaseButton>
        </div>
      </form>

      <section>
        <h2 class="mb-2 text-small font-semibold text-ink">Current and upcoming unavailable periods</h2>
        <p v-if="loading" class="text-small text-ink-muted">Loading periods...</p>
        <p v-else-if="!periods.length" class="text-small text-ink-muted">No current or upcoming periods.</p>
        <ul v-else class="flex max-h-64 flex-col gap-2 overflow-y-auto">
          <li
            v-for="period in periods"
            :key="period.id"
            class="rounded-card border border-line p-3"
          >
            <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
              <div class="min-w-0 text-small">
                <p class="font-medium text-ink">{{ periodTypeLabel(period) }}: {{ period.resource_label }}</p>
                <p class="mt-1 text-ink-muted">{{ formatDateRange(period.start_date, period.end_date) }} · {{ period.reason }}</p>
              </div>
              <BaseButton
                size="sm"
                variant="outline"
                :loading="removingId === period.id"
                :disabled="Boolean(removingId)"
                @click="confirmRemoveId = confirmRemoveId === period.id ? null : period.id"
              >
                {{ confirmRemoveId === period.id ? 'Keep unavailable' : 'Make available early' }}
              </BaseButton>
            </div>
            <div v-if="confirmRemoveId === period.id" class="mt-3 flex flex-wrap items-center justify-between gap-2">
              <p class="text-xs text-ink-muted">
                Remove this admin-set period? Vehicle maintenance restrictions will still apply.
              </p>
              <BaseButton
                size="sm"
                variant="danger"
                :loading="removingId === period.id"
                @click="removePeriod(period)"
              >
                Confirm
              </BaseButton>
            </div>
          </li>
        </ul>
      </section>
    </div>

    <template #footer>
      <BaseButton variant="outline" @click="emit('close')">Close</BaseButton>
    </template>
  </BaseModal>
</template>
