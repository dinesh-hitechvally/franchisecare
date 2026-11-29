<script setup>
import { reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuth } from '../stores/auth'
import api, { errorMessage } from '../api'

const auth = useAuth()
const router = useRouter()
const mode = ref('login')
const error = ref('')
const busy = ref(false)
const showPass = ref(false)
const form = reactive({ company_name: '', name: '', email: '', password: '', password_confirmation: '' })

// The second step: after a correct password, someone with two-step verification proves it with a code.
const second = ref(null) // { challenge, methods: [{ type, label, hint }] } while a code is needed
const way = ref('')      // TOTP | EMAIL | SMS | RECOVERY
const code = ref('')
const sentTo = ref([]) // the ways a code has been sent to (the server may already have sent one when the password was accepted)
const remember = ref(true) // trust this browser for the time the person chose
const notice = ref('')
const chosen = () => second.value?.methods.find((m) => m.type === way.value)
const needsSend = () => ['EMAIL', 'SMS'].includes(way.value)
const isSent = () => sentTo.value.includes(way.value)

function chooseWay(type) {
  way.value = type
  code.value = ''
  error.value = notice.value = ''
  if (isSent()) notice.value = 'We sent a code to ' + chosen()?.hint + '.'
}

function backToPassword() {
  second.value = null
  form.password = ''
  error.value = notice.value = ''
}

