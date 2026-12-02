<script setup>
// Scrap → Scrap settings: which websites are searched for contact details, and how the people found are treated (admins).
import { ref, reactive, computed, onMounted, onBeforeUnmount } from 'vue'
import api, { errorMessage } from '../api'
import MultiSelect from '../components/MultiSelect.vue'
import Pager from '../components/Pager.vue'

const loaded = ref(false)
const saving = ref(false)
const msg = ref('')
const error = ref('')
const tags = ref([])
const lists = ref([])
const f = reactive({
  enabled: true, tag_ids: [], list_ids: [], update_existing: true, run_workflows: false, accept: 'EMAIL',
  crawl_every: 'OFF', max_pages: 8, skip_role_emails: false, own_domain_only: false,
  blocked_domains: '', allowed_domains: '', blocked_sites: '',
  search_keywords: '', follow_links: true, discovery_per_run: 50,
})
const key = reactive({ value: '', isSet: false, remove: false }) // the search key is write-only: only "set" is ever shown
const saved = ref('')

const ACCEPT = [
  { value: 'EMAIL', label: 'An email address', note: 'A phone number is kept too when it comes with one.' },
  { value: 'PHONE', label: 'A phone number', note: 'An email address is kept too when it comes with one.' },
  { value: 'EITHER', label: 'An email address or a phone number', note: 'One of them is enough.' },
  { value: 'BOTH', label: 'Both an email address and a phone number', note: 'Anyone missing either is not added.' },
]
const EVERY = [['OFF', 'Only when I press Search now'], ['DAILY', 'Every day'], ['WEEKLY', 'Every week'], ['MONTHLY', 'Every month']]

const tagOptions = computed(() => tags.value.map((t) => ({ value: t.id, label: t.name })).sort((a, b) => a.label.localeCompare(b.label)))
const listOptions = computed(() => lists.value.map((l) => ({ value: l.id, label: l.name })).sort((a, b) => a.label.localeCompare(b.label)))
const split = (text) => text.split(/[\s,;]+/).map((d) => d.trim()).filter(Boolean)
const body = () => ({
  enabled: f.enabled, tag_ids: f.tag_ids, list_ids: f.list_ids, update_existing: f.update_existing, run_workflows: f.run_workflows, accept: f.accept,
  crawl_every: f.crawl_every, max_pages: Number(f.max_pages) || 8, skip_role_emails: f.skip_role_emails, own_domain_only: f.own_domain_only,
  blocked_domains: split(f.blocked_domains), allowed_domains: split(f.allowed_domains), blocked_sites: split(f.blocked_sites),
  search_keywords: f.search_keywords.split(/\r?\n/).map((k) => k.trim()).filter(Boolean), // one search per line (words may have spaces)
  follow_links: f.follow_links, discovery_per_run: Number(f.discovery_per_run) || 50,
  ...(key.value.trim() ? { search_api_key: key.value.trim() } : {}), ...(key.remove ? { remove_search_key: true } : {}),
})
const dirty = computed(() => loaded.value && JSON.stringify(body()) !== saved.value)

function fill(s) {
  Object.assign(f, {
    enabled: s.enabled, tag_ids: [...s.tag_ids], list_ids: [...s.list_ids], update_existing: s.update_existing, run_workflows: s.run_workflows, accept: s.accept,
    crawl_every: s.crawl_every, max_pages: s.max_pages, skip_role_emails: s.skip_role_emails, own_domain_only: s.own_domain_only,
    blocked_domains: s.blocked_domains.join('\n'), allowed_domains: s.allowed_domains.join('\n'), blocked_sites: s.blocked_sites.join('\n'),
    search_keywords: s.search_keywords.join('\n'), follow_links: s.follow_links, discovery_per_run: s.discovery_per_run,
  })
  Object.assign(key, { value: '', isSet: s.search_key_set, remove: false })
  saved.value = JSON.stringify(body())
}

