<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import api, { errorMessage, validationErrors } from '@/lib/api'
import { useToast } from '@/composables/useToast'
import { useAuthStore } from '@/stores/auth'
import BaseCard from '@/components/ui/BaseCard.vue'
import BaseButton from '@/components/ui/BaseButton.vue'
import RefreshButton from '@/components/ui/RefreshButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'
import BaseSelect from '@/components/ui/BaseSelect.vue'
import BaseModal from '@/components/ui/BaseModal.vue'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import LoadError from '@/components/ui/LoadError.vue'
import { formatDateTime, fullName, ROLE_LABELS } from '@/lib/format'

const toast = useToast()
const authStore = useAuthStore()
const router = useRouter()
const users = ref([])
const drivers = ref([])
const paginationMeta = ref(null)
const loading = ref(true)
const loadError = ref('')
const search = ref('')
const page = ref(1)
const roleFilter = ref('')
const deletionFilter = ref('')
const editing = ref(null)
const editForm = ref(null)
const editErrors = ref({})
const editingUser = computed(() => users.value.find((user) => user.id === editing.value) ?? null)
const confirmDeleteUser = ref(null)
const transferRole = ref('')
const transferOptions = ref(null)
const transferSearch = ref('')
const transferTargetId = ref('')
const outgoingAction = ref('staff')
const transferPassword = ref('')
const transferErrors = ref({})
const transferLoading = ref(false)
const saving = ref(false)
const showCreate = ref(false)
const createErrors = ref({})
const emptyCreateForm = () => ({ first_name: '', last_name: '', username: '', position: '', phone_number: '', role: '', license_number: '', license_expiry_date: '', address: '', password: '', password_confirmation: '' })
const createForm = reactive(emptyCreateForm())
const createRoleOptions = [
  { value: 'staff', label: 'Staff' },
  { value: 'driver', label: 'Driver' },
  { value: 'faculty', label: 'Faculty / Requester' },
]
const roleOptions = [
  { value: 'administrator', label: 'Admin' },
  ...createRoleOptions,
]
const editableRoleOptions = createRoleOptions
const transferRoleLabel = computed(() => transferRole.value === 'administrator' ? 'Admin' : 'Super Admin')
const hasOutgoingHolder = computed(() => (transferOptions.value?.holder_count ?? 0) > 0)
const canTransferRole = computed(() => hasOutgoingHolder.value
  || (transferRole.value === 'administrator' && transferOptions.value?.holder_count === 0))
const transferCandidates = computed(() => transferOptions.value?.candidates ?? [])
const transferCandidateOptions = computed(() => transferCandidates.value.map((user) => ({
  value: String(user.id),
  label: `${fullName(user)} · ${user.username} (${ROLE_LABELS[user.role] ?? user.role})`,
})))
const editRoleOptions = computed(() => editForm.value?.role === 'administrator'
  ? [{ value: 'administrator', label: 'Admin' }]
  : editableRoleOptions)
const outgoingActionOptions = [
  { value: 'staff', label: 'Downgrade to Staff' },
  { value: 'inactive', label: 'Set Account to Inactive' },
]
const deletionOptions = [{ value: 'pending', label: 'Pending deactivation' }]

