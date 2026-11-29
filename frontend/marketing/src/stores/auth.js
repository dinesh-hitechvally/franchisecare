import { defineStore } from 'pinia'
import api from '../api'

// A browser that entered a two-step code keeps a token per email, and sends it with the next sign-in so the code is not asked for again until the person's chosen time has passed.
const TRUSTED = 'trusted_devices'
const trustedToken = (email) => { try { return JSON.parse(localStorage.getItem(TRUSTED) || '{}')[String(email).toLowerCase()] || null } catch { return null } }
const keepTrustedToken = (email, token) => { try { localStorage.setItem(TRUSTED, JSON.stringify({ ...JSON.parse(localStorage.getItem(TRUSTED) || '{}'), [String(email).toLowerCase()]: token })) } catch { /* private mode: asked every time */ } }

export const useAuth = defineStore('auth', {
  state: () => ({ user: null, company: null, token: localStorage.getItem('token') }),
  getters: {
    // viewer < editor < admin < owner: what this person may do (the server enforces it too; this only hides what they cannot use)
    isAdmin: (s) => ['ADMIN', 'OWNER'].includes(s.user?.role),
    canWrite: (s) => ['EDITOR', 'ADMIN', 'OWNER'].includes(s.user?.role),
  },
  actions: {
    set(data) {
      if (data.token) {
        this.token = data.token
        localStorage.setItem('token', data.token)
      }
      this.user = data.user
      this.company = data.company
    },
    // Returns the second-step details ({ challenge, methods }) when a code is still needed; otherwise signs in and returns null.
    async login(form) {
      const { data } = await api.post('/login', { ...form, device: trustedToken(form.email) })
      if (data.two_factor) return data
      this.set(data)
      return null
    },
    async verifyTwoFactor(body, email) {
      const { data } = await api.post('/two-factor/challenge/verify', body)
      if (data.device_token) keepTrustedToken(email, data.device_token)
      this.set(data)
    },
    async register(form) {
      this.set((await api.post('/register', form)).data)
    },
    async fetchMe() {
      this.set((await api.get('/me')).data)
    },
    async logout() {
      try { await api.post('/logout') } catch (e) { /* token may already be invalid */ }
      localStorage.removeItem('token')
      this.$reset()
      this.token = null
    },
  },
})
