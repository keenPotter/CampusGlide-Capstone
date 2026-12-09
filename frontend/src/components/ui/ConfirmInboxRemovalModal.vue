<script setup>
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseModal from '@/components/ui/BaseModal.vue'

defineProps({
  open: { type: Boolean, default: false },
  documentName: { type: String, default: 'shared document' },
  loading: { type: Boolean, default: false },
  error: { type: String, default: '' },
})

const emit = defineEmits(['cancel', 'confirm'])
</script>

<template>
  <BaseModal
    :open="open"
    :title="`Remove ${documentName} from your inbox?`"
    @close="emit('cancel')"
  >
    <p class="text-small text-ink">
      This only removes the shared item from your inbox. It does not delete the original record or
      affect anyone else's copy.
    </p>
    <p v-if="error" class="mt-3 text-small text-red-700" role="alert">{{ error }}</p>

    <template #footer>
      <BaseButton variant="outline" :disabled="loading" @click="emit('cancel')">
        Keep in inbox
      </BaseButton>
      <BaseButton variant="danger" :loading="loading" @click="emit('confirm')">
        Remove from inbox
      </BaseButton>
    </template>
  </BaseModal>
</template>
