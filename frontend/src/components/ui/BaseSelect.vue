<script setup>
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue'

const props = defineProps({
  modelValue: { type: [String, Number], default: '' },
  label: { type: String, default: '' },
  options: { type: Array, default: () => [] }, // [{ value, label, detail?, disabled? }]
  richOptions: { type: Boolean, default: false },
  placeholder: { type: String, default: 'Select an option' },
  allowEmpty: { type: Boolean, default: false }, // lets the placeholder be picked, e.g. "All status"
  error: { type: String, default: '' },
  required: { type: Boolean, default: false },
  disabled: { type: Boolean, default: false },
})

const emit = defineEmits(['update:modelValue'])

const isOpen = ref(false)
const activeIndex = ref(-1)
const trigger = ref(null)
const menu = ref(null)
const optionElements = ref([])
const menuStyle = ref({})
const triggerId = useId()
const menuId = useId()

const selectedOption = computed(() =>
  props.options.find((option) => String(option.value) === String(props.modelValue)),
)
const menuOptions = computed(() =>
  props.allowEmpty
    ? [{ value: '', label: props.placeholder, primaryLabel: props.placeholder }, ...props.options]
    : props.options,
)
const selectedLabel = computed(() =>
  selectedOption.value?.primaryLabel || selectedOption.value?.label || props.placeholder,
)

function firstEnabledIndex(start = 0, direction = 1) {
  for (let offset = 0; offset < menuOptions.value.length; offset += 1) {
    const index = (start + offset * direction + menuOptions.value.length) % menuOptions.value.length
    if (!menuOptions.value[index].disabled) return index
  }

  return -1
}

function updateMenuPosition() {
  if (!trigger.value) return

  const rect = trigger.value.getBoundingClientRect()
  const viewportPadding = 8
  const width = Math.min(rect.width, window.innerWidth - viewportPadding * 2)
  const left = Math.min(
    Math.max(viewportPadding, rect.left),
    window.innerWidth - width - viewportPadding,
  )
  const spaceBelow = window.innerHeight - rect.bottom - viewportPadding
  const spaceAbove = rect.top - viewportPadding
  const openAbove = spaceBelow < 220 && spaceAbove > spaceBelow
  const availableHeight = openAbove ? spaceAbove : spaceBelow
  const maxHeight = Math.max(100, Math.min(360, availableHeight))
  const top = openAbove
    ? Math.max(viewportPadding, rect.top - maxHeight - 4)
    : Math.min(rect.bottom + 4, window.innerHeight - maxHeight - viewportPadding)

  menuStyle.value = {
    top: `${top}px`,
    left: `${left}px`,
    width: `${width}px`,
    maxHeight: `${maxHeight}px`,
  }
}

function setOptionElement(element, index) {
  if (element) optionElements.value[index] = element
}

async function focusOption(index) {
  activeIndex.value = index
  await nextTick()
  optionElements.value[index]?.focus()
}

async function openMenu() {
  if (props.disabled || isOpen.value) return

  const selectedIndex = menuOptions.value.findIndex(
    (option) => String(option.value) === String(props.modelValue) && !option.disabled,
  )
  activeIndex.value = selectedIndex >= 0 ? selectedIndex : firstEnabledIndex()
  isOpen.value = true
  await nextTick()
  updateMenuPosition()
  if (activeIndex.value >= 0) focusOption(activeIndex.value)
}

function closeMenu(returnFocus = false) {
  isOpen.value = false
  if (returnFocus) nextTick(() => trigger.value?.focus())
}

function chooseOption(option) {
  if (option.disabled) return
  emit('update:modelValue', option.value)
  closeMenu(true)
}

function moveActiveOption(direction) {
  if (activeIndex.value < 0) return
  const start = (activeIndex.value + direction + menuOptions.value.length) % menuOptions.value.length
  const next = firstEnabledIndex(start, direction)
  if (next >= 0) focusOption(next)
}

function handleTriggerKeydown(event) {
  if (!['ArrowDown', 'ArrowUp', 'Enter', ' '].includes(event.key)) return
  event.preventDefault()
  openMenu()
}

function handleMenuKeydown(event) {
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault()
    moveActiveOption(event.key === 'ArrowDown' ? 1 : -1)
  } else if (event.key === 'Escape') {
    event.preventDefault()
    closeMenu(true)
  } else if (event.key === 'Enter' && activeIndex.value >= 0) {
    event.preventDefault()
    chooseOption(menuOptions.value[activeIndex.value])
  }
}

function handleOutsidePointerDown(event) {
  if (trigger.value?.contains(event.target) || menu.value?.contains(event.target)) return
  closeMenu()
}

