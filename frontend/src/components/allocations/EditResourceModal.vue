<script setup>
import { computed, reactive, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'

// Edits one vehicle from the allocation page (Super Admin).
// Drivers are edited with their Driver account on the Users page.
// Open when `item` is set. Sends `updated` with the saved list item.
const props = defineProps({
  kind: { type: String, default: '' },
  item: { type: Object, default: null },
})

const emit = defineEmits(['close', 'updated'])

const form = reactive({ plate_number: '', vehicle_model: '', vehicle_type: '', color: '', capacity: '' })
const errors = ref({})
const formError = ref('')
const saving = ref(false)

// Copy the selected vehicle into the form each time the window opens.
watch(
  () => props.item,
  (item) => {
    errors.value = {}
    formError.value = ''
    if (!item) return

    Object.assign(form, {
      plate_number: item.plate_number ?? '',
      vehicle_model: item.vehicle_model ?? '',
      vehicle_type: item.vehicle_type === 'Not specified' ? '' : (item.vehicle_type ?? ''),
      color: item.color ?? '',
      capacity: item.capacity ?? '',
    })
  },
  { immediate: true },
)

const subtitle = computed(() => `${props.item?.vehicle_model ?? ''} · ${props.item?.plate_number ?? ''}`)

function trimmed(value) {
  return String(value ?? '').trim()
}

async function save() {
  errors.value = {}
  formError.value = ''

  const capacity = Number(form.capacity)
  if (!trimmed(form.capacity) || !Number.isInteger(capacity) || capacity < 1 || capacity > 100) {
    errors.value = { capacity: 'Enter a whole number between 1 and 100.' }
    return
  }

  saving.value = true
  try {
    const response = await api.put(`/allocation-vehicles/${props.item.id}`, {
      plate_number: trimmed(form.plate_number),
      vehicle_model: trimmed(form.vehicle_model),
      vehicle_type: trimmed(form.vehicle_type) || null,
      color: trimmed(form.color) || null,
      capacity,
    })
    emit('updated', { kind: 'vehicle', item: unwrap(response) })
  } catch (error) {
    errors.value = validationErrors(error)
    if (!Object.keys(errors.value).length || errors.value.id) {
      formError.value = errors.value.id || errorMessage(error, 'Unable to save changes.')
    }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <BaseModal :open="Boolean(item)" title="Edit vehicle" :subtitle="subtitle" @close="emit('close')">
    <div class="flex flex-col gap-4">
      <BaseInput v-model="form.plate_number" label="Plate number" :error="errors.plate_number" required />
      <BaseInput
        v-model="form.vehicle_model"
        label="Vehicle model"
        placeholder="Toyota HiAce"
        :error="errors.vehicle_model"
        required
      />
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <BaseInput v-model="form.vehicle_type" label="Vehicle type" placeholder="Van" :error="errors.vehicle_type" />
        <BaseInput v-model="form.color" label="Color" :error="errors.color" />
      </div>
      <BaseInput
        v-model="form.capacity"
        label="Seating capacity"
        type="number"
        min="1"
        max="100"
        step="1"
        :error="errors.capacity"
        required
      />
    </div>

    <p v-if="formError" class="mt-4 rounded-card bg-red-50 p-3 text-small font-medium text-red-700">
      {{ formError }}
    </p>

    <template #footer>
      <BaseButton variant="outline" @click="emit('close')">Cancel</BaseButton>
      <BaseButton :loading="saving" @click="save">Save changes</BaseButton>
    </template>
  </BaseModal>
</template>
