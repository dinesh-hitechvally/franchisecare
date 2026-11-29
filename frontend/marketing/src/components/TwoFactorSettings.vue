<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import QRCode from 'qrcode'
import api, { errorMessage } from '../api'
import { useAuth } from '../stores/auth'

// Two-step verification: after the password, a code from an authenticator app, an email or a text message. Any one of the set-up ways signs the person in.
const auth = useAuth()
const status = ref(null)
const error = ref('')
const msg = ref('')
const busy = ref(false)
const step = reactive({ type: null, secret: '', qr: '', phone: '', sentTo: false, code: '' }) // the way being set up
const codes = ref(null)      // recovery codes, shown once
const asking = ref(null)     // 'remove:TOTP' | 'codes' while the password is being asked
const password = ref('')

const WAYS = {
  TOTP: { title: 'Authenticator app', text: 'Google Authenticator, Microsoft Authenticator, Authy, 1Password, Bitwarden and others. Works without a signal.' },
  EMAIL: { title: 'Email code', text: 'A code sent to your sign-in email each time you sign in.' },
  SMS: { title: 'Text message (SMS)', text: 'A code sent to your mobile phone each time you sign in.' },
}
// Two groups that do not mix: an authenticator app on its own, or email and text message (either, or both).
const usesApp = computed(() => !!status.value?.methods.some((m) => m.type === 'TOTP'))
const usesSent = computed(() => !!status.value?.methods.some((m) => m.type !== 'TOTP'))
const GROUPS = [
  { key: 'APP', title: 'Authenticator app', note: 'An app on your phone makes the code, even with no signal.', types: ['TOTP'] },
  { key: 'SENT', title: 'Codes sent to you', note: 'Email and text message. Choose one, or both.', types: ['EMAIL', 'SMS'] },
]
const groupOf = (t) => GROUPS.find((g) => g.types.includes(t)).key
const groupBlocked = (g) => (g.key === 'APP' ? usesSent.value : usesApp.value) // the other group is already in use
const have = (t) => !!status.value?.methods.some((m) => m.type === t)
const canPick = (g, t) => !groupBlocked(g) && !!status.value?.available?.[t] && !have(t)
const addable = computed(() => GROUPS.some((g) => g.types.some((t) => canPick(g, t))))
const pick = ref([])   // the ways ticked
const queue = ref([])  // ticked ways still to set up, one after another
// Ticking a way in one group unticks everything in the other group.
function toggle(t) {
  pick.value = pick.value.includes(t) ? pick.value.filter((x) => x !== t) : [...pick.value.filter((x) => groupOf(x) === groupOf(t)), t]
}
function setUpPicked() {
  queue.value = [...pick.value]
  pick.value = []
  begin(queue.value.shift())
}

async function load() {
  try { status.value = (await api.get('/two-factor')).data } catch (e) { error.value = errorMessage(e) }
}
function reset() {
  Object.assign(step, { type: null, secret: '', qr: '', phone: '', sentTo: false, code: '' })
}
function cancel() { reset(); queue.value = []; error.value = '' }

async function begin(type, keep = false) {
  error.value = ''
  if (!keep) { msg.value = ''; codes.value = null } // moving on to the next picked way keeps the recovery codes on screen
  asking.value = null
  reset()
  step.type = type
  if (type === 'SMS') { step.phone = auth.user?.phone || ''; return } // the number is asked for first
  busy.value = true
  try {
    const { data } = await api.post(`/two-factor/${type.toLowerCase()}/start`)
    if (type === 'TOTP') {
      step.secret = data.secret
      step.qr = await QRCode.toDataURL(data.uri, { width: 200, margin: 1 })
    } else step.sentTo = true
  } catch (e) { error.value = errorMessage(e); reset() } finally { busy.value = false }
}