function handleFocusOut(event) {
  if (trigger.value?.contains(event.relatedTarget) || menu.value?.contains(event.relatedTarget)) return
  closeMenu()
}

function removeOpenListeners() {
  document.removeEventListener('pointerdown', handleOutsidePointerDown, true)
  window.removeEventListener('resize', updateMenuPosition)
  window.removeEventListener('scroll', updateMenuPosition, true)
}

watch(isOpen, async (open) => {
  if (!open) {
    removeOpenListeners()
    return
  }

  await nextTick()
  updateMenuPosition()
  document.addEventListener('pointerdown', handleOutsidePointerDown, true)
  window.addEventListener('resize', updateMenuPosition)
  window.addEventListener('scroll', updateMenuPosition, true)
})

onBeforeUnmount(removeOpenListeners)
</script>

<template>
  <div class="w-full min-w-0">
    <label v-if="label" :for="richOptions ? triggerId : undefined" class="field-label">
      {{ label }}
      <span v-if="required" class="text-red-500">*</span>
    </label>

    <template v-if="richOptions">
      <button
        :id="triggerId"
        ref="trigger"
        type="button"
        class="field-control flex items-center justify-between gap-3 text-left"
        style="height: 56px; min-height: 56px"
        :class="[
          error ? 'field-error' : '',
          disabled ? 'cursor-not-allowed opacity-60' : 'cursor-pointer',
        ]"
        :disabled="disabled"
        aria-haspopup="listbox"
        :aria-expanded="isOpen"
        :aria-controls="menuId"
        :aria-required="required"
        @click="isOpen ? closeMenu() : openMenu()"
        @keydown="handleTriggerKeydown"
      >
        <span class="min-w-0 flex-1">
          <span class="block truncate" :class="selectedOption ? 'text-ink' : 'text-ink-muted'">
            {{ selectedLabel }}
          </span>
        </span>
        <svg
          class="h-4 w-4 shrink-0 text-ink-muted transition-transform"
          :class="{ 'rotate-180': isOpen }"
          viewBox="0 0 24 24"
          fill="none"
          stroke="currentColor"
          stroke-width="2"
          aria-hidden="true"
        >
          <path d="m6 9 6 6 6-6" />
        </svg>
      </button>

      <Teleport to="body">
        <div
          v-if="isOpen"
          :id="menuId"
          ref="menu"
          class="fixed z-[70] overflow-y-auto rounded-card border border-line bg-white shadow-pop"
          :style="menuStyle"
          role="listbox"
          :aria-label="label || placeholder"
          @keydown="handleMenuKeydown"
          @focusout="handleFocusOut"
        >
          <button
            v-for="(option, index) in menuOptions"
            :key="option.value"
            :ref="(element) => setOptionElement(element, index)"
            type="button"
            role="option"
            class="block min-h-14 w-full border-b border-line px-3 py-2 text-left last:border-0"
            :class="[
              String(option.value) === String(modelValue) ? 'bg-secondary-50' : '',
              option.disabled
                ? 'cursor-not-allowed bg-neutral-50 text-ink-muted'
                : 'cursor-pointer hover:bg-secondary-50 focus:bg-secondary-50 focus:outline-none',
            ]"
            :disabled="option.disabled"
            :aria-selected="String(option.value) === String(modelValue)"
            @focus="activeIndex = index"
            @click="chooseOption(option)"
          >
            <span
              class="block whitespace-normal break-words font-medium"
              :class="option.disabled ? 'text-ink-muted' : 'text-ink'"
            >
              {{ option.primaryLabel || option.label }}
            </span>
            <span v-if="option.detail" class="mt-1 block whitespace-normal break-words text-small text-ink-muted">
              {{ option.detail }}
            </span>
          </button>
        </div>
      </Teleport>
    </template>

    <select
      v-else
      :id="triggerId"
      :value="modelValue"
      :disabled="disabled"
      :required="required"
      class="field-control appearance-none bg-[length:16px] bg-[right_12px_center] bg-no-repeat pr-10"
      style="background-image: url('data:image/svg+xml;utf8,<svg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 24 24%22 fill=%22none%22 stroke=%22%236b7280%22 stroke-width=%222%22><path d=%22M6 9l6 6 6-6%22/></svg>')"
      :class="{ 'field-error': error }"
      @change="emit('update:modelValue', $event.target.value)"
    >
      <option value="" :disabled="!allowEmpty">{{ placeholder }}</option>
      <option v-for="option in options" :key="option.value" :value="option.value" :disabled="option.disabled">
        {{ option.label }}
      </option>
    </select>

    <p v-if="error" class="mt-1 text-small text-red-600">{{ error }}</p>
  </div>
</template>