<script setup>
import { ref, watch } from 'vue'
import api, { errorMessage, unwrap, validationErrors } from '@/lib/api'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import BaseTextarea from '@/components/ui/BaseTextarea.vue'

// Predefined routes for shared rides (Admins). A route starts at the campus; its stops are listed
// outward, one per line. A route that trips already use keeps its stops: rename it or turn it off.
const props = defineProps({
  open: { type: Boolean, default: false },
})

const emit = defineEmits(['close', 'changed'])

const routes = ref([])
const loading = ref(false)
const loadError = ref('')
// The route being added or edited: { id?, name, stopsText, is_active }
const editing = ref(null)
const errors = ref({})
const formError = ref('')
const saving = ref(false)
const toDelete = ref(null)
const deleting = ref(false)

async function load() {
  loading.value = true
  loadError.value = ''
  try {
    routes.value = unwrap(await api.get('/routes', { params: { include_inactive: 1 } }))
  } catch (error) {
    loadError.value = errorMessage(error, 'Unable to load routes.')
  } finally {
    loading.value = false
  }
}

watch(
  () => props.open,
  (open) => {
    editing.value = null
    toDelete.value = null
    if (open) load()
  },
)

function startAdd() {
  errors.value = {}
  formError.value = ''
  editing.value = { name: '', stopsText: '', is_active: true }
}

function startEdit(route) {
  errors.value = {}
  formError.value = ''
  editing.value = {
    id: route.id,
    name: route.name,
    stopsText: route.stops.map((stop) => stop.name).join('\n'),
    is_active: route.is_active,
    in_use: route.in_use,
  }
}

async function save() {
  errors.value = {}
  formError.value = ''
  const stops = editing.value.stopsText.split('\n').map((line) => line.trim()).filter(Boolean)
  if (!stops.length) {
    errors.value = { stops: 'List at least one stop.' }
    return
  }

  saving.value = true
  try {
    const payload = { name: editing.value.name.trim(), stops, is_active: editing.value.is_active }
    if (editing.value.id) await api.put(`/routes/${editing.value.id}`, payload)
    else await api.post('/routes', payload)
    editing.value = null
    await load()
    emit('changed')
  } catch (error) {
    const found = validationErrors(error)
    const stopError = Object.entries(found).find(([key]) => key.startsWith('stops'))?.[1]
    errors.value = { ...found, stops: stopError ?? found.stops }
    if (!Object.keys(found).length) formError.value = errorMessage(error, 'Unable to save the route.')
  } finally {
    saving.value = false
  }
}

async function confirmDelete() {
  deleting.value = true
  try {
    await api.delete(`/routes/${toDelete.value.id}`)
    toDelete.value = null
    await load()
    emit('changed')
  } catch (error) {
    loadError.value = errorMessage(error, 'Unable to delete the route.')
    toDelete.value = null
  } finally {
    deleting.value = false
  }
}
</script>

<template>
  <BaseModal :open="open && !toDelete" title="Routes" subtitle="Predefined routes for shared rides, starting at the campus." @close="emit('close')">
    <!-- Add / edit form -->
    <div v-if="editing" class="flex flex-col gap-4">
      <BaseInput v-model="editing.name" label="Route name" placeholder="North – Cagayan Valley" :error="errors.name" required />
      <BaseTextarea
        v-if="!editing.in_use"
        v-model="editing.stopsText"
        label="Stops, one per line, in order from the campus"
        :placeholder="'Solano\nBagabag\nSantiago City'"
        :rows="7"
        :error="errors.stops"
        required
      />
      <div v-else>
        <p class="field-label">Stops</p>
        <p class="text-small text-ink">Campus → {{ editing.stopsText.split('\n').join(' → ') }}</p>
        <p class="mt-1 text-xs text-ink-muted">
          Trips use this route, so its stops are locked. Turn it off and add a new route for different stops.
        </p>
      </div>
      <label v-if="editing.id" class="inline-flex items-center gap-2 text-small text-ink">
        <input v-model="editing.is_active" type="checkbox" class="h-4 w-4 accent-primary" />
        In use (shown when marking a trip shareable)
      </label>
      <p v-if="formError" class="rounded-card bg-red-50 p-3 text-small font-medium text-red-700">{{ formError }}</p>
    </div>

    <!-- List -->
    <div v-else class="flex flex-col gap-3">
      <p v-if="loadError" class="rounded-card bg-red-50 p-3 text-small font-medium text-red-700">{{ loadError }}</p>
      <p v-if="loading" class="text-small text-ink-muted">Loading routes...</p>
      <ul v-else class="max-h-96 divide-y divide-line overflow-y-auto rounded-card border border-line">
        <li v-if="!routes.length" class="px-4 py-6 text-center text-small text-ink-muted">No routes yet.</li>
        <li v-for="route in routes" :key="route.id" class="flex items-start gap-3 px-4 py-3">
          <div class="min-w-0 flex-1">
            <p class="text-small font-medium text-ink">
              {{ route.name }}
              <span v-if="!route.is_active" class="ml-1 text-xs font-normal text-ink-muted">(turned off)</span>
            </p>
            <p class="text-xs text-ink-muted">Campus → {{ route.stops.map((stop) => stop.name).join(' → ') }}</p>
          </div>
          <BaseButton size="sm" variant="ghost" @click="startEdit(route)">Edit</BaseButton>
          <BaseButton size="sm" variant="ghost" class="text-red-700" @click="toDelete = route">
            {{ route.in_use ? 'Turn off' : 'Delete' }}
          </BaseButton>
        </li>
      </ul>
    </div>

    <template #footer>
      <template v-if="editing">
        <BaseButton variant="outline" @click="editing = null">Back</BaseButton>
        <BaseButton :loading="saving" @click="save">Save route</BaseButton>
      </template>
      <template v-else>
        <BaseButton variant="outline" @click="emit('close')">Close</BaseButton>
        <BaseButton @click="startAdd">+ Add route</BaseButton>
      </template>
    </template>
  </BaseModal>

  <BaseModal :open="Boolean(toDelete)" :title="toDelete?.in_use ? 'Turn off route?' : 'Delete route?'" @close="toDelete = null">
    <p class="text-small text-ink">
      <template v-if="toDelete?.in_use">
        Trips use “{{ toDelete?.name }}”, so it is turned off instead of deleted. It will no longer be offered for new shared trips.
      </template>
      <template v-else>Delete “{{ toDelete?.name }}”? This cannot be undone.</template>
    </p>
    <template #footer>
      <BaseButton variant="outline" :disabled="deleting" @click="toDelete = null">No, go back</BaseButton>
      <BaseButton variant="danger" :loading="deleting" @click="confirmDelete">Yes</BaseButton>
    </template>
  </BaseModal>
</template>