async function submit() {
  busy.value = true
  error.value = ''
  try {
    if (mode.value === 'login') {
      second.value = await auth.login(form)
      if (second.value) {
        sentTo.value = second.value.sent || []
        chooseWay(second.value.preferred || second.value.methods[0].type)
        return
      }
    } else {
      await auth.register(form)
    }
    router.push('/dashboard')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

async function sendCode() {
  busy.value = true
  error.value = notice.value = ''
  try {
    const { data } = await api.post('/two-factor/challenge/send', { challenge: second.value.challenge, method: way.value })
    if (!isSent()) sentTo.value = [...sentTo.value, way.value]
    notice.value = 'We sent a code to ' + data.hint + '.'
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function verify() {
  busy.value = true
  error.value = ''
  try {
    await auth.verifyTwoFactor({ challenge: second.value.challenge, method: way.value, code: code.value.trim(), remember: remember.value && second.value.trust_days > 0 }, form.email)
    router.push('/dashboard')
  } catch (e) {
    error.value = errorMessage(e)
    if (e.response?.data?.errors?.challenge) backToPassword() // too many wrong codes or too long: start again
  } finally { busy.value = false }
}
</script>

<template>
  <div class="lg-page">
    <div class="lg-card">
      <form v-if="second" class="lg-form" @submit.prevent="verify">
        <h1>Two-step verification</h1>
        <div v-if="error" class="lg-err">{{ error }}</div>
        <p v-if="notice" class="lg-note">{{ notice }}</p>

        <p v-if="way === 'TOTP'" class="lg-note">Open your authenticator app and enter the 6-digit code for this account.</p>
        <p v-else-if="way === 'RECOVERY'" class="lg-note">Enter one of the recovery codes you saved. Each works once.</p>
        <p v-else-if="!isSent()" class="lg-note">We will send a code to {{ chosen()?.hint }}.</p>

        <div v-if="needsSend() && !isSent()" class="lg-actions"><button type="button" class="lg-btn" :disabled="busy" @click="sendCode">Send code</button></div>
        <template v-else>
          <div class="lg-field"><input v-model="code" :placeholder="way === 'RECOVERY' ? 'xxxxx-xxxxx' : '6-digit code'" :inputmode="way === 'RECOVERY' ? 'text' : 'numeric'" autocomplete="one-time-code" autofocus required /></div>
          <label v-if="second.trust_days > 0" class="lg-trust"><input v-model="remember" type="checkbox" /> Don't ask again on this browser for {{ second.trust_days === 1 ? 'a day' : second.trust_days + ' days' }}</label>
          <div class="lg-actions"><button class="lg-btn" :disabled="busy">Verify</button><a v-if="needsSend()" href="#" class="lg-link" @click.prevent="sendCode">Send again</a></div>
        </template>

        <p class="lg-other">
          <template v-for="m in second.methods" :key="m.type"><a v-if="m.type !== way" href="#" class="lg-link" @click.prevent="chooseWay(m.type)">Use {{ m.label.toLowerCase() }}</a><br v-if="m.type !== way" /></template>
          <a v-if="way !== 'RECOVERY'" href="#" class="lg-link" @click.prevent="chooseWay('RECOVERY')">Use a recovery code</a><br />
          <a href="#" class="lg-link" @click.prevent="backToPassword">Back to sign in</a>
        </p>
      </form>

      <form v-else class="lg-form" @submit.prevent="submit">
        <h1>{{ mode === 'login' ? 'Login to Marketing' : 'Create your account' }}</h1>
        <div v-if="error" class="lg-err">{{ error }}</div>

        <template v-if="mode === 'register'">
          <div class="lg-field"><input v-model="form.company_name" placeholder="Company name" required /></div>
          <div class="lg-field"><input v-model="form.name" placeholder="Your name" required /></div>
        </template>

        <div class="lg-field"><input v-model="form.email" type="email" placeholder="Email" autocomplete="username" required /></div>
        <div class="lg-field">
          <input v-model="form.password" :type="showPass ? 'text' : 'password'" placeholder="Password" minlength="8" autocomplete="current-password" required />
          <button type="button" class="lg-eye" :aria-label="showPass ? 'Hide password' : 'Show password'" @click="showPass = !showPass">
            <svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor"><path v-if="!showPass" d="M12 4.5C7 4.5 2.73 7.61 1 12c1.73 4.39 6 7.5 11 7.5s9.27-3.11 11-7.5c-1.73-4.39-6-7.5-11-7.5zM12 17a5 5 0 110-10 5 5 0 010 10zm0-8a3 3 0 100 6 3 3 0 000-6z" /><path v-else d="M12 7a5 5 0 015 5c0 .65-.13 1.26-.36 1.83l2.92 2.92A11.8 11.8 0 0023 12c-1.73-4.39-6-7.5-11-7.5-1.4 0-2.74.25-3.98.7l2.16 2.16C10.74 7.13 11.35 7 12 7zM2 4.27l2.28 2.28.46.46A11.8 11.8 0 001 12c1.73 4.39 6 7.5 11 7.5 1.55 0 3.03-.3 4.38-.84l.42.42L19.73 22 21 20.73 3.27 3 2 4.27zM7.53 9.8l1.55 1.55a3 3 0 003.57 3.57l1.55 1.55A5 5 0 017.53 9.8z" /></svg>
          </button>
        </div>
        <div v-if="mode === 'register'" class="lg-field"><input v-model="form.password_confirmation" type="password" placeholder="Confirm password" required /></div>
        <p v-if="mode === 'login'" class="lg-forgot"><router-link to="/forgot-password" class="lg-link">Forgot your password?</router-link></p>

        <div class="lg-actions">
          <button class="lg-btn" :disabled="busy">{{ mode === 'login' ? 'Sign in' : 'Sign up' }}</button>
          <a href="#" class="lg-link" @click.prevent="mode = mode === 'login' ? 'register' : 'login'; error = ''">
            {{ mode === 'login' ? 'Create account' : 'Have an account?' }}
          </a>
        </div>
      </form>

      <div class="lg-brand">
        <div class="lg-logo">FranchiseCare<span>Marketing</span></div>
      </div>
    </div>

    <p class="lg-foot">Email &amp; SMS marketing for your company</p>
  </div>
</template>

<style scoped>
.lg-page { min-height: 100vh; background: #f3f4f6; display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 16px; font-family: Roboto, Inter, system-ui, sans-serif; }
.lg-card { display: flex; width: 100%; max-width: 680px; min-height: 338px; background: #fff; border-radius: 10px; overflow: hidden; box-shadow: 0 2px 6px rgba(0, 0, 0, .18); }
.lg-form { flex: 0 0 60%; padding: 34px 35px 24px; }
.lg-form h1 { font-size: 24px; font-weight: 400; margin: 0 0 44px; color: #212121; }
.lg-field { position: relative; margin-bottom: 26px; }
.lg-field input { width: 100%; border: 0; border-bottom: 1px solid #8a8a8a; border-radius: 0; padding: 8px 32px 8px 0; font-size: 16px; background: transparent; outline: none; color: #212121; }
.lg-field input::placeholder { color: #6b6b6b; }
.lg-field input:focus { border-bottom: 2px solid #3f51b5; margin-bottom: -1px; outline: none; }
.lg-eye { position: absolute; right: 0; top: 6px; border: 0; background: none; color: #6b6b6b; cursor: pointer; padding: 0; display: flex; }
.lg-actions { display: flex; align-items: center; justify-content: space-between; margin-top: 8px; }
.lg-btn { background: #3f51b5; color: #fff; border: 0; border-radius: 4px; padding: 10px 16px; font-size: 14px; font-weight: 500; letter-spacing: .03em; text-transform: uppercase; cursor: pointer; box-shadow: 0 2px 4px rgba(0, 0, 0, .2); }
.lg-btn:hover { background: #3949ab; } .lg-btn:disabled { opacity: .6; cursor: not-allowed; }
.lg-link { color: #3f51b5; font-size: 14px; text-decoration: none; } .lg-link:hover { text-decoration: underline; }
.lg-err { background: #fdecea; color: #b71c1c; padding: 8px 12px; border-radius: 4px; font-size: 13px; margin: -24px 0 18px; }
.lg-brand { flex: 1; background: #3f51b5; display: flex; align-items: center; justify-content: center; padding: 20px; }
.lg-logo { color: #fff; font-size: 24px; font-weight: 700; text-align: center; line-height: 1.2; }
.lg-logo span { display: block; font-size: 14px; font-weight: 400; opacity: .85; margin-top: 4px; letter-spacing: .12em; text-transform: uppercase; }
.lg-forgot { margin: -14px 0 14px; }
.lg-note { color: #4b5563; font-size: 13px; margin: -24px 0 16px; line-height: 1.4; }
.lg-trust { display: flex; align-items: center; gap: 8px; font-size: 13px; color: #4b5563; margin: -6px 0 16px; }
.lg-other { margin: 18px 0 0; font-size: 13px; line-height: 1.9; }
.lg-foot { margin-top: 28px; font-size: 13px; color: #6b6b6b; }
@media (max-width: 600px) { .lg-card { flex-direction: column-reverse; } .lg-brand { padding: 24px; } .lg-form { padding: 28px 24px; } }
</style>