async function sendToPhone() {
  error.value = ''
  busy.value = true
  try { await api.post('/two-factor/sms/start', { phone: step.phone.trim() }); step.sentTo = true } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function confirm() {
  error.value = ''
  busy.value = true
  try {
    const { data } = await api.post(`/two-factor/${step.type.toLowerCase()}/confirm`, { code: step.code.trim(), frequency: !status.value.enabled && freq.value !== 'OFF' ? freq.value : undefined })
    status.value = data
    syncForms()
    codes.value = data.recovery_codes
    auth.user = { ...auth.user, two_factor: true }
    msg.value = WAYS[step.type].title + ' is on.'
    reset()
    if (queue.value.length) await begin(queue.value.shift(), true)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

async function withPassword() {
  error.value = ''
  busy.value = true
  try {
    if (asking.value === 'codes') {
      const { data } = await api.post('/two-factor/recovery-codes', { password: password.value })
      status.value = data
      codes.value = data.recovery_codes
    } else {
      const type = asking.value.split(':')[1]
      const { data } = await api.request({ method: 'delete', url: `/two-factor/${type.toLowerCase()}`, data: { password: password.value } })
      status.value = data
      auth.user = { ...auth.user, two_factor: data.enabled }
      msg.value = `${WAYS[type].title} was removed.`
    }
    asking.value = null
    password.value = ''
    syncForms()
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

const copyCodes = async () => { try { await navigator.clipboard.writeText(codes.value.join('\n')); msg.value = 'Recovery codes copied.' } catch { error.value = 'Could not copy. Select the codes and copy them.' } }
function downloadCodes() {
  const a = document.createElement('a')
  a.href = URL.createObjectURL(new Blob([`Recovery codes for ${auth.user?.email}\nEach works once.\n\n${codes.value.join('\n')}\n`], { type: 'text/plain' }))
  a.download = 'recovery-codes.txt'
  a.click()
  URL.revokeObjectURL(a.href)
}

// How often a code is asked for, and the browsers that are currently trusted. Asking less often needs the password.
const freq = reactive({ value: '', password: '', busy: false })
const freqNow = computed(() => (status.value?.enabled ? status.value.frequency : 'OFF')) // OFF: two-step verification is not on
const freqChanged = computed(() => status.value?.enabled && freq.value !== status.value.frequency) // only for something already on: its timing, or turning it off
const freqLabel = computed(() => status.value?.frequencies.find((f) => f.value === status.value.frequency)?.label)
async function saveFrequency() {
  error.value = msg.value = ''
  freq.busy = true
  try {
    if (freq.value === 'OFF') { // "Never" turns two-step verification off altogether
      status.value = (await api.request({ method: 'delete', url: '/two-factor', data: { password: freq.password } })).data
      auth.user = { ...auth.user, two_factor: false }
      msg.value = 'Two-step verification is off. Sign-in now needs only your password.'
    } else {
      status.value = (await api.put('/two-factor/settings', { frequency: freq.value, password: freq.password })).data
      msg.value = 'Saved. ' + freqLabel.value + '.'
    }
    freq.password = ''
    syncForms()
  } catch (e) { error.value = errorMessage(e) } finally { freq.busy = false }
}
async function forgetDevices(id = null) {
  error.value = msg.value = ''
  try { status.value = (await api.delete('/two-factor/devices' + (id ? '/' + id : ''))).data } catch (e) { error.value = errorMessage(e) }
}

// Which way is shown first at sign-in, and where the code is sent.
const pref = reactive({ preferred: '', delivery: 'PREFERRED', busy: false })
const prefChanged = computed(() => status.value && (pref.preferred !== status.value.preferred || pref.delivery !== status.value.delivery))
const sentCount = computed(() => status.value?.methods.filter((m) => m.type !== 'TOTP').length || 0)
async function savePreferences() {
  error.value = msg.value = ''
  pref.busy = true
  try {
    status.value = (await api.put('/two-factor/preferences', { preferred: pref.preferred, delivery: pref.delivery })).data
    msg.value = 'Saved.'
  } catch (e) { error.value = errorMessage(e) } finally { pref.busy = false }
}
function syncForms() {
  freq.value = freqNow.value
  pref.preferred = status.value?.preferred || status.value?.methods[0]?.type || ''
  pref.delivery = status.value?.delivery || 'PREFERRED'
}

onMounted(async () => { await load(); syncForms() })
</script>

<template>
  <div class="card tf">
    <div v-if="msg" class="alert ok">{{ msg }}</div>
    <div v-if="error" class="alert err">{{ error }}</div>

    <template v-if="status">
      <p class="state"><span class="badge" :class="{ sent: status.enabled }">{{ status.enabled ? 'On' : 'Off' }}</span></p>

      <!-- how often a code is asked for -->
      <div class="when first">
        <h3>When to ask for a code</h3>
        <p v-if="!status.enabled" class="plain">Two-step verification is off. Choose how often a code should be asked for to start setting it up.</p>
        <form @submit.prevent="saveFrequency">
          <label v-for="f in status.frequencies" :key="f.value" class="opt"><input v-model="freq.value" type="radio" name="freq" :value="f.value" /> {{ f.label }}</label>
          <label class="opt"><input v-model="freq.value" type="radio" name="freq" value="OFF" /> Never: turn off two-step verification</label>
          <small v-if="freq.value === 'OFF' && status.enabled" class="plain"><b>This removes every way, your recovery codes and the trusted browsers.</b> Sign-in will need only your password.</small>
          <small class="plain">With a choice other than every time, the sign-in page offers to trust that browser. A code is asked for again once the time has passed, after a password change, or when you remove the browser below.</small>
          <div v-if="freqChanged" class="inline"><input v-model="freq.password" type="password" placeholder="Your password" autocomplete="current-password" required /><button class="btn sm" :disabled="freq.busy">{{ freq.value === 'OFF' ? 'Turn off' : 'Save' }}</button><button type="button" class="btn ghost sm" @click="freq.value = freqNow; freq.password = ''">Cancel</button></div>
        </form>

        <template v-if="status.devices.length">
          <h3>Browsers that skip the code</h3>
          <ul class="ways">
            <li v-for="d in status.devices" :key="d.id">
              <div><b>{{ d.name }}</b> <small class="plain">code entered {{ $dt(d.verified_at) }} · asked again {{ $dt(d.expires_at) }}<template v-if="d.last_used_at"> · last used {{ $dt(d.last_used_at) }}</template></small></div>
              <button type="button" class="btn ghost sm" @click="forgetDevices(d.id)">Remove</button>
            </li>
          </ul>
          <button v-if="status.devices.length > 1" type="button" class="btn ghost sm" @click="forgetDevices()">Remove all</button>
        </template>
      </div>

      <h3 v-if="status.methods.length">Your ways to verify</h3>
      <ul v-if="status.methods.length" class="ways">
        <li v-for="m in status.methods" :key="m.type">
          <div><b>{{ WAYS[m.type].title }}</b> <small v-if="m.hint">{{ m.hint }}</small><small v-if="m.last_used_at" class="plain"> · last used {{ $dt(m.last_used_at) }}</small></div>
          <button type="button" class="btn ghost sm" @click="asking = 'remove:' + m.type; password = ''; error = msg = ''">Remove</button>
        </li>
      </ul>

      <form v-if="asking" class="ask" @submit.prevent="withPassword">
        <label>Enter your password to {{ asking === 'codes' ? 'make new recovery codes' : 'remove this way' }}</label>
        <div class="inline"><input v-model="password" type="password" autocomplete="current-password" required /><button class="btn sm" :disabled="busy">Confirm</button><button type="button" class="btn ghost sm" @click="asking = null">Cancel</button></div>
      </form>

      <div v-if="!step.type && freq.value !== 'OFF' && (addable || !status.enabled)" class="add">
        <h3>{{ !status.enabled ? 'Choose a way' : 'Add another way' }}</h3>
        <p class="plain">Pick from one group: an authenticator app, or codes sent to you. Choosing one group clears the other.</p>
        <div class="groups">
          <fieldset v-for="g in GROUPS" :key="g.key" class="group" :class="{ on: pick.some((t) => groupOf(t) === g.key), blocked: groupBlocked(g) }" :disabled="groupBlocked(g)">
            <legend>{{ g.title }}</legend>
            <small class="plain">{{ g.note }}</small>
            <label v-for="t in g.types" :key="t" class="way" :class="{ off: !canPick(g, t) }">
              <input type="checkbox" :checked="pick.includes(t)" :disabled="!canPick(g, t)" @change="toggle(t)" />
              <span><b>{{ WAYS[t].title }}</b> <span v-if="have(t)" class="badge sent">Set up</span><span v-else-if="!status.available[t]" class="badge">Not available</span><small>{{ WAYS[t].text }}</small></span>
            </label>
            <small v-if="groupBlocked(g)" class="plain">{{ g.key === 'APP' ? 'You use email or text message codes. Remove those first to use an authenticator app.' : 'You use an authenticator app. Remove it first to use email or text message codes.' }}</small>
          </fieldset>
        </div>
        <div class="inline"><button type="button" class="btn sm" :disabled="!pick.length" @click="setUpPicked">{{ pick.length > 1 ? 'Set up ' + pick.length + ' ways' : 'Set up' }}</button><button v-if="pick.length" type="button" class="btn ghost sm" @click="pick = []">Clear</button></div>
      </div>
      <p v-else-if="!step.type && freq.value !== 'OFF' && status.enabled && usesApp" class="plain">You use an authenticator app. To use email or text message codes instead, remove it first.</p>

      <!-- setting one up -->
      <div v-if="step.type" class="setup">
        <h3>Set up: {{ WAYS[step.type].title }}</h3>
        <p v-if="queue.length" class="plain">Next: {{ queue.map((t) => WAYS[t].title).join(', ') }}</p>
        <template v-if="step.type === 'TOTP'">
          <ol>
            <li>Open your authenticator app and add an account by scanning this code.</li>
            <li>Or choose “enter a setup key” and type it: <code class="key">{{ step.secret }}</code></li>
            <li>Enter the 6-digit code the app shows.</li>
          </ol>
          <img v-if="step.qr" :src="step.qr" alt="QR code for your authenticator app" width="200" height="200" />
        </template>
        <template v-else-if="step.type === 'SMS' && !step.sentTo">
          <div class="field"><label>Mobile number, with country code</label><input v-model="step.phone" placeholder="+61412345678" inputmode="tel" autocomplete="tel" /></div>
          <div class="inline"><button type="button" class="btn sm" :disabled="busy || !step.phone.trim()" @click="sendToPhone">Send code</button><button type="button" class="btn ghost sm" @click="cancel">Cancel</button></div>
        </template>
        <p v-else-if="step.sentTo">We sent a code {{ step.type === 'EMAIL' ? 'to ' + auth.user?.email : 'to ' + step.phone }}. It works for 10 minutes.</p>

        <form v-if="step.type === 'TOTP' || step.sentTo" class="inline" @submit.prevent="confirm">
          <input v-model="step.code" placeholder="6-digit code" inputmode="numeric" autocomplete="one-time-code" required />
          <button class="btn sm" :disabled="busy">Turn on</button>
          <button type="button" class="btn ghost sm" @click="cancel">Cancel</button>
        </form>
      </div>

      <!-- recovery codes -->
      <div v-if="codes" class="codes">
        <h3>Your recovery codes</h3>
        <p>Save these somewhere safe, like a password manager. Each works once if you lose your phone. <b>They are shown only now.</b></p>
        <ul><li v-for="c in codes" :key="c"><code>{{ c }}</code></li></ul>
        <div class="inline"><button type="button" class="btn ghost sm" @click="copyCodes">Copy</button><button type="button" class="btn ghost sm" @click="downloadCodes">Download</button><button type="button" class="btn sm" @click="codes = null">I saved them</button></div>
      </div>
      <p v-else-if="status.enabled" class="plain">
        Recovery codes left: <b>{{ status.recovery_codes_left }}</b>
        <a href="#" class="lnk" @click.prevent="asking = 'codes'; password = ''; error = msg = ''">Make new codes</a>
      </p>

      <!-- where the code goes -->
      <div v-if="sentCount > 1" class="when">
        <h3>Where to send the code</h3>
        <form @submit.prevent="savePreferences">
          <div v-if="sentCount > 1" class="field"><label>Preferred way <small class="plain">shown first when you sign in</small></label>
            <select v-model="pref.preferred"><option v-for="m in status.methods" :key="m.type" :value="m.type">{{ WAYS[m.type].title }}<template v-if="m.hint"> ({{ m.hint }})</template></option></select></div>
          <template v-if="sentCount > 1">
            <label v-for="d in status.deliveries" :key="d.value" class="opt"><input v-model="pref.delivery" type="radio" name="delivery" :value="d.value" /> {{ d.label }}</label>
            <small class="plain">The code is sent the moment your password is accepted. You can always choose the other way on the sign-in screen.</small>
          </template>
          <div v-if="prefChanged" class="inline"><button class="btn sm" :disabled="pref.busy">Save</button><button type="button" class="btn ghost sm" @click="syncForms">Cancel</button></div>
        </form>
      </div>

    </template>
  </div>
</template>

<style scoped>
h3 { font-size: 14px; margin: 18px 0 8px; }
.state { margin: 4px 0 10px; }
.ways { list-style: none; margin: 0 0 12px; padding: 0; }
.ways li { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 10px 0; border-top: 1px solid #e5e7eb; }
.ask { background: #f9fafb; border-radius: 6px; padding: 12px; margin: 10px 0; }
.ask label { display: block; font-size: 13px; margin-bottom: 6px; }
.inline { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 8px; }
.inline input { max-width: 220px; }
.groups { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 12px; margin: 8px 0 10px; }
.group { border: 1px solid #d1d5db; border-radius: 8px; padding: 10px 14px 12px; margin: 0; min-width: 0; }
.group.on { border-color: #3f51b5; background: #f5f7ff; }
.group.blocked { background: #f9fafb; color: #9ca3af; }
.group legend { font-weight: 600; font-size: 14px; padding: 0 6px; }
.way { display: flex; align-items: flex-start; gap: 10px; padding: 8px 0; cursor: pointer; text-align: left; }
.way.off { cursor: default; opacity: .65; }
.way input { width: auto; flex: none; margin: 3px 0 0; }
.way small { display: block; color: #6b7280; font-size: 12px; line-height: 1.4; }
.setup { border: 1px solid #e5e7eb; border-radius: 8px; padding: 4px 16px 14px; margin-top: 12px; }
.setup ol { padding-left: 20px; line-height: 1.7; margin: 0 0 10px; }
.key { background: #f3f4f6; padding: 2px 6px; border-radius: 4px; letter-spacing: 1px; word-break: break-all; }
.codes { background: #fffbeb; border: 1px solid #fcd34d; border-radius: 8px; padding: 4px 16px 14px; margin-top: 12px; }
.codes ul { list-style: none; display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 6px; padding: 0; margin: 8px 0; }
.codes code { font-size: 14px; }
.lnk { margin-left: 10px; }
.when select { max-width: 360px; }
.when { border-top: 1px solid #e5e7eb; margin-top: 18px; }
.when.first { border-top: 0; margin-top: 4px; }
.opt { display: flex; align-items: center; justify-content: flex-start; gap: 8px; padding: 4px 0; font-size: 14px; text-align: left; cursor: pointer; }
.opt input { width: auto; flex: none; margin: 0; }
.when form small { display: block; margin: 6px 0; line-height: 1.4; }
.plain { color: #6b7280; font-size: 13px; }
</style>