async function save() {
  saving.value = true
  msg.value = error.value = ''
  try {
    fill((await api.put('/scrape/settings', body())).data)
    msg.value = 'Scrap settings saved.'
  } catch (e) { error.value = errorMessage(e) } finally { saving.value = false }
}

// ---------------------------------------------------------------- the websites that are searched (changes apply at once, not with Save)
const domains = ref([])
const adding = reactive({ text: '', busy: false, skipped: [] })
const STATE = { IDLE: '', QUEUED: 'Waiting…', RUNNING: 'Searching…' }
const found = ref({ data: [], current_page: 1, last_page: 1, total: 0 })
const foundSearch = ref('')
const busyDomains = computed(() => domains.value.some((d) => d.run_state !== 'IDLE') || found.value.data.some((d) => d.run_state !== 'IDLE'))
const discovering = computed(() => !domains.value.length) // nothing listed: the app finds its own websites
let timer

async function loadDomains() {
  try { domains.value = (await api.get('/scrape/domains')).data } catch (e) { error.value = errorMessage(e) }
}
async function loadFound(page = 1) {
  try { found.value = (await api.get('/scrape/found', { params: { page, search: foundSearch.value || undefined } })).data } catch (e) { error.value = errorMessage(e) }
}
async function blockFound(d) {
  if (!confirm('Never search ' + d.host + ' again? It goes on the blocked list.')) return
  try { await api.post('/scrape/domains/' + d.id + '/block'); await Promise.all([loadFound(found.value.current_page), reloadSettings()]) } catch (e) { error.value = errorMessage(e) }
}
async function removeFound(d) {
  try { await api.delete('/scrape/domains/' + d.id); await loadFound(found.value.current_page) } catch (e) { error.value = errorMessage(e) }
}
async function reloadSettings() { fill((await api.get('/scrape/settings')).data) }

async function addDomains() {
  adding.busy = true
  error.value = msg.value = ''
  adding.skipped = []
  try {
    const { data } = await api.post('/scrape/domains', { urls: adding.text })
    domains.value = data.domains
    loadFound()
    adding.skipped = data.skipped
    adding.text = data.skipped.map((s) => s.input).join('\n')
    msg.value = data.added ? data.added + (data.added === 1 ? ' website added.' : ' websites added.') : ''
  } catch (e) { error.value = errorMessage(e) } finally { adding.busy = false }
}
async function setStatus(d, status) {
  try { Object.assign(d, (await api.put('/scrape/domains/' + d.id, { status })).data) } catch (e) { error.value = errorMessage(e) }
}
async function removeDomain(d) {
  if (!confirm('Remove ' + d.host + ' from the list? People already found stay in People, and the log is kept.')) return
  try { await api.delete('/scrape/domains/' + d.id); domains.value = domains.value.filter((x) => x.id !== d.id) } catch (e) { error.value = errorMessage(e) }
}
async function searchNow(d) {
  error.value = msg.value = ''
  try { Object.assign(d, (await api.post('/scrape/domains/' + d.id + '/crawl')).data); msg.value = 'Search started for ' + d.host + '. Watch the Scraping log.' } catch (e) { error.value = errorMessage(e) }
}
async function searchAll() {
  error.value = msg.value = ''
  try {
    const { data } = await api.post('/scrape/crawl')
    msg.value = data.mode === 'DISCOVERY' ? 'Looking for websites to search. Watch the Scraping log.' : data.queued ? 'Search started for ' + data.queued + (data.queued === 1 ? ' website.' : ' websites.') + ' Watch the Scraping log.' : 'Nothing to search: every website is paused or already searching.'
    await Promise.all([loadDomains(), loadFound()])
  } catch (e) { error.value = errorMessage(e) }
}

