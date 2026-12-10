<script setup>
// The summary number card used at the top of every module.
defineProps({
  label: { type: String, required: true },
  value: { type: [String, Number], required: true },
  tone: { type: String, default: 'primary' }, // primary | secondary | danger | neutral
})

const tones = {
  primary: 'bg-primary-50 text-primary-700',
  secondary: 'bg-secondary-50 text-secondary-700',
  danger: 'bg-red-50 text-red-700',
  neutral: 'bg-neutral-100 text-ink-muted',
}
</script>

<template>
  <div class="stat-card">
    <span class="inline-flex rounded-full px-2 py-0.5 text-small font-medium" :class="tones[tone] ?? tones.primary">
      {{ label }}
    </span>
    <p class="mt-2 text-2xl font-bold">{{ value }}</p>
    <slot />
  </div>
</template>
