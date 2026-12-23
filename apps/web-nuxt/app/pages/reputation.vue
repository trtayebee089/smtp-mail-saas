<script setup lang="ts">
const { can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const { data: r, error, reload } = useQuery<any>('/api/reputation', { poll: 20000 });
const providers = useQuery<any[]>('/api/providers');
const adding = ref(false);
const blankIp = () => ({ ip: '', expectedPtr: '', providerId: '', notes: '' });
const ip = ref(blankIp());
const FILTERS = ['all', 'listed', 'error'] as const;
const filter = ref<(typeof FILTERS)[number]>('all');
const { run, busy } = useAction();
usePageEnter(root, () => !!r.value);

const domains = computed<any[]>(() => (r.value?.domains ?? []).filter((d: any) => filter.value === 'all' || d.checks.some((c: any) => c.status === filter.value)));
const kpis = computed(() => (r.value ? [
  { label: 'Listed domains', n: r.value.summary.domainsListed as number, tone: 'bad' },
  { label: 'Listed IPs', n: r.value.summary.ipsListed as number, tone: 'bad' },
  { label: 'Lookup errors', n: r.value.summary.errors as number, tone: 'warn' },
  { label: 'Never checked', n: r.value.summary.unchecked as number, tone: '' },
] : []));

function runChecks() {
  run(() => api<any>('/api/reputation/check', { method: 'POST', body: {} }), (x: any) => (x.mode === 'queued' ? `${x.queued} checks queued` : 'Checks complete')).then(reload);
}
function addIp() {
  run(() => api('/api/sending-ips', { method: 'POST', body: { ip: ip.value.ip, expectedPtr: ip.value.expectedPtr || null, providerId: ip.value.providerId || null, notes: ip.value.notes || null } }), 'IP added')
    .then((x) => { if (x) { adding.value = false; ip.value = blankIp(); reload(); } });
}
</script>

<template>
  <div ref="root" class="page stack" style="gap: 16px">
    <PageHero icon="shield" title="Reputation" text="Blocklist lookups for your domains and sending IPs, reverse DNS checks, and a record of every listing.">
      <button v-if="can('operator')" class="btn primary" :disabled="busy" @click="runChecks"><Icon name="refresh" />Run checks now</button>
    </PageHero>
    <div class="row wrap" data-stagger>
      <Notice tone="plain">Blocklist lookups for domains (Spamhaus DBL, SURBL) and sending IPs (Spamhaus ZEN, SpamCop, Barracuda, PSBL), plus PTR / forward-confirmed reverse DNS. A newly listed domain gets its mailboxes paused automatically; delisting never resumes them automatically.</Notice>
    </div>
    <Notice v-if="!r && error" tone="bad">{{ error }}</Notice>
    <Notice v-if="r?.note" tone="warn">{{ r.note }}</Notice>
    <div v-if="r" class="grid g-4">
      <div v-for="k in kpis" :key="k.label" :class="['card kpi', k.n ? k.tone : '']" data-stagger><div class="kpi-label">{{ k.label }}</div><div class="kpi-value"><CountUp :value="k.n" /></div></div>
    </div>

    <div class="card" data-stagger>
      <div class="card-h"><Icon name="server" /><h3>Sending IPs</h3><span class="spacer" /><button v-if="can('admin')" class="btn sm" @click="adding = true"><Icon name="plus" />Add IP</button></div>
      <div v-if="r?.ips.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>IP</th><th>Provider</th><th>PTR</th><th>FCrDNS</th><th>Blocklists</th><th>Checked</th></tr></thead>
          <tbody>
            <tr v-for="i in r.ips" :key="i.id">
              <td class="mono">{{ i.ip }}</td><td>{{ i.provider ?? '—' }}</td>
              <td class="mono small"><template v-if="i.ptr_actual?.join(', ')">{{ i.ptr_actual.join(', ') }}</template><span v-else class="muted">none</span><div v-if="i.expected_ptr" class="muted">expected {{ i.expected_ptr }}</div></td>
              <td><span v-if="i.fcrdns_ok == null" class="muted">—</span><Pill v-else :value="i.fcrdns_ok ? 'ok' : 'failed'" :label="i.fcrdns_ok ? 'pass' : 'fail'" /></td>
              <td><ReputationChecks :checks="i.checks" /></td><td class="muted small nowrap">{{ fmtAgo(i.last_checked_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <Empty v-else title="No sending IPs registered">Add the sending IPs of your own mail server here to monitor them.</Empty>
    </div>

    <div class="card" data-stagger>
      <div class="card-h"><Icon name="globe" /><h3>Domains</h3><span class="spacer" />
        <button v-for="f in FILTERS" :key="f" :class="['btn sm', filter === f ? 'primary' : 'ghost']" @click="filter = f">{{ f }}</button>
      </div>
      <div v-if="domains.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>Domain</th><th>Status</th><th>Blocklists</th></tr></thead>
          <tbody><tr v-for="d in domains.slice(0, 500)" :key="d.id"><td>{{ d.name }}</td><td><Pill :value="d.status" /></td><td><ReputationChecks :checks="d.checks" /></td></tr></tbody>
        </table>
      </div>
      <Empty v-else :title="filter === 'all' ? 'No domains' : `No ${filter} domains`" />
    </div>

    <div class="card" data-stagger>
      <div class="card-h"><Icon name="list" /><h3>Listing events</h3></div>
      <div v-if="r?.events.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>When</th><th>Target</th><th>List</th><th>Event</th><th>Action</th></tr></thead>
          <tbody>
            <tr v-for="e in r.events" :key="e.id">
              <td class="muted nowrap">{{ fmtAgo(e.created_at) }}</td><td class="mono">{{ e.target }}</td><td>{{ e.list }}</td>
              <td><Pill :value="e.event === 'listed' ? 'failed' : 'ok'" :label="e.event" /></td><td class="small">{{ e.action_taken }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <Empty v-else title="No listings recorded" icon="shield" />
    </div>

    <Modal :open="adding" title="Add sending IP" @close="adding = false">
      <div class="grid g-2">
        <Field label="IPv4 address"><input v-model="ip.ip" class="input"></Field>
        <Field label="Expected PTR hostname"><input v-model="ip.expectedPtr" class="input" placeholder="mta1.mail.example"></Field>
        <Field label="Provider"><select v-model="ip.providerId" class="select"><option value="">—</option><option v-for="p in providers.data.value ?? []" :key="p.id" :value="p.id">{{ p.name }}</option></select></Field>
        <Field label="Notes"><input v-model="ip.notes" class="input"></Field>
      </div>
      <template #footer>
        <button class="btn" @click="adding = false">Cancel</button>
        <button class="btn primary" :disabled="busy || !ip.ip" @click="addIp">Add</button>
      </template>
    </Modal>
  </div>
</template>
