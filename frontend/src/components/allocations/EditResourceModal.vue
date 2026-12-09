<script setup>
import { computed, reactive, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'

// Edits one driver or vehicle from the allocation page.
// Open when `item` is set. Sends `updated` with the saved list item.
const props = defineProps({
  kind: { type: String, default: '' }, // 'driver' | 'vehicle'
  item: { type: Object, default: null },
})

const emit = defineEmits(['close', 'updated'])

const isDriver = computed(() => props.kind === 'driver')

const form = reactive({})
const errors = ref({})
const formError = ref('')
const saving = ref(false)

// Copy the selected item into the form each time the window opens.
watch(
  () => props.item,
  (item) => {
    errors.value = {}
    formError.value = ''
    if (!item) return

    Object.keys(form).forEach((key) => delete form[key])
    Object.assign(
      form,
      isDriver.value
        ? {
            first_name: item.first_name ?? '',
            last_name: item.last_name ?? '',
            contact_number: item.contact_number ?? '',
            license_number: item.license_number ?? '',
            license_expiry_date: item.license_expiry_date ?? '',
            address: item.address ?? '',
          }
        : {
            plate_number: item.plate_number ?? '',
            vehicle_model: item.vehicle_model ?? '',
            vehicle_type: item.vehicle_type === 'Not specified' ? '' : (item.vehicle_type ?? ''),
            color: item.color ?? '',
            capacity: item.capacity ?? '',
          },
    )
  },
  { immediate: true },
)

const title = computed(() => (isDriver.value ? 'Edit driver' : 'Edit vehicle'))
const subtitle = computed(() =>
  isDriver.value ? props.item?.name : `${props.item?.vehicle_model ?? ''} · ${props.item?.plate_number ?? ''}`,
)

function trimmed(value) {
  return String(value ?? '').trim()
}

async function save() {
  errors.value = {}
  formError.value = ''

  let body
  if (isDriver.value) {
    body = {
      first_name: trimmed(form.first_name),
      last_name: trimmed(form.last_name),
      contact_number: trimmed(form.contact_number),
      license_number: trimmed(form.license_number),
      license_expiry_date: form.license_expiry_date,
      address: trimmed(form.address) || null,
    }
    if (!/^09\d{9}$/.test(body.contact_number)) {
      errors.value = { contact_number: 'Enter a valid 11-digit Philippine mobile number starting with 09.' }
      return
    }
  } else {
    const capacity = Number(form.capacity)
    if (!trimmed(form.capacity) || !Number.isInteger(capacity) || capacity < 1 || capacity > 100) {
      errors.value = { capacity: 'Enter a whole number between 1 and 100.' }
      return
    }
    body = {
      plate_number: trimmed(form.plate_number),
      vehicle_model: trimmed(form.vehicle_model),
      vehicle_type: trimmed(form.vehicle_type) || null,
      color: trimmed(form.color) || null,
      capacity,
    }
  }

  saving.value = true
  try {
    const path = isDriver.value ? '/allocation-drivers' : '/allocation-vehicles'
    const response = await api.put(`${path}/${props.item.id}`, body)
    emit('updated', { kind: props.kind, item: unwrap(response) })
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
  <BaseModal :open="Boolean(item)" :title="title" :subtitle="subtitle" @close="emit('close')">
    <div v-if="isDriver" class="flex flex-col gap-4">
      <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
        <BaseInput
          v-model="form.first_name"
          label="First name"
          input-filter="name"
          pattern="[\p{L}\p{M}]+(?:[ .’'\-][\p{L}\p{M}]+)*"
          title="Use letters, spaces, apostrophes, periods, or hyphens."
          :error="errors.first_name"
          required
        />
        <BaseInput
          v-model="form.last_name"
          label="Last name"
          input-filter="name"
          pattern="[\p{L}\p{M}]+(?:[ .’'\-][\p{L}\p{M}]+)*"
          title="Use letters, spaces, apostrophes, periods, or hyphens."
          :error="errors.last_name"
          required
        />
      </div>
      <BaseInput
        v-model="form.contact_number"
        label="Contact number"
        type="tel"
        input-mode="numeric"
        input-filter="digits"
        pattern="09[0-9]{9}"
        title="Enter an 11-digit mobile number starting with 09."
        placeholder="09XXXXXXXXX"
        max-length="11"
        :error="errors.contact_number"
        required
      />
      <BaseInput v-model="form.license_number" label="License number" :error="errors.license_number" required />
      <BaseInput
        v-model="form.license_expiry_date"
        label="License expiry date"
        type="date"
        :error="errors.license_expiry_date"
        required
      />
      <BaseInput v-model="form.address" label="Address" :error="errors.address" />
    </div>

    <div v-else class="flex flex-col gap-4">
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
