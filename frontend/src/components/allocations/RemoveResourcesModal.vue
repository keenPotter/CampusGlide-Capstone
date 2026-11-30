<script setup>
import { computed, ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'

// Removes one or more drivers or vehicles from the allocation page.
// Step 1: pick from the list. Step 2: confirm. Open when `kind` is 'driver' or 'vehicle'.
// Sends `removed` with { kind, ids, deleted, archived }.
const props = defineProps({
  kind: { type: String, default: '' },
  items: { type: Array, default: () => [] },
  // ids that have a scheduled or ongoing trip; they cannot be picked.
  busyIds: { type: Object, default: () => new Set() },
})

const emit = defineEmits(['close', 'removed'])

const isDriver = computed(() => props.kind === 'driver')
const noun = computed(() => (isDriver.value ? 'driver' : 'vehicle'))

const search = ref('')
const selected = ref(new Set())
const confirming = ref(false)
const removing = ref(false)
const formError = ref('')

watch(
  () => props.kind,
  () => {
    search.value = ''
    selected.value = new Set()
    confirming.value = false
    formError.value = ''
  },
)

function title(item) {
  return isDriver.value ? item.name : `${item.vehicle_model} · ${item.plate_number}`
}

function detail(item) {
  return isDriver.value
    ? [item.contact_number, item.license_number && `Lic. ${item.license_number}`].filter(Boolean).join(' · ')
    : `Capacity: ${item.capacity ?? '—'}`
}

const filtered = computed(() => {
  const term = search.value.trim().toLowerCase()
  if (!term) return props.items
  return props.items.filter((item) => `${title(item)} ${detail(item)}`.toLowerCase().includes(term))
})

const selectable = computed(() => filtered.value.filter((item) => !props.busyIds.has(item.id)))
const allSelected = computed(
  () => selectable.value.length > 0 && selectable.value.every((item) => selected.value.has(item.id)),
)
const selectedItems = computed(() => props.items.filter((item) => selected.value.has(item.id)))

function toggle(item) {
  if (props.busyIds.has(item.id)) return
  const next = new Set(selected.value)
  next.has(item.id) ? next.delete(item.id) : next.add(item.id)
  selected.value = next
}

function toggleAll() {
  const next = new Set(selected.value)
  if (allSelected.value) selectable.value.forEach((item) => next.delete(item.id))
  else selectable.value.forEach((item) => next.add(item.id))
  selected.value = next
}

function plural(count) {
  return `${count} ${noun.value}${count === 1 ? '' : 's'}`
}

async function remove() {
  formError.value = ''
  removing.value = true
  try {
    const path = isDriver.value ? '/allocation-drivers/remove' : '/allocation-vehicles/remove'
    const result = unwrap(await api.post(path, { ids: [...selected.value] }))
    emit('removed', { kind: props.kind, ...result })
  } catch (error) {
    const errors = validationErrors(error)
    formError.value = errors.ids || Object.values(errors)[0] || errorMessage(error, 'Unable to remove.')
    confirming.value = false
  } finally {
    removing.value = false
  }
}
</script>

<template>
  <BaseModal
    :open="Boolean(kind)"
    :title="isDriver ? 'Remove drivers' : 'Remove vehicles'"
    :subtitle="`Select the ${noun}s to remove, then click Confirm.`"
    @close="emit('close')"
  >
    <div class="flex flex-col gap-3">
      <BaseInput v-model="search" type="search" :placeholder="`Search ${noun}s...`" />

      <div class="flex items-center justify-between text-small text-ink-muted">
        <label class="inline-flex cursor-pointer items-center gap-2">
          <input
            type="checkbox"
            class="h-4 w-4 accent-red-600"
            :checked="allSelected"
            :disabled="!selectable.length"
            @change="toggleAll"
          />
          Select all
        </label>
        <span>{{ selected.size }} selected</span>
      </div>

      <ul class="max-h-80 divide-y divide-line overflow-y-auto rounded-card border border-line">
        <li v-if="!filtered.length" class="px-4 py-6 text-center text-small text-ink-muted">
          No {{ noun }}s found.
        </li>
        <li v-for="item in filtered" :key="item.id">
          <label
            class="flex items-center gap-3 px-4 py-3"
            :class="busyIds.has(item.id) ? 'cursor-not-allowed opacity-60' : 'cursor-pointer hover:bg-neutral-50'"
          >
            <input
              type="checkbox"
              class="h-4 w-4 shrink-0 accent-red-600"
              :checked="selected.has(item.id)"
              :disabled="busyIds.has(item.id)"
              @change="toggle(item)"
            />
            <span class="min-w-0 flex-1">
              <span class="block truncate text-small font-medium text-ink">{{ title(item) }}</span>
              <span class="block truncate text-small text-ink-muted">{{ detail(item) }}</span>
            </span>
            <span v-if="busyIds.has(item.id)" class="shrink-0 text-small text-secondary-700">
              On a scheduled trip
            </span>
          </label>
        </li>
      </ul>

      <p class="text-small text-ink-muted">
        {{ isDriver ? 'Drivers' : 'Vehicles' }} with past trips or records are archived instead of
        deleted, so trip history stays intact.
      </p>

      <p v-if="formError" class="rounded-card bg-red-50 p-3 text-small font-medium text-red-700">
        {{ formError }}
      </p>
    </div>

    <template #footer>
      <BaseButton variant="outline" @click="emit('close')">Cancel</BaseButton>
      <BaseButton variant="danger" :disabled="!selected.size" @click="confirming = true">
        Confirm
      </BaseButton>
    </template>
  </BaseModal>

  <!-- Are-you-sure step -->
  <BaseModal
    :open="confirming"
    :title="`Remove ${plural(selected.size)}?`"
    @close="confirming = false"
  >
    <p class="text-small text-ink">
      Are you sure you want to remove the following {{ selected.size === 1 ? noun : `${noun}s` }}? This cannot be
      undone from the allocation page.
    </p>
    <ul class="mt-3 max-h-60 list-disc overflow-y-auto pl-5 text-small font-medium text-ink">
      <li v-for="item in selectedItems" :key="item.id">{{ title(item) }}</li>
    </ul>

    <template #footer>
      <BaseButton variant="outline" :disabled="removing" @click="confirming = false">No, go back</BaseButton>
      <BaseButton variant="danger" :loading="removing" @click="remove">Yes, remove</BaseButton>
    </template>
  </BaseModal>
</template>
