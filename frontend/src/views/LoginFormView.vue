<script setup>
import { reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { errorMessage, validationErrors } from '@/lib/api'
import { useToast } from '@/composables/useToast'
import BaseButton from '@/components/ui/BaseButton.vue'
import BaseInput from '@/components/ui/BaseInput.vue'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const form = reactive({ username: '', password: '' })
const errors = ref({})
const loading = ref(false)
const capsLockActive = ref(false)

function focusPassword(event) {
  event.target.form?.elements.namedItem('cg-login-password')?.focus()
}

function updateCapsLock(event) {
  capsLockActive.value = event.getModifierState('CapsLock')
}

async function submit() {
  if (capsLockActive.value) {
    toast.error('Caps Lock is on. Turn it off before logging in.')
    return
  }
  loading.value = true
  errors.value = {}
  try {
    await auth.login(form)
    toast.success('Signed in successfully.')
    router.push(route.query.redirect ?? { name: 'dashboard' })
  } catch (error) {
    errors.value = validationErrors(error)
    if (!Object.keys(errors.value).length) toast.error(errorMessage(error, 'Unable to log in.'))
  } finally {
    loading.value = false
  }
}
</script>

<template>
  <section class="mx-auto w-full max-w-sm">
    <div class="mb-7">
      <h1 class="mt-2 text-3xl font-bold text-ink">CampusGlide</h1>
      <p class="mt-2 text-sm leading-6 text-ink-muted">Campus Trip Scheduling System</p>
    </div>
    <form class="flex flex-col gap-4" autocomplete="off" @submit.prevent="submit" @keydown.capture="updateCapsLock" @keyup.capture="updateCapsLock">
      <BaseInput v-model="form.username" id="cg-login-username" label="Username" type="text" placeholder="Enter your username" autocapitalize="none" spellcheck="false" name="cg-login-username" :error="errors.username" required autocomplete="off" @keydown.enter.prevent="focusPassword" />
      <BaseInput v-model="form.password" id="cg-login-password" label="Password" type="password" placeholder="Enter your password" name="cg-login-password" :error="errors.password" required autocomplete="new-password" :show-password-toggle="true" />
      <p v-if="capsLockActive" role="alert" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Caps Lock is on. Turn it off before logging in.</p>
      <BaseButton type="submit" :loading="loading" block class="mt-2 bg-primary-800! font-bold hover:bg-primary-900! active:bg-primary-900!">Log in</BaseButton>
    </form>
  </section>
</template>
