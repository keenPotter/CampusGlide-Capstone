<script setup>
defineProps({
  open: { type: Boolean, default: false },
  title: { type: String, default: '' },
  subtitle: { type: String, default: '' },
})

const emit = defineEmits(['close'])
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-150"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-150"
      leave-to-class="opacity-0"
    >
      <div
        v-if="open"
        class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4 sm:p-page"
        @click.self="emit('close')"
      >
        <div
            class="max-h-[calc(100dvh-2rem-env(safe-area-inset-bottom))] w-full overflow-y-auto overscroll-contain rounded-card bg-white shadow-pop sm:max-h-[90vh] sm:max-w-lg"
        >
          <header class="flex items-start justify-between gap-4 border-b border-line px-4 py-4 sm:px-card sm:py-card">
            <div class="min-w-0">
              <h2 class="break-words text-section-title">{{ title }}</h2>
              <p v-if="subtitle" class="mt-0.5 break-words text-small text-ink-muted">{{ subtitle }}</p>
            </div>
            <button
              type="button"
              class="rounded-card p-1 text-ink-muted hover:bg-neutral-100"
              @click="emit('close')"
            >
              <span class="sr-only">Close</span>
              <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <path d="M18 6 6 18M6 6l12 12" />
              </svg>
            </button>
          </header>

          <div class="modal-body p-card">
            <slot />
          </div>

          <footer v-if="$slots.footer" class="modal-footer grid grid-cols-2 gap-3 border-t border-line px-4 py-4 sm:flex sm:flex-wrap sm:justify-end sm:px-card sm:py-card">
            <slot name="footer" />
          </footer>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.modal-body :deep(.field-label) {
  text-transform: capitalize;
}

.modal-body :deep(button),
.modal-footer :deep(button) {
  height: 2rem;
  padding-right: 0.5rem;
  padding-left: 0.5rem;
  font-size: 0.875rem;
  line-height: 1.25rem;
}

.modal-footer :deep(button) {
  width: 100%;
}

@media (min-width: 640px) {
  .modal-footer :deep(button) {
    width: auto;
  }
}
</style>