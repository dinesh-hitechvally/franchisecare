<script setup>
import { ref, reactive, onMounted } from 'vue'
import api, { errorMessage } from '../api'
import FilterBar from '../components/FilterBar.vue'
import { useFilters } from '../composables/useFilters'
import RowMenu from '../components/RowMenu.vue'
import Modal from '../components/Modal.vue'
import { useAuth } from '../stores/auth'

// The people of your company. Everyone has full access; a new user automatically joins this company.
const auth = useAuth()
const rows = ref([])
const { f: flt, shown: visible, dirty: fDirty, clear: fClear } = useFilters(rows, { text: (u) => [u.name, u.email] })
const editing = ref(null)
const error = ref('')
const form = reactive({ name: '', email: '', password: '', role: 'EDITOR' })
const ROLES = [
  ['VIEWER', 'Viewer', 'Can look at everything but change nothing.'],
  ['EDITOR', 'Editor', 'Works with people, campaigns, templates, forms and pages. Cannot change settings, connections or users.'],
  ['ADMIN', 'Admin', 'Everything an editor can, plus settings, connections, webhooks, API keys and users.'],
  ['OWNER', 'Owner', 'Everything an admin can, and the only one who can add or change owners.'],
]
const roleName = (r) => ROLES.find((x) => x[0] === r)?.[1] || r
const roleHint = (r) => ROLES.find((x) => x[0] === r)?.[2] || ''
// an admin can give any role but owner; nobody changes their own role
const roleOptions = () => ROLES.filter(([r]) => r !== 'OWNER' || auth.user.role === 'OWNER')
const canEdit = (u) => u.role !== 'OWNER' || auth.user.role === 'OWNER'

const load = async () => { rows.value = (await api.get('/users')).data }

function open(u) {
  Object.assign(form, { name: u?.name || '', email: u?.email || '', password: '', role: u?.role || 'EDITOR' })
  editing.value = u ? u.id : 'new'
  error.value = ''
}

async function save() {
  error.value = ''
  try {
    editing.value === 'new' ? await api.post('/users', form) : await api.put(`/users/${editing.value}`, form)
    editing.value = null
    load()
  } catch (e) { error.value = errorMessage(e) }
}

async function resetTwoFactor(u) {
  if (!confirm(`Switch off two-step verification for ${u.name}? They can sign in with just their password and set it up again.`)) return
  try { await api.delete(`/users/${u.id}/two-factor`); load() } catch (e) { error.value = errorMessage(e) }
}

async function remove(u) {
  if (!confirm(`Remove ${u.name}? They lose access immediately.`)) return
  try { await api.delete(`/users/${u.id}`); load() } catch (e) { error.value = errorMessage(e) }
}

onMounted(load)
</script>

<template>
  <div class="head">
    <div>
      <h1>Users</h1>
      <small>{{ auth.company?.name }} · {{ rows.length }} user{{ rows.length === 1 ? '' : 's' }}</small>
    </div>
    <button class="btn" @click="open(null)">Add user</button>
  </div>
  <p class="intro">Everyone listed here belongs to <b>{{ auth.company?.name }}</b> and sees the same company data. A <b>role</b> says what each person may do. People you add are placed in this company automatically.</p>
  <div v-if="error && !editing" class="alert err">{{ error }}</div>

  <FilterBar :dirty="fDirty" @clear="fClear">
    <input v-model="flt.q" type="search" placeholder="Search users…" />
  </FilterBar>

  <div class="card">
    <table>
      <thead><tr><th>Name</th><th>Email (login)</th><th>Role</th><th>2-step</th><th>Added</th><th class="act">Actions</th></tr></thead>
      <tr v-for="u in visible" :key="u.id">
        <td><b>{{ u.name }}</b> <span v-if="u.id === auth.user.id" class="badge">you</span></td>
        <td>{{ u.email }}</td>
        <td><span class="badge" :class="{ sent: u.role === 'OWNER' }" :title="roleHint(u.role)">{{ roleName(u.role) }}</span></td>
        <td><span class="badge" :class="{ sent: u.two_factor }">{{ u.two_factor ? 'On' : 'Off' }}</span></td>
        <td>{{ $d(u.created_at) }}</td>
        <td class="act"><RowMenu :history="{ type: 'user', id: u.id, title: u.email }" :items="[{ label: 'Edit', run: () => open(u), show: canEdit(u) }, { label: 'Reset two-step', run: () => resetTwoFactor(u), show: u.two_factor && u.id !== auth.user.id && canEdit(u) },{ label: 'Remove', run: () => remove(u), danger: true, show: u.id !== auth.user.id && canEdit(u) }]" /></td>
      </tr>
    </table>
  </div>

  <Modal v-if="editing" :title="editing === 'new' ? 'Add user' : 'Edit user'" @close="editing = null">
    <form @submit.prevent="save">
      <div v-if="error" class="alert err">{{ error }}</div>
      <p v-if="editing === 'new'" class="intro" style="margin-top: 0">This person will join <b>{{ auth.company?.name }}</b>.</p>
      <div class="field"><label>Name</label><input v-model="form.name" required maxlength="255" /></div>
      <div class="field"><label>Email (their login)</label><input v-model="form.email" type="email" required /></div>
      <div class="field">
        <label>{{ editing === 'new' ? 'Password' : 'New password (leave blank to keep)' }}</label>
        <input v-model="form.password" type="password" minlength="8" :required="editing === 'new'" autocomplete="new-password" />
        <small>At least 8 characters. Share it with them securely.</small>
      </div>
      <div class="field">
        <label>Role</label>
        <select v-model="form.role" :disabled="editing === auth.user.id">
          <option v-for="[r, label] in roleOptions()" :key="r" :value="r">{{ label }}</option>
        </select>
        <small>{{ roleHint(form.role) }}<template v-if="editing === auth.user.id"> You cannot change your own role.</template></small>
      </div>
      <div class="row"><button class="btn">Save</button><button type="button" class="btn ghost" @click="editing = null">Cancel</button></div>
    </form>
  </Modal>
</template>

<style scoped>
.intro { color: #6b7280; margin: -4px 0 18px; }
</style>