async function loadUsers() {
  loading.value = true
  loadError.value = ''
  try {
    const response = await api.get('/users', {
      params: {
        page: page.value,
        search: search.value || undefined,
        role: roleFilter.value || undefined,
        deletion_status: deletionFilter.value || undefined,
      },
    })

    users.value = response.data?.data ?? []
    paginationMeta.value = response.data?.meta ?? null
  } catch (error) {
    loadError.value = errorMessage(error, 'Unable to load users.')
  } finally { loading.value = false }
}
async function openTransfer(role) {
  transferRole.value = role
  transferOptions.value = null
  transferSearch.value = ''
  transferTargetId.value = ''
  outgoingAction.value = 'staff'
  transferPassword.value = ''
  transferErrors.value = {}
  transferLoading.value = true
  try {
    const response = await api.get('/users/role-transfer-options', { params: { role } })
    transferOptions.value = response.data
  } catch (error) {
    toast.error(errorMessage(error, 'Unable to load role-transfer options.'))
    transferRole.value = ''
  } finally { transferLoading.value = false }
}
function closeTransfer(force = false) {
  if (saving.value && !force) return
  transferRole.value = ''
  transferOptions.value = null
  transferPassword.value = ''
  transferErrors.value = {}
}
async function searchTransferCandidates() {
  if (!transferRole.value) return
  transferLoading.value = true
  transferTargetId.value = ''
  try {
    const response = await api.get('/users/role-transfer-options', {
      params: { role: transferRole.value, search: transferSearch.value || undefined },
    })
    transferOptions.value = response.data
  } catch (error) {
    toast.error(errorMessage(error, 'Unable to search active accounts.'))
  } finally { transferLoading.value = false }
}
async function confirmTransfer() {
  if (!transferRole.value || !transferTargetId.value) return
  saving.value = true
  transferErrors.value = {}
  try {
    await api.post('/users/role-transfers', {
      role: transferRole.value,
      target_user_id: Number(transferTargetId.value),
      outgoing_action: hasOutgoingHolder.value ? outgoingAction.value : null,
      password: transferPassword.value,
    })
    const transferredRole = transferRole.value
    closeTransfer(true)
    toast.success(`${transferredRole === 'administrator' ? 'Admin' : 'Super Admin'} role transferred successfully.`)
    if (transferredRole === 'super_admin') {
      await authStore.logout()
      await router.replace('/login')
      return
    }
    await loadUsers()
  } catch (error) {
    transferErrors.value = validationErrors(error)
    if (!Object.keys(transferErrors.value).length) toast.error(errorMessage(error, 'Unable to transfer the role.'))
  } finally { saving.value = false }
}

function changePage(value) {
  page.value = value
  loadUsers()
}

watch(search, (_, __, onCleanup) => {
  page.value = 1
  const timeout = setTimeout(loadUsers, 250)
  onCleanup(() => clearTimeout(timeout))
})

watch([roleFilter, deletionFilter], () => {
  page.value = 1
  loadUsers()
})

watch(transferSearch, (_, __, onCleanup) => {
  if (!transferRole.value) return
  const timeout = setTimeout(searchTransferCandidates, 250)
  onCleanup(() => clearTimeout(timeout))
})

function openCreate() {
  Object.assign(createForm, emptyCreateForm())
  createErrors.value = {}
  showCreate.value = true
}
async function createUser() {
  saving.value = true
  createErrors.value = {}
  try {
    const payload = { ...createForm, username: createForm.username.trim().toLowerCase() }
    // Driver accounts create their driver profile from the license fields.
    if (payload.role !== 'driver') {
      delete payload.license_number
      delete payload.license_expiry_date
      delete payload.address
    }
    await api.post('/register', payload)
    showCreate.value = false
    toast.success('User created successfully.')
    await Promise.all([loadUsers(), loadDrivers()])
  } catch (error) {
    createErrors.value = validationErrors(error)
    if (!Object.keys(createErrors.value).length) toast.error(errorMessage(error, 'Unable to create the user.'))
  } finally { saving.value = false }
}
function startEdit(user) {
  editing.value = user.id
  const profile = drivers.value.find((driver) => driver.id === user.driver_id)
  editForm.value = {
    first_name: user.first_name,
    last_name: user.last_name,
    username: user.username,
    position: user.position ?? '',
    phone_number: user.phone_number ?? profile?.contact_number ?? '',
    role: user.role,
    driver_id: user.driver_id ?? null,
    license_number: profile?.license_number ?? '',
    license_expiry_date: profile?.license_expiry_date ?? '',
    address: profile?.address ?? '',
    password: '',
  }
  editErrors.value = {}
}
function cancelEdit() { editing.value = null; editForm.value = null; editErrors.value = {} }
async function saveEdit() {
  const user = editingUser.value
  if (!user || !editForm.value) return

  saving.value = true
  editErrors.value = {}
  try {
    const payload = { ...editForm.value, username: editForm.value.username.trim().toLowerCase() }
    if (!payload.password) delete payload.password
    if (payload.role !== 'driver') {
      payload.driver_id = null
      delete payload.license_number
      delete payload.license_expiry_date
      delete payload.address
    }
    const response = await api.put(`/users/${user.id}`, payload)
    const updated = response.data?.data ?? response.data
    users.value = users.value.map((item) => item.id === user.id ? updated : item)
    if (payload.role === 'driver') await loadDrivers()
    cancelEdit()
    toast.success('User account updated.')
  } catch (error) {
    editErrors.value = validationErrors(error)
    if (!Object.keys(editErrors.value).length) toast.error(errorMessage(error, 'Unable to update user account.'))
  }
  finally { saving.value = false }
}
async function requestDelete() {
  if (!confirmDeleteUser.value) return
  saving.value = true
  try {
    await api.delete(`/users/${confirmDeleteUser.value.id}`)
    toast.success('Account deactivated. Personal details will be anonymized after 30 days; historical records remain.')
    confirmDeleteUser.value = null
    await loadUsers()
    if (!users.value.length && page.value > 1) {
      page.value -= 1
      await loadUsers()
    }
  } catch (error) { toast.error(errorMessage(error, 'Unable to schedule account deactivation.')) }
  finally { saving.value = false }
}
async function cancelDeletion(user) {
  saving.value = true
  try {
    const response = await api.post(`/users/${user.id}/cancel-deletion`)
    const restored = response.data?.data ?? response.data
    users.value = users.value.map((item) => item.id === user.id ? restored : item)
    toast.success('Account deactivation cancelled. The account is active again.')
  } catch (error) { toast.error(errorMessage(error, 'Unable to cancel deactivation.')) }
  finally { saving.value = false }
}
async function loadDrivers() {
  try {
    const response = await api.get('/drivers')
    drivers.value = response.data?.data ?? []
  } catch (error) {
    toast.error(errorMessage(error, 'Unable to load driver profiles.'))
  }
}

