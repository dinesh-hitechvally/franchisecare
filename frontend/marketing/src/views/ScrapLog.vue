<script setup>
// Scrap → Scraping log: every page the crawler read (or could not), and every person it found, with what happened.
import { ref, reactive, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import api, { errorMessage } from '../api'
import FilterBar from '../components/FilterBar.vue'
import DateInput from '../components/DateInput.vue'
import Pager from '../components/Pager.vue'
import { useAuth } from '../stores/auth'

const auth = useAuth()
const rows = ref([])
const meta = ref({ current_page: 1, last_page: 1, total: 0 })
const summary = ref({ days: 30, added: 0, updated: 0, skipped: 0, failed: 0, fetched: 0, not_read: 0, searched: 0, discovered: 0, total: 0, domains: [] })
const settings = ref(null)
const domains = ref([])
const loading = ref(true)
const error = ref('')
const msg = ref('')
const f = reactive({ search: '', status: '', domain: '', from: '', to: '' })
const fDirty = computed(() => Object.values(f).some(Boolean))
const fClear = () => Object.keys(f).forEach((k) => (f[k] = ''))

const STATUS = { SEARCHED: 'Web search', DISCOVERED: 'Found a website', FETCHED: 'Page read', BLOCKED: 'Not allowed', UNREACHABLE: 'Not read', ADDED: 'Added', UPDATED: 'Updated', SKIPPED: 'Skipped', FAILED: 'Failed' }
const BADGE = { SEARCHED: 'logged', DISCOVERED: 'sent', FETCHED: 'logged', BLOCKED: 'skipped', UNREACHABLE: 'failed', ADDED: 'sent', UPDATED: 'logged', SKIPPED: 'skipped', FAILED: 'failed' } // existing badge colours
const isPage = (l) => ['FETCHED', 'BLOCKED', 'UNREACHABLE', 'SEARCHED', 'DISCOVERED'].includes(l.status)
const pageNote = (l) => ({ FETCHED: 'A page was read', SEARCHED: 'A web search', DISCOVERED: 'A website was found' })[l.status] || 'A page was not read'
const searching = computed(() => domains.value.some((d) => d.run_state !== 'IDLE'))
let timer
let pollUntil = 0

async function load(page = 1) {
  loading.value = true
  try {
    const params = { page }
    for (const k in f) if (f[k]) params[k] = f[k]
    const { data } = await api.get('/scrape/logs', { params })
    rows.value = data.data
    meta.value = data
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
}
async function loadSide() {
  try {
    ;[summary.value, domains.value] = (await Promise.all([api.get('/scrape/summary'), api.get('/scrape/domains')])).map((r) => r.data)
  } catch (e) { error.value = errorMessage(e) }
}
async function searchAll() {
  error.value = msg.value = ''
  try {
    const { data } = await api.post('/scrape/crawl')
    msg.value = data.mode === 'DISCOVERY' ? 'Looking for websites to search. Watch the log fill.' : data.queued ? 'Search started for ' + data.queued + (data.queued === 1 ? ' website.' : ' websites.') : 'Nothing to search: every website is paused or already searching, or none is listed.'
    pollUntil = Date.now() + 120000 // a discovery run has no website to show as busy, so keep watching for a while
    await loadSide()
  } catch (e) { error.value = errorMessage(e) }
}

let t
watch(f, () => { clearTimeout(t); t = setTimeout(() => load(), 300) })
onMounted(async () => {
  try { settings.value = (await api.get('/scrape/settings')).data } catch (e) { error.value = errorMessage(e) }
  await Promise.all([loadSide(), load()])
  timer = setInterval(async () => { if (searching.value || Date.now() < pollUntil) { await loadSide(); load(meta.value.current_page || 1) } }, 4000) // a running search fills the log as it goes
})
onBeforeUnmount(() => { clearInterval(timer); clearTimeout(t) })
</script>

<template>
  <div class="head">
    <div><h1>Scraping log <small>({{ meta.total }})</small></h1></div>
    <div v-if="auth.isAdmin" class="actions">
      <button class="btn" :disabled="searching || !settings?.enabled" @click="searchAll">{{ searching ? 'Searching…' : 'Search now' }}</button>
      <router-link to="/scrap/settings" class="btn ghost">Scrap settings</router-link>
    </div>
  </div>
  <p class="intro">Every page the crawler tried to read, and every person it found, with what happened. New people are added to <b>People</b> as <b>not subscribed</b>, because they have not agreed to marketing.</p>
  <div v-if="msg" class="alert ok">{{ msg }}</div>
  <div v-if="error" class="alert err">{{ error }}</div>
  <div v-if="settings && !settings.enabled" class="alert err">Scraping is <b>switched off</b>: nothing is searched and nobody is added. <router-link v-if="auth.isAdmin" to="/scrap/settings">Switch it on</router-link></div>
  <div v-else-if="auth.isAdmin && !domains.length && !summary.total" class="alert ok">No website is listed, so the app finds its own. <router-link to="/scrap/settings">Set the words to search the web for</router-link>, or list the websites to search.</div>

  <div class="stats">
    <div class="stat"><b>{{ summary.fetched }}</b><span>Pages read</span></div>
    <div class="stat" :class="{ warn: summary.not_read }" title="Blocked by robots.txt or the blocked list, or could not be read"><b>{{ summary.not_read }}</b><span>Pages not read</span></div>
    <div class="stat" v-if="summary.discovered"><b>{{ summary.discovered }}</b><span>Websites found</span></div>
    <div class="stat"><b>{{ summary.added }}</b><span>People added</span></div>
    <div class="stat"><b>{{ summary.updated }}</b><span>Updated</span></div>
    <div class="stat"><b>{{ summary.skipped }}</b><span>Skipped</span></div>
    <div class="stat" :class="{ bad: summary.failed }"><b>{{ summary.failed }}</b><span>Failed</span></div>
    <small class="plain">last {{ summary.days }} days</small>
  </div>

  <FilterBar :dirty="fDirty" @clear="fClear">
    <select v-model="f.status" style="width: 160px"><option value="">Every result</option><option v-for="(l, k) in STATUS" :key="k" :value="k">{{ l }}</option></select>
    <select v-if="summary.domains.length" v-model="f.domain" style="width: 190px"><option value="">Every website</option><option v-for="d in summary.domains" :key="d" :value="d">{{ d }}</option></select>
    <input v-model="f.search" type="search" placeholder="Search email, name, phone or page…" style="max-width: 260px" />
    <label class="check" style="margin: 0">From <DateInput v-model="f.from" /></label>
    <label class="check" style="margin: 0">To <DateInput v-model="f.to" /></label>
  </FilterBar>

  <div class="card">
    <p v-if="loading && !rows.length" class="empty">Loading…</p>
    <p v-else-if="!rows.length" class="empty">{{ fDirty ? 'Nothing matches.' : 'Nothing yet. When a search runs, every page and every person found appears here.' }}</p>
    <table v-else>
      <thead><tr><th>When</th><th>Person or website</th><th>Found on</th><th>Result</th></tr></thead>
      <tr v-for="l in rows" :key="l.id" :class="{ page: isPage(l) }">
        <td class="nw">{{ $dt(l.created_at) }}</td>
        <td>
          <template v-if="isPage(l)"><b>{{ l.domain || l.scraper || '—' }}</b><br /><small class="plain">{{ pageNote(l) }}</small></template>
          <template v-else>
            <router-link v-if="l.person_id && l.email" :to="{ path: '/people', query: { search: l.email } }"><b>{{ l.name || l.email }}</b></router-link>
            <b v-else>{{ l.name || l.email || l.phone || '—' }}</b>
            <br /><small>{{ [l.name ? l.email : null, l.phone].filter(Boolean).join(' · ') }}</small>
          </template>
        </td>
        <td class="url"><a v-if="l.source_url" :href="l.source_url" target="_blank" rel="noopener noreferrer">{{ l.source_url }}</a><span v-else>—</span></td>
        <td><span class="badge" :class="BADGE[l.status]">{{ STATUS[l.status] || l.status }}</span><br /><small v-if="l.message">{{ l.message }}</small></td>
      </tr>
    </table>
    <Pager :meta="meta" @page="load" />
  </div>
</template>

<style scoped>
.actions { display: flex; gap: 8px; }
.stats { display: flex; flex-wrap: wrap; gap: 12px; align-items: center; margin: 14px 0; }
.stat { background: #fff; border-radius: 6px; box-shadow: 0 2px 6px rgba(0, 0, 0, .1); padding: 10px 20px; min-width: 110px; }
.stat b { display: block; font-size: 22px; }
.stat span { color: #6b7280; font-size: 13px; }
.stat.bad b { color: #b71c1c; }
.stat.warn b { color: #b26a00; }
tr.page td { background: #fafbff; }
.nw { white-space: nowrap; }
.url { max-width: 280px; overflow-wrap: anywhere; font-size: 13px; }
.plain { color: #6b7280; }
</style>
