<script setup lang="ts">
const { mailboxMode: simple, can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const RANGES = [{ k: '24h', d: 1 }, { k: '7d', d: 7 }, { k: '30d', d: 30 }, { k: '90d', d: 90 }];
const range = ref('30d');
const domainId = ref('');
const providerId = ref('');
const mailboxStatus = ref('');
const from = computed(() => new Date(Date.now() - RANGES.find((r) => r.k === range.value)!.d * 86400_000).toISOString());
const { data, loading } = useQuery<any>(() => `/api/dashboard${qs({ from: from.value, domainId: domainId.value, providerId: providerId.value, mailboxStatus: mailboxStatus.value })}`, { poll: 15000 });
const cap = useQuery<any>('/api/capacity', { poll: 15000 });
const providers = useQuery<any[]>('/api/providers');
const domains = useQuery<any>('/api/domains?pageSize=200&sort=name&dir=asc');
usePageEnter(root, () => !!data.value);

const inv = computed(() => data.value?.inventory);
const mb = computed(() => inv.value?.mailboxes);
const STEPS = [
  ['1', 'Add your domain', 'Just type its name. The panel finds the rest.', '/domains'],
  ['2', 'Add the DNS records', 'The panel shows exactly what to add, and checks it.', '/dns'],
  ['3', 'Create mailboxes', 'As many as you need, on your own domain.', '/provisioning'],
  ['4', 'Send them to your tool', 'Instantly or Smartlead: a file, or one click.', '/mailboxes'],
];
const AUTH_KEYS = ['mx', 'spf', 'dkim', 'dmarc'] as const;
const STATUSES = ['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'];
</script>

<template>
  <div ref="root" class="page stack" style="gap: 18px">
    <div class="row wrap" data-stagger>
      <div class="row" style="gap: 4px; background: var(--surface); border: 1px solid var(--border); border-radius: 9px; padding: 3px">
        <button v-for="r in RANGES" :key="r.k" :class="['btn sm', range === r.k ? 'primary' : 'ghost']" @click="range = r.k">{{ r.k }}</button>
      </div>
      <select v-model="domainId" class="select">
        <option value="">All domains</option>
        <option v-for="d in domains.data.value?.items ?? []" :key="d.id" :value="d.id">{{ d.name }}</option>
      </select>
      <select v-if="can('owner')" v-model="providerId" class="select">
        <option value="">All providers</option>
        <option v-for="p in providers.data.value ?? []" :key="p.id" :value="p.id">{{ p.name }}</option>
      </select>
      <select v-model="mailboxStatus" class="select">
        <option value="">Any mailbox status</option>
        <option v-for="s in STATUSES" :key="s">{{ s }}</option>
      </select>
      <span class="spacer" />
      <span v-if="loading" class="spinner" />
      <span class="muted small">Auto-refresh 15s · all figures from live records</span>
    </div>

    <div v-if="!data" class="grid g-4">
      <div v-for="i in 8" :key="i" class="card kpi"><Skeleton :w="90" /><div style="height: 12px" /><Skeleton :h="26" :w="70" /></div>
    </div>
    <template v-else>
      <template v-if="simple">
        <div class="grid g-4">
          <DashboardKpi label="Domains" :value="inv.domains.total" :sub="`${inv.domains.active} fully set up`" icon="globe" />
          <DashboardKpi label="Mailboxes ready" :value="mb.active" tone="ok" :sub="mb.total ? `of ${mb.total} mailboxes` : 'No mailboxes yet'" icon="mail" />
          <DashboardKpi label="Being created" :value="mb.awaiting" :tone="mb.awaiting ? 'warn' : undefined" sub="created and tested automatically" />
          <DashboardKpi label="Need attention" :value="mb.failed + mb.warning" :tone="mb.failed + mb.warning ? 'bad' : undefined" :sub="`${mb.failed} failed · ${mb.warning} warning`" />
        </div>
        <div class="card" data-stagger>
          <div class="card-h"><Icon name="rocket" /><h3>How it works</h3></div>
          <div class="card-b steps-row">
            <NuxtLink v-for="[n, t, d, to] in STEPS" :key="n" :to="to" class="step-card"><span class="step-n">{{ n }}</span><b>{{ t }}</b><span class="muted small">{{ d }}</span></NuxtLink>
          </div>
        </div>
      </template>
      <div v-else class="grid g-4">
        <DashboardKpi label="Domains" :value="inv.domains.total" :sub="`${inv.domains.active} active · ${inv.domains.unhealthy} need attention`" icon="globe" />
        <DashboardKpi label="Mailboxes" :value="mb.total" :sub="`${mb.paused} paused · ${mb.disabled} disabled`" icon="mail" />
        <DashboardKpi label="Active mailboxes" :value="mb.active" tone="ok" :sub="mb.total ? `${Math.round((mb.active / mb.total) * 100)}% of inventory` : 'No mailboxes yet'" />
        <DashboardKpi label="Failed / warning" :value="mb.failed + mb.warning" :tone="mb.failed + mb.warning ? 'bad' : undefined" :sub="`${mb.failed} failed · ${mb.warning} warning`" />
        <DashboardKpi label="Awaiting provisioning" :value="mb.awaiting" :tone="mb.awaiting ? 'warn' : undefined" sub="pending · provisioning · testing" />
        <DashboardKpi label="SMTP auth success" :value="data.smtp.authSuccessRate" :decimals="1" suffix="%" tone="ok" :sub="`${data.smtp.auth_ok} of ${data.smtp.auth_attempted} attempts in range`" />
        <DashboardKpi label="Provisioning success" :value="data.provisioning.successRate" :decimals="1" suffix="%" :sub="`${data.provisioning.succeeded} ok · ${data.provisioning.failed} failed · ${data.provisioning.in_flight} in flight`" />
        <DashboardKpi label="Avg DNS readiness" :value="inv.domains.avg_readiness" suffix="/100" :sub="`${inv.domains.never_checked} never checked`" />
      </div>

      <div class="grid g-3">
        <div class="card" data-stagger style="grid-column: span 2">
          <div class="card-h"><h3>{{ simple ? 'Mailbox login checks' : 'SMTP authentication tests' }}</h3><span class="spacer" />
            <div class="legend"><span><i style="background: var(--ok)" />Auth OK</span><span><i style="background: var(--bad)" />Failed</span></div></div>
          <div class="card-b">
            <DashboardDayBars v-if="data.smtp.byDay.length" :rows="data.smtp.byDay" :from="data.range.from" :to="data.range.to" />
            <Empty v-else-if="simple" title="No login checks yet">They run automatically each time a mailbox is created.</Empty>
            <Empty v-else title="No SMTP tests in this range">Run tests from the Mailboxes page or provision a batch.</Empty>
            <div class="row wrap small muted" style="margin-top: 12px">
              <span>Connect {{ data.smtp.connectRate ?? '—' }}%</span>·<span>TLS {{ data.smtp.tlsRate ?? '—' }}%</span>·<span>Auth {{ data.smtp.authSuccessRate ?? '—' }}%</span>·<span>Avg {{ data.smtp.avg_ms ?? '—' }} ms</span>
            </div>
            <div class="muted small" style="margin-top: 6px">{{ data.smtp.note }}</div>
          </div>
        </div>
        <div class="card" data-stagger>
          <div class="card-h"><h3>{{ simple ? 'DNS setup' : 'Domain authentication' }}</h3><span class="spacer" /><NuxtLink to="/domains" class="small">Details →</NuxtLink></div>
          <div class="card-b stack">
            <div v-for="k in AUTH_KEYS" :key="k">
              <div class="row small" style="margin-bottom: 6px"><b style="width: 52px">{{ k.toUpperCase() }}</b><span class="muted">{{ inv.domains.auth[k].pass }} pass · {{ inv.domains.auth[k].warn }} warn · {{ inv.domains.auth[k].fail }} fail · {{ inv.domains.auth[k].other }} unchecked</span></div>
              <div class="bar">
                <GrowBar :pct="(inv.domains.auth[k].pass / (inv.domains.total || 1)) * 100" cls="ok" />
                <GrowBar :pct="(inv.domains.auth[k].warn / (inv.domains.total || 1)) * 100" cls="warn" />
                <GrowBar :pct="(inv.domains.auth[k].fail / (inv.domains.total || 1)) * 100" cls="bad" />
                <GrowBar :pct="(inv.domains.auth[k].other / (inv.domains.total || 1)) * 100" cls="neutral" />
              </div>
            </div>
          </div>
        </div>
      </div>

      <div class="grid g-3">
        <div v-if="!simple" class="card" data-stagger style="grid-column: span 2">
          <div class="card-h"><h3>Sending &amp; reputation signals</h3><span class="spacer" /><Pill :value="data.sending.hasData ? 'active' : 'not_started'" :label="data.sending.hasData ? 'live' : 'no sending data yet'" /></div>
          <div class="card-b">
            <div v-if="data.sending.hasData" class="grid g-4">
              <DashboardMini label="Messages sent" :v="data.sending.sent" /><DashboardMini label="Accepted" :v="data.sending.accepted" />
              <DashboardMini label="Hard bounce rate" :v="data.sending.hardBounceRate" suffix="%" /><DashboardMini label="Complaint rate" :v="data.sending.complaintRate" suffix="%" :decimals="2" />
            </div>
            <Notice v-else tone="plain">No sending events in this range. No placeholder numbers are shown. {{ data.sending.note }}</Notice>
          </div>
        </div>
        <div class="card" data-stagger :style="simple ? { gridColumn: 'span 3' } : undefined">
          <div class="card-h"><h3>Capacity</h3><span class="spacer" /><Icon name="gauge" /></div>
          <div class="card-b stack">
            <template v-if="cap.data.value">
              <div class="row"><b style="font-size: 22px"><CountUp :value="cap.data.value.totals.mailboxes" /></b><span class="muted">of {{ cap.data.value.totals.capacity.toLocaleString() }} slots used</span></div>
              <div class="bar"><GrowBar :pct="cap.data.value.totals.capacity ? (cap.data.value.totals.mailboxes / cap.data.value.totals.capacity) * 100 : 0" cls="accent" /></div>
              <div class="small muted">Queue backlog {{ cap.data.value.throughput.backlog }} · {{ cap.data.value.throughput.finished_1h }} jobs/h · avg job {{ cap.data.value.throughput.avg_job_seconds ?? '—' }}s</div>
              <Notice v-for="(r, i) in cap.data.value.recommendations" :key="i" tone="plain">{{ r }}</Notice>
            </template>
            <Skeleton v-else :h="60" />
          </div>
        </div>
      </div>

      <div class="card" data-stagger>
        <div class="card-h"><h3>{{ simple ? 'Recent problems' : 'Recent infrastructure errors' }}</h3><span class="spacer" /><span class="muted small">{{ data.errors.length }} in range</span></div>
        <div v-if="data.errors.length" class="table-wrap">
          <table class="t">
            <thead><tr><th>Source</th><th>Mailbox</th><th>Stage</th><th>Error</th><th>When</th></tr></thead>
            <tbody>
              <tr v-for="(e, i) in data.errors" :key="i"><td><span class="tag">{{ e.source }}</span></td><td class="mono">{{ e.subject }}</td><td>{{ e.detail }}</td><td class="small" style="max-width: 520px">{{ e.message }}</td><td class="nowrap muted">{{ fmtAgo(e.at) }}</td></tr>
            </tbody>
          </table>
        </div>
        <Empty v-else title="No errors recorded in this range" icon="shield" />
      </div>
    </template>
  </div>
</template>