onMounted(() => {
  loadUsers()
  loadDrivers()
})
</script>

<template>
  <div class="flex flex-col gap-page">
    <div class="page-header">
      <div class="page-header-copy">
        <h1 class="text-page-title">User accounts</h1>
        <p class="mt-1 text-small text-ink-muted">View and manage user accounts.</p>
      </div>
      <div class="page-actions">
        <RefreshButton :loading="loading" label="Refresh users" @click="loadUsers" />
        <BaseButton size="sm" variant="outline" @click="openTransfer('administrator')">Transfer Admin</BaseButton>
        <BaseButton size="sm" variant="outline" @click="openTransfer('super_admin')">Transfer Super Admin</BaseButton>
        <BaseButton size="sm" @click="openCreate">+ Create user</BaseButton>
      </div>
    </div>

    <BaseCard>
      <div class="mb-4 flex flex-col gap-3">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
          <div class="font-semibold">Accounts <span class="text-small font-normal text-ink-muted">({{ paginationMeta?.total ?? 0 }})</span></div>
          <div class="flex min-w-0 flex-1">
            <BaseInput
              v-model="search"
              class="min-w-0 flex-1 sm:w-72 sm:flex-none"
              type="search"
              placeholder="Search users..."
            />
          </div>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <BaseSelect v-model="roleFilter" :options="roleOptions" placeholder="All roles" allow-empty />
          <BaseSelect v-model="deletionFilter" :options="deletionOptions" placeholder="All account statuses" allow-empty />
        </div>
      </div>
      <div v-if="loading" class="flex justify-center p-12" aria-label="Loading accounts">
        <div class="h-8 w-8 animate-spin rounded-full border-2 border-line border-t-primary" />
      </div>
      <LoadError v-else-if="loadError" :message="loadError" @retry="loadUsers" />
      <div v-else-if="!users.length" class="py-8 text-center text-ink-muted">No user accounts found.</div>
      <div v-else class="space-y-3">
        <article v-for="user in users" :key="user.id" class="rounded-card border border-line p-4 transition hover:border-primary-200 hover:shadow-sm">
          <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
            <div class="min-w-0">
              <div class="flex flex-wrap items-center gap-2">
                <h2 class="text-base font-semibold">{{ fullName(user) }}</h2>
                <span class="rounded-full bg-primary-50 px-2.5 py-1 text-xs font-semibold text-primary-700">{{ ROLE_LABELS[user.role] ?? user.role }}</span>
                <span v-if="user.deletion_requested_at" class="rounded-full bg-red-50 px-2.5 py-1 text-xs font-semibold text-red-700">Pending deactivation</span>
                <span v-else-if="!user.is_active" class="rounded-full bg-neutral-100 px-2.5 py-1 text-xs font-semibold text-neutral-600">Inactive</span>
              </div>
              <p class="mt-1 break-all text-small text-ink-muted">@{{ user.username }}</p>
              <p v-if="user.position || user.phone_number" class="mt-1 text-small text-ink-muted">{{ [user.position, user.phone_number].filter(Boolean).join(' · ') }}</p>
              <p v-if="user.deletion_requested_at" class="mt-2 text-small text-red-700">Requested {{ formatDateTime(user.deletion_requested_at) }}. Deactivation processing after {{ formatDateTime(user.deletion_due_at) }}. Historical requests, allocations, and trips will be retained.</p>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
              <BaseButton v-if="user.deletion_requested_at" variant="outline" size="sm" :loading="saving" @click="cancelDeletion(user)">Cancel deactivation</BaseButton>
              <template v-else>
                <BaseButton variant="outline" size="sm" @click="startEdit(user)">Edit</BaseButton>
                <BaseButton
                  v-if="user.role !== 'administrator'"
                  variant="danger"
                  size="sm"
                  @click="confirmDeleteUser = user"
                >
                  Deactivate account
                </BaseButton>
              </template>
            </div>
          </div>
        </article>
      </div>
      <PaginationBar v-if="!loading" :meta="paginationMeta" @change="changePage" />
    </BaseCard>

    <BaseModal
      :open="Boolean(editingUser)"
      title="Edit user account"
      :subtitle="editingUser ? fullName(editingUser) : ''"
      @close="!saving && cancelEdit()"
    >
      <form v-if="editingUser && editForm" class="grid gap-4 sm:grid-cols-2" @submit.prevent="saveEdit">
        <BaseInput
          v-model="editForm.first_name"
          label="First name"
          input-filter="name"
          pattern="[\p{L}\p{M}]+(?:[ .’'\-][\p{L}\p{M}]+)*"
          title="Use letters, spaces, apostrophes, periods, or hyphens."
          :error="editErrors.first_name"
          required
        />
        <BaseInput
          v-model="editForm.last_name"
          label="Last name"
          input-filter="name"
          pattern="[\p{L}\p{M}]+(?:[ .’'\-][\p{L}\p{M}]+)*"
          title="Use letters, spaces, apostrophes, periods, or hyphens."
          :error="editErrors.last_name"
          required
        />
        <div class="sm:col-span-2">
          <BaseInput
            v-model="editForm.username"
            label="Username"
            placeholder="e.g. tony.basatan"
            hint="Lowercase letters and numbers, separated by dots, hyphens, or underscores."
            :error="editErrors.username"
            required
          />
        </div>
        <BaseSelect
          v-model="editForm.role"
          label="Role"
          :options="editRoleOptions"
          :disabled="editingUser.role === 'administrator'"
          :error="editErrors.role"
          required
        />
        <p v-if="editingUser.role === 'administrator'" class="text-xs text-ink-muted sm:col-span-2">
          Admin role changes must use the Transfer Admin workflow.
        </p>
        <template v-if="editForm.role === 'driver'">
          <BaseInput
            v-model="editForm.license_number"
            label="License number"
            :error="editErrors.license_number"
            :required="!editForm.driver_id"
          />
          <BaseInput
            v-model="editForm.license_expiry_date"
            label="License expiry date"
            type="date"
            :error="editErrors.license_expiry_date"
            :required="!editForm.driver_id"
          />
          <div class="sm:col-span-2">
            <BaseInput v-model="editForm.address" label="Address (optional)" :error="editErrors.address" />
          </div>
        </template>
        <BaseInput v-model="editForm.position" label="Position / designation" :error="editErrors.position" />
        <BaseInput
          v-if="editForm.role === 'driver'"
          v-model="editForm.phone_number"
          label="Mobile number"
          type="tel"
          input-mode="numeric"
          input-filter="digits"
          pattern="09[0-9]{9}"
          title="Enter an 11-digit mobile number starting with 09."
          placeholder="09XXXXXXXXX"
          max-length="11"
          :error="editErrors.phone_number"
          required
        />
        <BaseInput
          v-else
          v-model="editForm.phone_number"
          label="Phone number"
          type="tel"
          input-mode="tel"
          input-filter="phone"
          pattern="(?=(?:[^0-9]*[0-9]){7})(?:[0-9]|\+|\(|\)| |-|\.){7,20}"
          title="Use 7 to 20 digits, spaces, parentheses, plus signs, hyphens, or periods."
          max-length="20"
          :error="editErrors.phone_number"
        />
        <div class="sm:col-span-2">
          <BaseInput
            v-model="editForm.password"
            label="New password (optional)"
            type="password"
            hint="Leave blank to keep the current password."
            :error="editErrors.password"
          />
        </div>
        <div class="flex justify-end gap-2 sm:col-span-2">
          <BaseButton type="button" variant="outline" :disabled="saving" @click="cancelEdit">Cancel</BaseButton>
          <BaseButton type="submit" :loading="saving">Confirm changes</BaseButton>
        </div>
      </form>
    </BaseModal>

    <BaseModal
      :open="Boolean(transferRole)"
      :title="`Transfer ${transferRoleLabel}`"
      subtitle="Confirm the new role holder and the outgoing account action."
      @close="closeTransfer()"
    >
      <div v-if="transferLoading && !transferOptions" class="py-8 text-center text-ink-muted">
        Loading transfer options...
      </div>
      <form v-else class="grid gap-4" @submit.prevent="confirmTransfer">
        <div v-if="hasOutgoingHolder" class="rounded-card border border-line bg-neutral-50 p-3">
          <p class="font-semibold">Current active {{ transferRoleLabel }} holder{{ transferOptions.holder_count === 1 ? '' : 's' }}</p>
          <ul class="mt-2 space-y-2">
            <li v-for="holder in transferOptions.current_holders" :key="holder.id">
              <p>{{ fullName(holder) }}</p>
              <p class="break-all text-small text-ink-muted">@{{ holder.username }}</p>
            </li>
          </ul>
        </div>
        <p v-else-if="transferOptions && transferRole === 'administrator' && transferOptions.holder_count === 0" class="rounded-card border border-line bg-neutral-50 p-3 text-small">
          There is no active Admin holder. This workflow will assign the vacant Admin position.
        </p>
        <p v-else-if="transferOptions" class="rounded-card border border-red-200 bg-red-50 p-3 text-small text-red-800">
          Transfer requires exactly one active {{ transferRoleLabel }} holder. The system currently has {{ transferOptions.holder_count }}.
        </p>

        <BaseInput
          v-model="transferSearch"
          label="Find an active account"
          type="search"
          placeholder="Search name or username..."
        />
        <BaseSelect
          v-model="transferTargetId"
          label="New role holder"
          :options="transferCandidateOptions"
          :error="transferErrors.target_user_id"
          :disabled="transferLoading || !canTransferRole"
          placeholder="Select an active user"
          required
        />
        <p v-if="!transferLoading && transferOptions && !transferCandidates.length" class="text-xs text-ink-muted">
          No eligible active accounts found.
        </p>
        <BaseSelect
          v-if="hasOutgoingHolder"
          v-model="outgoingAction"
          label="Outgoing holder"
          :options="outgoingActionOptions"
          :error="transferErrors.outgoing_action"
          required
        />
        <p v-if="transferOptions?.holder_count > 1" class="text-xs text-ink-muted">
          The selected outgoing action will apply to every current active holder listed above so the system ends with one active {{ transferRoleLabel }}.
        </p>
        <BaseInput
          v-model="transferPassword"
          label="Re-enter your Super Admin password"
          type="password"
          autocomplete="current-password"
          :error="transferErrors.password"
          required
        />
        <p class="text-xs text-ink-muted">
          Any outgoing holder will be signed out on all devices. Account records and audit history are retained.
        </p>
        <div class="flex justify-end gap-2">
          <BaseButton type="button" variant="outline" :disabled="saving" @click="closeTransfer()">Cancel</BaseButton>
          <BaseButton
            type="submit"
            :loading="saving"
            :disabled="!transferTargetId || !canTransferRole"
          >
            Confirm transfer
          </BaseButton>
        </div>
      </form>
    </BaseModal>

    <BaseModal :open="showCreate" title="Create user account" subtitle="Add a Staff, Driver, or Faculty / Requester account" @close="showCreate = false">
      <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="createUser">
        <BaseInput
          v-model="createForm.first_name"
          label="First name"
          input-filter="name"
          pattern="[\p{L}\p{M}]+(?:[ .’'\-][\p{L}\p{M}]+)*"
          title="Use letters, spaces, apostrophes, periods, or hyphens."
          :error="createErrors.first_name"
          required
        />
        <BaseInput
          v-model="createForm.last_name"
          label="Last name"
          input-filter="name"
          pattern="[\p{L}\p{M}]+(?:[ .’'\-][\p{L}\p{M}]+)*"
          title="Use letters, spaces, apostrophes, periods, or hyphens."
          :error="createErrors.last_name"
          required
        />
        <div class="sm:col-span-2">
          <BaseInput
            v-model="createForm.username"
            label="Username"
            placeholder="e.g. tony.basatan"
            hint="Lowercase letters and numbers, separated by dots, hyphens, or underscores."
            autocomplete="off"
            :error="createErrors.username"
            required
          />
        </div>
        <BaseSelect v-model="createForm.role" label="Role" :options="createRoleOptions" :error="createErrors.role" required />
        <BaseInput v-model="createForm.position" label="Position / designation" :error="createErrors.position" />
        <BaseInput
          v-if="createForm.role === 'driver'"
          v-model="createForm.phone_number"
          label="Mobile number"
          type="tel"
          input-mode="numeric"
          input-filter="digits"
          pattern="09[0-9]{9}"
          title="Enter an 11-digit mobile number starting with 09."
          placeholder="09XXXXXXXXX"
          max-length="11"
          :error="createErrors.phone_number"
          required
        />
        <BaseInput
          v-else
          v-model="createForm.phone_number"
          label="Phone number"
          type="tel"
          input-mode="tel"
          input-filter="phone"
          pattern="(?=(?:[^0-9]*[0-9]){7})(?:[0-9]|\+|\(|\)| |-|\.){7,20}"
          title="Use 7 to 20 digits, spaces, parentheses, plus signs, hyphens, or periods."
          max-length="20"
          :error="createErrors.phone_number"
        />
        <!-- A Driver account creates the driver profile shown on the Allocations page. -->
        <template v-if="createForm.role === 'driver'">
          <BaseInput v-model="createForm.license_number" label="License number" :error="createErrors.license_number" required />
          <BaseInput
            v-model="createForm.license_expiry_date"
            label="License expiry date"
            type="date"
            :error="createErrors.license_expiry_date"
            required
          />
          <div class="sm:col-span-2">
            <BaseInput v-model="createForm.address" label="Address (optional)" :error="createErrors.address" />
          </div>
        </template>
        <div class="grid gap-4 sm:col-span-2 sm:grid-cols-2">
          <BaseInput v-model="createForm.password" label="Password" type="password" :error="createErrors.password" required />
          <BaseInput v-model="createForm.password_confirmation" label="Confirm password" type="password" :error="createErrors.password_confirmation" required />
        </div>
        <div class="flex justify-end gap-2 sm:col-span-2">
          <BaseButton type="button" variant="outline" @click="showCreate = false">Cancel</BaseButton>
          <BaseButton type="submit" :loading="saving">Create user</BaseButton>
        </div>
      </form>
    </BaseModal>

    <BaseModal :open="!!confirmDeleteUser" title="Deactivate User Account?" @close="confirmDeleteUser = null">
      <template v-if="confirmDeleteUser">
        <div class="space-y-4 text-body">
          <p>You are about to deactivate this account.</p>
          <div class="rounded-card border border-line bg-neutral-50 p-3">
            <p><strong>User:</strong> {{ fullName(confirmDeleteUser) }}</p>
            <p class="mt-1 break-all"><strong>Username:</strong> {{ confirmDeleteUser.username }}</p>
          </div>
          <div>
            <p class="font-semibold">What will happen?</p>
            <ul class="mt-2 list-disc space-y-2 pl-5 text-small text-ink-muted">
              <li>The account will be disabled immediately, and its active tokens will be revoked.</li>
              <li>Personal account details will be anonymized after 30 full days. You can restore the account before the deadline.</li>
              <li>The account row, historical requests, allocations, and trips remain in the database to preserve audit history and foreign-key references.</li>
            </ul>
          </div>
          <p>Please confirm that you want to proceed. This action immediately disables the user's account.</p>
        </div>
        <div class="mt-6 flex justify-end gap-2">
          <BaseButton variant="outline" :disabled="saving" @click="confirmDeleteUser = null">Cancel</BaseButton>
          <BaseButton variant="danger" :loading="saving" @click="requestDelete">Deactivate account</BaseButton>
        </div>
      </template>
    </BaseModal>
  </div>
</template>
