<script setup>
import { reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api, { errorMessage } from '../api'

// The page the emailed link opens (/reset-password?token=…&email=…): choose a new password.
const route = useRoute()
const router = useRouter()
const form = reactive({ token: String(route.query.token || ''), email: String(route.query.email || ''), password: '', password_confirmation: '' })
const showPass = ref(false)
const busy = ref(false)
const error = ref('')
const done = ref(false)
const broken = !form.token || !form.email // opened without the link's details

async function submit() {
  busy.value = true
  error.value = ''
  try {
    await api.post('/reset-password', form)
    done.value = true
    setTimeout(() => router.push('/login'), 2500)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="lg-page">
    <div class="lg-card">
      <form class="lg-form" @submit.prevent="submit">
        <h1>Choose a new password</h1>

        <p v-if="done" class="lg-ok">Your password has been changed. Taking you to the sign-in page…</p>
        <p v-else-if="broken" class="lg-err">This link is incomplete. Open the link from the email again, or <router-link to="/forgot-password" class="lg-link">ask for a new one</router-link>.</p>
        <template v-else>
          <div v-if="error" class="lg-err">{{ error }} <router-link to="/forgot-password" class="lg-link">Ask for a new link</router-link></div>
          <p class="lg-help">For <b>{{ form.email }}</b>. At least 8 characters.</p>
          <div class="lg-field">
            <input v-model="form.password" :type="showPass ? 'text' : 'password'" placeholder="New password" minlength="8" autocomplete="new-password" required />
            <button type="button" class="lg-eye" :aria-label="showPass ? 'Hide password' : 'Show password'" @click="showPass = !showPass">{{ showPass ? 'Hide' : 'Show' }}</button>
          </div>
          <div class="lg-field"><input v-model="form.password_confirmation" :type="showPass ? 'text' : 'password'" placeholder="Confirm new password" minlength="8" autocomplete="new-password" required /></div>
          <div class="lg-actions"><button class="lg-btn" :disabled="busy">{{ busy ? 'Saving…' : 'Change password' }}</button></div>
        </template>
        <p class="lg-back"><router-link to="/login" class="lg-link">← Back to sign in</router-link></p>
      </form>

      <div class="lg-brand">
        <div class="lg-logo">FranchiseCare<span>Marketing</span></div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.lg-page { min-height: 100vh; background: #f3f4f6; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 16px; font-family: Roboto, Inter, system-ui, sans-serif; }
.lg-card { display: flex; width: 100%; max-width: 680px; min-height: 338px; background: #fff; border-radius: 10px; overflow: hidden; box-shadow: 0 2px 6px rgba(0, 0, 0, .18); }
.lg-form { flex: 0 0 60%; padding: 34px 35px 24px; }
.lg-form h1 { font-size: 24px; font-weight: 400; margin: 0 0 18px; color: #212121; }
.lg-help { color: #6b6b6b; font-size: 14px; margin: 0 0 26px; line-height: 1.5; word-break: break-all; }
.lg-ok { background: #e8f5e9; color: #1b5e20; padding: 12px 14px; border-radius: 4px; font-size: 14px; line-height: 1.5; margin: 0 0 18px; }
.lg-field { position: relative; margin-bottom: 26px; }
.lg-field input { width: 100%; border: 0; border-bottom: 1px solid #8a8a8a; border-radius: 0; padding: 8px 48px 8px 0; font-size: 16px; background: transparent; outline: none; color: #212121; }
.lg-field input:focus { border-bottom: 2px solid #3f51b5; margin-bottom: -1px; }
.lg-eye { position: absolute; right: 0; top: 8px; border: 0; background: none; color: #3f51b5; cursor: pointer; font-size: 13px; padding: 0; }
.lg-actions { display: flex; align-items: center; justify-content: space-between; margin-top: 8px; }
.lg-btn { background: #3f51b5; color: #fff; border: 0; border-radius: 4px; padding: 10px 16px; font-size: 14px; font-weight: 500; letter-spacing: .03em; text-transform: uppercase; cursor: pointer; }
.lg-btn:hover { background: #3949ab; } .lg-btn:disabled { opacity: .6; cursor: not-allowed; }
.lg-link { color: #3f51b5; font-size: 14px; text-decoration: none; } .lg-link:hover { text-decoration: underline; }
.lg-back { margin: 22px 0 0; }
.lg-err { background: #fdecea; color: #b71c1c; padding: 8px 12px; border-radius: 4px; font-size: 13px; margin: 0 0 18px; line-height: 1.5; }
.lg-brand { flex: 1; background: #3f51b5; display: flex; align-items: center; justify-content: center; padding: 20px; }
.lg-logo { color: #fff; font-size: 24px; font-weight: 700; text-align: center; line-height: 1.2; }
.lg-logo span { display: block; font-size: 14px; font-weight: 400; opacity: .85; margin-top: 4px; letter-spacing: .12em; text-transform: uppercase; }
@media (max-width: 600px) { .lg-card { flex-direction: column-reverse; } .lg-brand { padding: 24px; } .lg-form { padding: 28px 24px; } }
</style>