onMounted(async () => {
  try {
    const [s, t, l] = (await Promise.all([api.get('/scrape/settings'), api.get('/tags'), api.get('/lists')])).map((r) => r.data)
    tags.value = t
    lists.value = l
    fill(s)
    await Promise.all([loadDomains(), loadFound()])
    loaded.value = true
    timer = setInterval(() => { if (busyDomains.value) { loadDomains(); loadFound(found.value.current_page) } }, 4000) // a search shows its progress
  } catch (e) { error.value = errorMessage(e) }
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div class="head"><h1>Scrap settings</h1></div>
  <p class="intro">The app reads a few contact pages of the websites you list, and adds the people it finds to <b>People</b> as <b>not subscribed</b>: they have not agreed to marketing, so campaigns skip them until they opt in. Every page it reads is written to the <router-link to="/scrap">Scraping log</router-link>.</p>
  <div v-if="msg" class="alert ok">{{ msg }}</div>
  <div v-if="error" class="alert err">{{ error }}</div>

  <template v-if="loaded">
    <!-- the websites to search (left) and the websites never to search (right) -->
    <div class="two">
    <div class="card">
      <h2>Websites to search</h2>
      <p class="plain"><b>Leave this list empty to search any website:</b> the app then finds websites itself (through a web search for your words, and through links on the pages it reads), except the ones you block. <b>Add a website and only the listed websites are searched</b>; the search never leaves them. Either way it follows each site's <code>robots.txt</code>, waits between pages, and reads only pages that look like contact, about or team pages.</p>
      <form class="adder" @submit.prevent="addDomains">
        <textarea v-model="adding.text" rows="3" placeholder="example.com&#10;https://another-site.com/team" />
        <button class="btn sm" :disabled="adding.busy || !adding.text.trim()">{{ adding.busy ? 'Adding…' : 'Add websites' }}</button>
        <small class="plain">One per line (or separated by commas).</small>
      </form>
      <ul v-if="adding.skipped.length" class="skipped"><li v-for="s in adding.skipped" :key="s.input"><b>{{ s.input }}</b>: {{ s.reason }}</li></ul>

      <p v-if="!domains.length" class="plain"><b>No website is listed, so any website may be searched.</b></p>
      <template v-else>
        <table>
          <thead><tr><th>Website</th><th>Last search</th><th></th></tr></thead>
          <tr v-for="d in domains" :key="d.id">
            <td><b>{{ d.host }}</b> <span v-if="d.status === 'PAUSED'" class="badge">Paused</span><span v-if="STATE[d.run_state]" class="badge logged">{{ STATE[d.run_state] }}</span><br /><small class="plain">{{ d.url }}</small></td>
            <td><template v-if="d.last_run_at">{{ $dt(d.last_run_at) }}<br /><small class="plain">{{ d.last_result }}</small></template><small v-else class="plain">Not searched yet.</small></td>
            <td class="acts">
              <button type="button" class="btn ghost sm" :disabled="d.status !== 'ACTIVE' || d.run_state !== 'IDLE' || !f.enabled" @click="searchNow(d)">Search now</button>
              <button type="button" class="btn ghost sm" @click="setStatus(d, d.status === 'ACTIVE' ? 'PAUSED' : 'ACTIVE')">{{ d.status === 'ACTIVE' ? 'Pause' : 'Resume' }}</button>
              <button type="button" class="btn ghost sm" @click="removeDomain(d)">Remove</button>
            </td>
          </tr>
        </table>
        <div class="inline"><button type="button" class="btn sm" :disabled="busyDomains || !f.enabled" @click="searchAll">Search all now</button><small class="plain">Needs the queue worker running. Progress shows in the Scraping log.</small></div>
      </template>
    </div>

    <div class="card">
      <h2>Blocked websites</h2>
      <p class="plain">These websites (and their sub-domains) are <b>never</b> searched, found, or followed to, even if they are in the list on the left. One per line.</p>
      <textarea v-model="f.blocked_sites" rows="10" placeholder="competitor.com&#10;social-network.com" />
      <small class="plain">Saved with <b>Save changes</b> at the bottom of the page. <span v-if="dirty" class="unsaved">You have unsaved changes.</span></small>
    </div>
    </div>

    <!-- no website listed: how websites are found -->
    <div v-if="discovering" class="card">
      <h2>Finding websites</h2>
      <p class="plain">Used only while no website is listed above.</p>
      <div class="field">
        <label>Search the web for</label>
        <textarea v-model="f.search_keywords" rows="4" placeholder="dentist sydney contact&#10;plumber melbourne" />
        <small>One search per line, up to 20. Each is a web search; the websites in its results are searched for contacts.</small>
      </div>
      <div class="field">
        <label>Web search key <small v-if="key.isSet && !key.remove" class="badge sent">Saved</small></label>
        <input v-model="key.value" type="password" autocomplete="off" :placeholder="key.isSet ? 'Saved. Paste a new key to replace it' : 'Your Brave Search API key'" />
        <small>The web search uses the Brave Search API (api.search.brave.com): create a key there and paste it here. It is never shown again.</small>
        <label v-if="key.isSet" class="chk"><input v-model="key.remove" type="checkbox" /> Remove the saved key</label>
      </div>
      <label class="chk"><input v-model="f.follow_links" type="checkbox" /> Also find websites by following links on the pages read</label>
      <div class="field" style="margin-top: 12px; max-width: 260px"><label>Websites searched per run</label><input v-model="f.discovery_per_run" type="number" min="1" max="500" /><small>1 to 500. There is no daily limit: how often it runs is set under <i>Search by itself</i> below.</small></div>

      <h3 class="sub">Websites found so far <small class="plain inline">({{ found.total }})</small></h3>
      <input v-model="foundSearch" type="search" placeholder="Search found websites…" style="max-width: 280px" @input="loadFound()" />
      <p v-if="!found.data.length" class="plain">None yet. Press <b>Search all now</b> after setting the words and key.</p>
      <table v-else>
        <thead><tr><th>Website</th><th>Found by</th><th>Last search</th><th></th></tr></thead>
        <tr v-for="d in found.data" :key="d.id">
          <td><b>{{ d.host }}</b> <span v-if="STATE[d.run_state]" class="badge logged">{{ STATE[d.run_state] }}</span></td>
          <td><small class="plain">{{ d.found_via || '—' }}</small></td>
          <td><template v-if="d.last_run_at">{{ $dt(d.last_run_at) }}<br /><small class="plain">{{ d.last_result }}</small></template><small v-else class="plain">Not searched yet.</small></td>
          <td class="acts"><button type="button" class="btn ghost sm" @click="blockFound(d)">Block</button><button type="button" class="btn ghost sm" @click="removeFound(d)">Remove</button></td>
        </tr>
      </table>
      <Pager :meta="found" @page="loadFound" />
    </div>
    <p v-else-if="found.total" class="plain">{{ found.total }} websites found earlier by the app are kept but not searched while this list has websites.</p>

    <form @submit.prevent="save">
      <div class="card">
        <h2>Scraping</h2>
        <label class="chk"><input v-model="f.enabled" type="checkbox" /> Scraping is switched on</label>
        <small class="plain">When off, nothing is searched (by hand or by schedule) and nobody is added.</small>
        <div class="grid2" style="margin-top: 14px">
          <div class="field"><label>Search by itself</label><select v-model="f.crawl_every"><option v-for="[v, l] in EVERY" :key="v" :value="v">{{ l }}</option></select><small>How often each website is searched again.</small></div>
          <div class="field"><label>Pages read per website</label><input v-model="f.max_pages" type="number" min="1" max="30" /><small>1 to 30. The start page, then the pages most likely to have contacts.</small></div>
        </div>
        <label class="chk"><input v-model="f.own_domain_only" type="checkbox" /> Keep only addresses on the website's own domain</label>
        <label class="chk"><input v-model="f.skip_role_emails" type="checkbox" /> Leave out shared mailboxes like info@, sales@ and support@</label>
      </div>

      <div class="card">
        <h2>Who is accepted</h2>
        <p class="lead">Every person found must come with:</p>
        <label v-for="o in ACCEPT" :key="o.value" class="chk opt"><input v-model="f.accept" type="radio" name="accept" :value="o.value" /> <span><b>{{ o.label }}</b> <small class="plain inline">{{ o.note }}</small></span></label>
        <small class="plain">Anyone who does not match is not added. Each one is written to the Scraping log as skipped, with the reason.</small>

        <div class="grid2" style="margin-top: 16px">
          <div class="field">
            <label>Add people only from these email domains</label>
            <textarea v-model="f.allowed_domains" rows="4" placeholder="acme.com&#10;partner.org" />
            <small>When this list has anything in it, <b>only</b> people with an email on one of these domains (or a sub-domain) are added. Leave it empty to accept any domain.</small>
          </div>
          <div class="field">
            <label>Never add people from these email domains</label>
            <textarea v-model="f.blocked_domains" rows="4" placeholder="mailinator.com&#10;example.com" />
            <small>These (and their sub-domains) are skipped, and logged. This list wins over the one on the left.</small>
          </div>
        </div>
      </div>

      <div class="card">
        <h2>Where found people go</h2>
        <div class="grid2">
          <div class="field"><label>Tags</label><MultiSelect v-model="f.tag_ids" :options="tagOptions" placeholder="No tag" empty-text="No tags yet. Create one under Audience → Tags." /><small>Every person found gets these tags.</small></div>
          <div class="field"><label>Lists</label><MultiSelect v-model="f.list_ids" :options="listOptions" placeholder="No list" empty-text="No lists yet. Create one under Audience → Lists." /><small>Every person found joins these lists.</small></div>
        </div>
      </div>

      <div class="card">
        <h2>People already in People</h2>
        <label class="chk"><input v-model="f.update_existing" type="checkbox" /> Complete their empty details (name, phone)</label>
        <small class="plain">Nothing that is already filled in is ever overwritten, and nobody is ever re-subscribed. Tags and lists above are added either way.</small>
        <label class="chk" style="margin-top: 14px"><input v-model="f.run_workflows" type="checkbox" /> Let people found start workflows</label>
        <small class="plain">Off by default, so a big search does not start a welcome email for everyone at once. Turn it on to let adding them (or giving them a tag or list) start workflows.</small>
      </div>

      <div class="row">
        <button class="btn" :disabled="saving || !dirty">{{ saving ? 'Saving…' : 'Save changes' }}</button>
        <router-link to="/scrap" class="btn ghost">Back to the log</router-link>
        <small v-if="dirty" class="plain">You have unsaved changes</small>
      </div>
    </form>
  </template>
</template>

<style scoped>
h2 { font-size: 16px; margin: 0 0 12px; }
h3.sub { font-size: 14px; margin: 20px 0 8px; }
.two { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 24px; align-items: start; }
.two textarea { width: 100%; }
.unsaved { color: #b26a00; }
.grid2 { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0 24px; }
.plain { display: block; color: #6b7280; margin-top: 6px; }
.chk { display: flex; align-items: center; gap: 8px; margin-top: 8px; }
.chk input { width: auto; flex: none; margin: 0; }
.opt { padding: 4px 0; cursor: pointer; }
.lead { margin: 0 0 6px; font-weight: 600; font-size: 14px; }
.plain.inline { display: inline; margin: 0; }
.row { display: flex; align-items: center; gap: 12px; margin-top: 4px; }
.adder { display: flex; flex-direction: column; align-items: flex-start; gap: 8px; margin: 12px 0; }
.adder textarea { width: 100%; }
.skipped { color: #b71c1c; font-size: 13px; margin: 0 0 12px; padding-left: 18px; }
.acts { white-space: nowrap; text-align: right; }
.acts .btn { margin-left: 6px; }
.inline { display: flex; align-items: center; gap: 12px; margin-top: 12px; }
.inline .plain { margin: 0; }
@media (max-width: 860px) { .grid2, .two { grid-template-columns: 1fr; } }
</style>
