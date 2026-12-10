<script setup>
import { reactive, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'

// Adds a new vehicle from the allocation page (Super Admin).
// Drivers are added with their Driver account on the Users page.
// Open when `kind` is 'vehicle'. Sends `created` with the new dropdown item.
const props = defineProps({
  kind: { type: String, default: '' },
})

const emit = defineEmits(['close', 'created'])

const emptyForm = () => ({ plate_number: '', vehicle_model: '', capacity: '' })

const form = reactive(emptyForm())
const errors = ref({})
const formError = ref('')
const saving = ref(false)

// Start with an empty form each time the window opens.
watch(
  () => props.kind,
  () => {
    Object.assign(form, emptyForm())
    errors.value = {}
    formError.value = ''
  },
)

async function save() {
  errors.value = {}
  formError.value = ''

  const capacity = Number(form.capacity)
  if (!String(form.capacity).trim() || !Number.isInteger(capacity) || capacity < 1 || capacity > 100) {
    errors.value = { capacity: 'Enter a whole number between 1 and 100.' }
    return
  }

  saving.value = true
  try {
    const response = await api.post('/allocation-vehicles', {
      plate_number: form.plate_number.trim(),
      vehicle_model: form.vehicle_model.trim(),
      capacity,
    })
    emit('created', { kind: 'vehicle', item: unwrap(response) })
  } catch (error) {
    errors.value = validationErrors(error)
    if (!Object.keys(errors.value).length) {
      formError.value = errorMessage(error, 'Unable to save.')
    }
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <BaseModal :open="Boolean(kind)" title="Add new vehicle" @close="emit('close')">
    <div class="flex flex-col gap-4">
      <BaseInput
        v-model="form.plate_number"
        label="Plate number"
        :error="errors.plate_number"
        required
      />
      <BaseInput
        v-model="form.vehicle_model"
        label="Vehicle model"
        placeholder="Toyota HiAce"
        :error="errors.vehicle_model"
        required
      />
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
      <BaseButton :loading="saving" @click="save">Add</BaseButton>
    </template>
  </BaseModal>
</template>
