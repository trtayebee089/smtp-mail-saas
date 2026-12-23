<script setup lang="ts">
const STATUSES = ['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'];
const { can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const body = ref<HTMLTableSectionElement | null>(null);
const f = reactive({ page: 1, search: '', status: '', domainId: '', providerId: '', authStatus: '', sort: 'created_at', dir: 'desc' as 'asc' | 'desc' });
const pageSize = 50;
const list = useQuery<Paged<any>>(() => `/api/mailboxes${qs({ ...f, pageSize })}`, { poll: 10000 });
const providers = useQuery<any[]>('/api/providers');
const domains = useQuery<Paged<any>>('/api/domains?pageSize=200&sort=name&dir=asc');
const selected = ref<Set<string>>(new Set());
const openId = ref<string | null>(null);
const adding = ref(false);
const importing = ref(false);
const sending = ref(false);
const forwarding = ref(false);
const pwExport = ref<null | 'instantly' | 'smartlead'>(null);
const { run, busy } = useAction();
usePageEnter(root);
useRowsIn(body, () => `${list.data.value?.page}:${list.data.value?.total}:${f.sort}${f.dir}`);

const items = computed(() => list.data.value?.items ?? []);
const allSelected = computed(() => items.value.length > 0 && items.value.every((m) => selected.value.has(m.id)));
function selectAll(e: Event) { selected.value = (e.target as HTMLInputElement).checked ? new Set(items.value.map((m) => m.id)) : new Set(); }
function bulk(action: string, label: string) {
  if (action === 'disable' && !confirm(`Disable ${selected.value.size} mailbox(es)? This only stops them in our system; nothing is deleted at the provider.`)) return;
  run(() => api('/api/mailboxes/bulk', { method: 'POST', body: { ids: [...selected.value], action } }),
    (r: any) => `${label}: ${r.affected ?? r.queued ?? 0} mailbox(es)`).then(() => { selected.value = new Set(); list.reload(); });
}
function sortBy(k: string) { f.dir = f.sort === k && f.dir === 'desc' ? 'asc' : 'desc'; f.sort = k; }
const exportUrl = computed(() => `/api/mailboxes/export.csv${qs({ search: f.search, status: f.status, domainId: f.domainId, providerId: f.providerId, authStatus: f.authStatus })}`);
// Tool layouts (same as Maildoso's files): the selection if any, otherwise the provider/status filter. Passwords empty here.
const toolCsv = (fmt: string) => `/api/mailboxes/export/${fmt}.csv${qs(selected.value.size ? { ids: [...selected.value].join(',') } : { providerId: f.providerId, status: f.status })}`;
function openPwExport(e: Event, fmt: 'instantly' | 'smartlead') {
  ((e.currentTarget as HTMLElement).closest('details') as HTMLDetailsElement).open = false;
  pwExport.value = fmt;
}
const pwScope = computed(() => (selected.value.size ? { ids: [...selected.value] } : { providerId: f.providerId || undefined, status: f.status || undefined }));
const pwScopeLabel = computed(() => (selected.value.size ? `${selected.value.size} selected mailbox(es)` : f.providerId || f.status ? 'the mailboxes matching the current filters' : 'every mailbox'));
function bulkEnter(el: Element, done: () => void) { gsap.fromTo(el, { autoAlpha: 0, y: -6 }, { autoAlpha: 1, y: 0, duration: 0.25, onComplete: done }); }
</script>

<template>
  <div ref="root" class="page stack">
    <PageHero icon="mail" title="Your mailboxes" text="Check each mailbox, open it for its connection settings, and send the ready ones to Instantly or Smartlead as a file or in one click." />
    <div class="card" data-stagger>
      <div class="toolbar">
        <div class="row" style="position: relative">
          <span style="position: absolute; left: 10px; color: var(--muted); display: flex"><Icon name="search" :size="15" /></span>
          <input v-model="f.search" class="input" style="padding-left: 32px; width: 240px" placeholder="Search email" @input="f.page = 1">
        </div>
        <select v-model="f.status" class="select" @change="f.page = 1"><option value="">All statuses</option><option v-for="s in STATUSES" :key="s">{{ s }}</option></select>
        <select v-model="f.authStatus" class="select" @change="f.page = 1"><option value="">Any auth</option><option value="ok">Auth OK</option><option value="failed">Auth failed</option><option value="unknown">Untested</option></select>
        <select v-model="f.domainId" class="select" @change="f.page = 1"><option value="">All domains</option><option v-for="d in domains.data.value?.items ?? []" :key="d.id" :value="d.id">{{ d.name }}</option></select>
        <select v-if="can('owner')" v-model="f.providerId" class="select" @change="f.page = 1"><option value="">All providers</option><option v-for="p in providers.data.value ?? []" :key="p.id" :value="p.id">{{ p.name }}</option></select>
        <span class="spacer" />
        <details class="menu">
          <summary class="btn"><Icon name="download" />Export</summary>
          <div class="menu-list">
            <a :href="exportUrl"><b>Inventory CSV</b><span>settings and health</span></a>
            <a :href="toolCsv('instantly')"><b>Instantly file</b><span>Maildoso layout, passwords left empty</span></a>
            <a :href="toolCsv('smartlead')"><b>Smartlead file</b><span>Maildoso layout, passwords left empty</span></a>
            <template v-if="can('owner')">
              <button type="button" @click="openPwExport($event, 'instantly')"><b>Instantly file, ready to import</b><span>with passwords · owner only</span></button>
              <button type="button" @click="openPwExport($event, 'smartlead')"><b>Smartlead file, ready to import</b><span>with passwords · owner only</span></button>
            </template>
          </div>
        </details>
        <template v-if="can('operator')">
          <button class="btn" @click="sending = true"><Icon name="send" />Send to tool{{ selected.size ? ` (${selected.size})` : '' }}</button>
          <button class="btn" @click="importing = true"><Icon name="upload" />Import CSV</button>
          <button class="btn primary" @click="adding = true"><Icon name="plus" />Register mailbox</button>
        </template>
      </div>
      <Transition :css="false" @enter="bulkEnter">
        <div v-if="selected.size > 0 && can('operator')" class="bulkbar">
          <b>{{ selected.size }} selected</b>
          <span class="spacer" />
          <button class="btn sm" :disabled="busy" @click="bulk('test', 'Queued SMTP tests')"><Icon name="zap" />Test SMTP</button>
          <button class="btn sm" :disabled="busy" @click="bulk('verify', 'Verification queued')"><Icon name="shield" />Full verify</button>
          <button class="btn sm" :disabled="busy" @click="bulk('pause', 'Paused')"><Icon name="pause" />Pause</button>
          <button class="btn sm" :disabled="busy" @click="bulk('resume', 'Resumed')"><Icon name="play" />Resume</button>
          <button v-if="can('admin')" class="btn sm" :disabled="busy" @click="forwarding = true"><Icon name="mail" />Set forwarding</button>
          <button v-if="can('admin')" class="btn sm danger" :disabled="busy" @click="bulk('disable', 'Disabled')">Disable</button>
          <button class="btn sm ghost" @click="selected = new Set()">Clear</button>
        </div>
      </Transition>
      <div class="table-wrap">
        <table class="t">
          <thead><tr>
            <th class="w-check"><input type="checkbox" :checked="allSelected" @change="selectAll"></th>
            <th class="sortable" @click="sortBy('email')">Mailbox</th>
            <th class="sortable" @click="sortBy('status')">Status</th>
            <th>Auth</th><th>Sending</th><th>SMTP</th><th>Daily use</th>
            <th class="sortable" @click="sortBy('last_test_at')">Last test</th><th>Last error</th>
          </tr></thead>
          <tbody ref="body">
            <tr v-for="m in items" :key="m.id" :class="['clickable', selected.has(m.id) ? 'selected' : '']" @click="openId = m.id">
              <td @click.stop><input type="checkbox" :checked="selected.has(m.id)" @change="selected = toggleIn(selected, m.id)"></td>
              <td class="nowrap"><div class="mono" style="font-weight: 600">{{ m.email }}<span v-if="m.imap_status === 'failed'" class="imap-warn" title="IMAP sign-in failed" aria-label="IMAP sign-in failed"><Icon name="alert" :size="14" /></span></div><div class="muted small">{{ m.provider_name }} {{ m.external_id ? `· #${m.external_id}` : '' }}</div></td>
              <td><Pill :value="m.status" /></td>
              <td><Pill :value="m.auth_status" /></td>
              <td><Pill :value="m.sending_status" /></td>
              <td class="mono small nowrap">{{ m.smtp_host ? `${m.smtp_host}:${m.smtp_port}` : '—' }} <span class="tag">{{ m.smtp_security ?? '?' }}</span></td>
              <td class="nowrap">{{ m.sent_today }} / {{ m.daily_limit }}</td>
              <td class="muted nowrap">{{ fmtAgo(m.last_test_at) }}</td>
              <td class="small" :style="{ maxWidth: '280px', color: m.last_error ? 'var(--bad)' : undefined }"><div style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap">{{ m.last_error ?? '' }}</div></td>
            </tr>
          </tbody>
        </table>
        <Empty v-if="!list.loading.value && !items.length" title="No mailboxes match">Provision new mailboxes, import existing ones with credentials, or sync from a provider.</Empty>
      </div>
      <Pager v-if="list.data.value" :page="f.page" :page-size="pageSize" :total="list.data.value.total" @page="f.page = $event" />
    </div>
    <Notice tone="plain">Passwords are encrypted at rest (AES-256-GCM) and never shown or logged. CSV exports leave password columns empty. The one exception is the owner-only <b>ready to import</b> Instantly and Smartlead files, which need a typed confirmation and are recorded in the Activity log. To move mailboxes into those tools without any file, use <b>Send to tool</b>: the server sends the logins straight to the tool's API.</Notice>
    <MailboxesSendToToolModal v-if="sending" open :mailbox-ids="[...selected]" :provider-id="f.providerId" :providers="providers.data.value ?? []" @close="sending = false" />

    <MailboxesRegisterMailbox :open="adding" :providers="providers.data.value ?? []" @close="adding = false" @done="adding = false; list.reload()" />
    <MailboxesPasswordExport v-if="pwExport" :format="pwExport" :scope="pwScope" :scope-label="pwScopeLabel" @close="pwExport = null" />
    <MailboxesImportMailboxes :open="importing" :providers="providers.data.value ?? []" @close="importing = false" @done="list.reload()" />
    <MailboxesBulkForwarding v-if="forwarding" :ids="[...selected]" @close="forwarding = false" @done="list.reload()" />
    <MailboxesMailboxDrawer :id="openId" @close="openId = null" @changed="list.reload()" />
  </div>
</template>
