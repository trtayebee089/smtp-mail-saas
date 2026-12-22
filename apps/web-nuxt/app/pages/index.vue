<script setup lang="ts">
import type { IconName } from '~/utils/icons';

const { me, mailboxMode: simple, can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const RANGES = [{ k: '24h', d: 1, label: 'Today' }, { k: '7d', d: 7, label: '7 days' }, { k: '30d', d: 30, label: '30 days' }, { k: '90d', d: 90, label: '90 days' }];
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
const dom = computed(() => inv.value?.domains);
const filtered = computed(() => !!(domainId.value || providerId.value || mailboxStatus.value));
function clearFilters() { domainId.value = ''; providerId.value = ''; mailboxStatus.value = ''; }
const STATUSES = ['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'];
const plural = (n: number, one: string, many = `${one}s`) => `${n.toLocaleString()} ${n === 1 ? one : many}`;

const greeting = computed(() => { const h = new Date().getHours(); return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening'; });
const firstName = computed(() => me.value?.name?.split(' ')[0] ?? '');
/** One sentence that says where things stand, from live counts only. */
const summary = computed(() => {
  if (!dom.value) return '';
  if (!dom.value.total) return 'Nothing is set up yet. Start by adding your first domain.';
  if (!mb.value.total) return `${plural(dom.value.total, 'domain')} connected. Next, create your first mailboxes.`;
  return `${mb.value.active.toLocaleString()} of ${plural(mb.value.total, 'mailbox', 'mailboxes')} ready to use on ${plural(dom.value.total, 'domain')}.`;
});

type Todo = { tone: 'bad' | 'warn' | 'info' | 'ok'; icon: IconName; title: string; text: string; to?: string; cta?: string };
/** What the user should do next, most urgent first. Every line comes from a live count. */
const todos = computed<Todo[]>(() => {
  if (!dom.value) return [];
  const d = dom.value, m = mb.value, out: Todo[] = [];
  if (!d.total) out.push({ tone: 'info', icon: 'globe', title: 'Add your first domain', text: 'Type the domain name. The panel finds its DNS host and mail provider.', to: '/domains', cta: 'Add domain' });
  const pausedIps: any[] = data.value?.pausedSendingIps ?? [];
  if (pausedIps.length) out.push({ tone: 'bad', icon: 'alert', title: `${plural(pausedIps.length, 'sending IP')} paused`, text: `${pausedIps.map((i) => i.ip).join(', ')}: mail of the mailboxes on ${pausedIps.length === 1 ? 'it' : 'them'} is held back. Fix the cause, then resume.`, to: '/providers', cta: 'Open mail servers' });
  if (m.failed) out.push({ tone: 'bad', icon: 'alert', title: `${plural(m.failed, 'mailbox', 'mailboxes')} failed`, text: 'Open the mailbox to see which step failed, then retry.', to: '/mailboxes', cta: 'Review' });
  if (d.unhealthy) out.push({ tone: 'bad', icon: 'dns', title: `${plural(d.unhealthy, 'domain')} with DNS problems`, text: 'A required DNS record is missing or wrong. The DNS page shows exactly what to add.', to: '/dns', cta: 'Fix DNS' });
  if (m.warning) out.push({ tone: 'warn', icon: 'alert', title: `${plural(m.warning, 'mailbox', 'mailboxes')} with a warning`, text: 'They still work, but something should be checked.', to: '/mailboxes', cta: 'Review' });
  if (d.never_checked) out.push({ tone: 'warn', icon: 'dns', title: `${plural(d.never_checked, 'domain')} not checked yet`, text: 'Run a DNS check to see whether the records are in place.', to: '/dns', cta: 'Check DNS' });
  if (d.total && !m.total) out.push({ tone: 'info', icon: 'mail', title: 'Create your first mailboxes', text: 'Pick a domain, type the names, and the panel creates and tests them.', to: '/provisioning', cta: 'Create' });
  if (m.awaiting) out.push({ tone: 'info', icon: 'refresh', title: `${plural(m.awaiting, 'mailbox', 'mailboxes')} being created`, text: 'Created and tested automatically. Nothing to do.', to: '/provisioning', cta: 'Progress' });
  if (!out.length) out.push({ tone: 'ok', icon: 'check', title: 'Everything is working', text: 'No failed mailboxes and no DNS problems. Nothing needs your attention.' });
  return out;
});

const steps = computed(() => [
  { n: 1, t: 'Add your domain', d: 'Just type its name. The panel finds the rest.', to: '/domains', done: !!dom.value?.total },
  { n: 2, t: 'Add the DNS records', d: 'The panel shows exactly what to add, and checks it.', to: '/dns', done: !!dom.value?.active },
  { n: 3, t: 'Create mailboxes', d: 'As many as you need, on your own domain.', to: '/provisioning', done: !!mb.value?.total },
  { n: 4, t: 'Send them to your tool', d: 'Instantly or Smartlead: a file, or one click.', to: '/mailboxes', done: false },
]);
const stepsDone = computed(() => steps.value.filter((x) => x.done).length);

/** Mailboxes split by state, for the stacked bar and its legend. */
const mailboxParts = computed(() => !mb.value ? [] : [
  { label: 'Ready', n: mb.value.active, cls: 'ok', color: 'var(--ok)' },
  { label: 'Being created', n: mb.value.awaiting, cls: 'warn', color: 'var(--warn)' },
  { label: 'Need attention', n: mb.value.failed + mb.value.warning, cls: 'bad', color: 'var(--bad)' },
  { label: 'Paused or disabled', n: mb.value.paused + mb.value.disabled, cls: 'neutral', color: 'var(--border-strong)' },
]);
const DNS_ROWS = [
  { k: 'mx', name: 'MX', what: 'receiving mail' },
  { k: 'spf', name: 'SPF', what: 'who may send' },
  { k: 'dkim', name: 'DKIM', what: 'signed mail' },
  { k: 'dmarc', name: 'DMARC', what: 'policy' },
] as const;
const NuxtLink = resolveComponent('NuxtLink');
const share = (n: number, total: number) => (total ? (n / total) * 100 : 0);
</script>

<template>
  <div ref="root" class="page stack" style="gap: 18px">
    <div class="card dash-hero" data-stagger>
      <div style="min-width: 0; flex: 1 1 320px">
        <h2>{{ greeting }}{{ firstName ? `, ${firstName}` : '' }}</h2>
        <div class="dash-hero-sub"><Skeleton v-if="!data" :w="260" /><template v-else>{{ summary }}</template></div>
      </div>
      <div v-if="can('operator')" class="row wrap">
        <NuxtLink to="/domains" class="btn"><Icon name="globe" />Add a domain</NuxtLink>
        <NuxtLink to="/provisioning" class="btn primary"><Icon name="plus" />Create mailboxes</NuxtLink>
      </div>
    </div>

    <div class="dash-toolbar" data-stagger>
      <span class="muted small">Showing</span>
      <div class="dash-seg">
        <button v-for="r in RANGES" :key="r.k" :class="['btn sm', range === r.k ? 'primary' : 'ghost']" @click="range = r.k">{{ r.label }}</button>
      </div>
      <select v-model="domainId" class="select" aria-label="Domain">
        <option value="">All domains</option>
        <option v-for="d in domains.data.value?.items ?? []" :key="d.id" :value="d.id">{{ d.name }}</option>
      </select>
      <select v-if="can('owner')" v-model="providerId" class="select" aria-label="Mail server">
        <option value="">All mail servers</option>
        <option v-for="p in providers.data.value ?? []" :key="p.id" :value="p.id">{{ p.name }}</option>
      </select>
      <select v-model="mailboxStatus" class="select" aria-label="Mailbox status">
        <option value="">Any mailbox status</option>
        <option v-for="s in STATUSES" :key="s">{{ s }}</option>
      </select>
      <button v-if="filtered" class="btn sm ghost" @click="clearFilters"><Icon name="x" :size="14" />Clear filters</button>
      <span class="spacer" />
      <span v-if="loading" class="spinner" />
      <span class="muted small">Live figures · updates every 15 seconds</span>
    </div>

    <div v-if="!data" class="grid g-4">
      <div v-for="i in 4" :key="i" class="card kpi"><Skeleton :w="90" /><div style="height: 12px" /><Skeleton :h="26" :w="70" /></div>
    </div>
    <template v-else>
      <div v-if="simple" class="grid g-4">
        <DashboardKpi label="Domains" :value="dom.total" :sub="`${dom.active} fully set up`" icon="globe" to="/domains" />
        <DashboardKpi label="Mailboxes ready" :value="mb.active" tone="ok" :sub="mb.total ? `of ${mb.total.toLocaleString()} mailboxes` : 'No mailboxes yet'" icon="mail" to="/mailboxes" />
        <DashboardKpi label="Being created" :value="mb.awaiting" :tone="mb.awaiting ? 'warn' : undefined" sub="created and tested automatically" icon="refresh" to="/provisioning" />
        <DashboardKpi label="Need attention" :value="mb.failed + mb.warning" :tone="mb.failed + mb.warning ? 'bad' : undefined" :sub="`${mb.failed} failed · ${mb.warning} warning`" icon="alert" to="/mailboxes" />
      </div>
      <div v-else class="grid g-4">
        <DashboardKpi label="Domains" :value="dom.total" :sub="`${dom.active} active · ${dom.unhealthy} need attention`" icon="globe" to="/domains" />
        <DashboardKpi label="Mailboxes" :value="mb.total" :sub="`${mb.paused} paused · ${mb.disabled} disabled`" icon="mail" to="/mailboxes" />
        <DashboardKpi label="Active mailboxes" :value="mb.active" tone="ok" :sub="mb.total ? `${Math.round((mb.active / mb.total) * 100)}% of inventory` : 'No mailboxes yet'" icon="check" to="/mailboxes" />
        <DashboardKpi label="Failed / warning" :value="mb.failed + mb.warning" :tone="mb.failed + mb.warning ? 'bad' : undefined" :sub="`${mb.failed} failed · ${mb.warning} warning`" icon="alert" to="/mailboxes" />
        <DashboardKpi label="Awaiting provisioning" :value="mb.awaiting" :tone="mb.awaiting ? 'warn' : undefined" sub="pending · provisioning · testing" icon="refresh" to="/provisioning" />
        <DashboardKpi label="SMTP auth success" :value="data.smtp.authSuccessRate" :decimals="1" suffix="%" tone="ok" :sub="`${data.smtp.auth_ok} of ${data.smtp.auth_attempted} attempts in range`" icon="key" />
        <DashboardKpi label="Provisioning success" :value="data.provisioning.successRate" :decimals="1" suffix="%" :sub="`${data.provisioning.succeeded} ok · ${data.provisioning.failed} failed · ${data.provisioning.in_flight} in flight`" icon="rocket" />
        <DashboardKpi label="Avg DNS readiness" :value="dom.avg_readiness" suffix="/100" :sub="`${dom.never_checked} never checked`" icon="dns" to="/dns" />
      </div>

      <div class="grid g-3">
        <div class="card" data-stagger style="grid-column: span 2">
          <div class="card-h"><Icon name="flag" /><h3>What to do next</h3><span class="spacer" /><span v-if="filtered" class="muted small">for the current filters</span></div>
          <div class="card-b stack" style="gap: 8px">
            <component :is="t.to ? NuxtLink : 'div'" v-for="(t, i) in todos" :key="i" :to="t.to" :class="['todo', t.tone, { link: !!t.to }]">
              <span class="todo-icon"><Icon :name="t.icon" :size="16" /></span>
              <span style="min-width: 0; flex: 1"><b>{{ t.title }}</b><span class="muted small" style="display: block">{{ t.text }}</span></span>
              <span v-if="t.cta" class="todo-cta">{{ t.cta }} →</span>
            </component>
          </div>
        </div>
        <div class="card" data-stagger>
          <div class="card-h"><Icon name="mail" /><h3>Your mailboxes</h3><span class="spacer" /><NuxtLink to="/mailboxes" class="small">Open →</NuxtLink></div>
          <div class="card-b stack">
            <template v-if="mb.total">
              <div class="row" style="align-items: baseline"><b style="font-size: 24px; letter-spacing: -.02em"><CountUp :value="mb.total" /></b><span class="muted">in total</span></div>
              <div class="bar" style="height: 10px"><GrowBar v-for="p in mailboxParts" :key="p.label" :pct="share(p.n, mb.total)" :cls="p.cls" /></div>
              <div class="stack" style="gap: 6px">
                <div v-for="p in mailboxParts" :key="p.label" class="statline"><i :style="{ background: p.color }" /><span>{{ p.label }}</span><span class="spacer" /><b>{{ p.n.toLocaleString() }}</b></div>
              </div>
            </template>
            <Empty v-else title="No mailboxes yet" icon="mail">Create them on one of your domains.</Empty>
          </div>
        </div>
      </div>

      <div v-if="simple" class="card" data-stagger>
        <div class="card-h"><Icon name="rocket" /><h3>Getting set up</h3><span class="spacer" /><span class="muted small">{{ stepsDone }} of 4 steps done</span></div>
        <div class="card-b steps-row">
          <NuxtLink v-for="st in steps" :key="st.n" :to="st.to" :class="['step-card', { done: st.done }]">
            <span class="step-n"><Icon v-if="st.done" name="check" :size="15" /><template v-else>{{ st.n }}</template></span><b>{{ st.t }}</b><span class="muted small">{{ st.d }}</span>
          </NuxtLink>
        </div>
      </div>

      <div class="grid g-3">
        <div class="card" data-stagger>
          <div class="card-h"><Icon name="dns" /><h3>{{ simple ? 'DNS setup' : 'Domain authentication' }}</h3><span class="spacer" /><NuxtLink to="/dns" class="small">Details →</NuxtLink></div>
          <div class="card-b stack">
            <template v-if="dom.total">
              <div v-for="r in DNS_ROWS" :key="r.k">
                <div class="row small" style="margin-bottom: 6px"><b>{{ r.name }}</b><span class="muted">{{ r.what }}</span><span class="spacer" /><span :style="{ color: dom.auth[r.k].fail ? 'var(--bad)' : undefined }">{{ dom.auth[r.k].pass }} of {{ dom.total }} pass</span></div>
                <div class="bar" :title="`${dom.auth[r.k].pass} pass · ${dom.auth[r.k].warn} warning · ${dom.auth[r.k].fail} fail · ${dom.auth[r.k].other} not checked`">
                  <GrowBar :pct="share(dom.auth[r.k].pass, dom.total)" cls="ok" />
                  <GrowBar :pct="share(dom.auth[r.k].warn, dom.total)" cls="warn" />
                  <GrowBar :pct="share(dom.auth[r.k].fail, dom.total)" cls="bad" />
                  <GrowBar :pct="share(dom.auth[r.k].other, dom.total)" cls="neutral" />
                </div>
              </div>
              <div class="legend" style="flex-wrap: wrap"><span><i style="background: var(--ok)" />Pass</span><span><i style="background: var(--warn)" />Warning</span><span><i style="background: var(--bad)" />Fail</span><span><i style="background: var(--border-strong)" />Not checked</span></div>
            </template>
            <Empty v-else title="No domains yet" icon="globe">DNS results appear once a domain is added.</Empty>
          </div>
        </div>
        <div class="card" data-stagger>
          <div class="card-h"><Icon name="gauge" /><h3>Room for more mailboxes</h3></div>
          <div class="card-b stack">
            <template v-if="cap.data.value">
              <div class="row" style="align-items: baseline"><b style="font-size: 24px; letter-spacing: -.02em"><CountUp :value="Math.max(0, cap.data.value.totals.capacity - cap.data.value.totals.mailboxes)" /></b><span class="muted">free slots</span></div>
              <div class="bar" style="height: 10px"><GrowBar :pct="share(cap.data.value.totals.mailboxes, cap.data.value.totals.capacity)" cls="accent" /></div>
              <div class="small muted">{{ cap.data.value.totals.mailboxes.toLocaleString() }} of {{ cap.data.value.totals.capacity.toLocaleString() }} slots used</div>
              <div v-if="!simple" class="small muted">Queue backlog {{ cap.data.value.throughput.backlog }} · {{ cap.data.value.throughput.finished_1h }} jobs/h · avg job {{ cap.data.value.throughput.avg_job_seconds ?? '—' }}s</div>
              <Notice v-for="(r, i) in cap.data.value.recommendations" :key="i" tone="plain">{{ r }}</Notice>
            </template>
            <Skeleton v-else :h="60" />
          </div>
        </div>
        <div class="card" data-stagger>
          <div class="card-h"><Icon name="key" /><h3>{{ simple ? 'Mailbox login checks' : 'SMTP authentication tests' }}</h3><span class="spacer" />
            <div class="legend"><span><i style="background: var(--ok)" />OK</span><span><i style="background: var(--bad)" />Failed</span></div></div>
          <div class="card-b">
            <DashboardDayBars v-if="data.smtp.byDay.length" :rows="data.smtp.byDay" :from="data.range.from" :to="data.range.to" />
            <Empty v-else-if="simple" title="No login checks yet">They run automatically each time a mailbox is created.</Empty>
            <Empty v-else title="No SMTP tests in this range">Run tests from the Mailboxes page or provision a batch.</Empty>
            <div v-if="data.smtp.byDay.length" class="row wrap small muted" style="margin-top: 12px">
              <span>Connect {{ data.smtp.connectRate ?? '—' }}%</span>·<span>TLS {{ data.smtp.tlsRate ?? '—' }}%</span>·<span>Auth {{ data.smtp.authSuccessRate ?? '—' }}%</span>·<span>Avg {{ data.smtp.avg_ms ?? '—' }} ms</span>
            </div>
            <div v-if="!simple" class="muted small" style="margin-top: 6px">{{ data.smtp.note }}</div>
          </div>
        </div>
      </div>

        <div v-if="!simple" class="card" data-stagger >
          <div class="card-h"><h3>Sending &amp; reputation signals</h3><span class="spacer" /><Pill :value="data.sending.hasData ? 'active' : 'not_started'" :label="data.sending.hasData ? 'live' : 'no sending data yet'" /></div>
          <div class="card-b">
            <div v-if="data.sending.hasData" class="grid g-4">
              <DashboardMini label="Messages sent" :v="data.sending.sent" /><DashboardMini label="Accepted" :v="data.sending.accepted" />
              <DashboardMini label="Hard bounce rate" :v="data.sending.hardBounceRate" suffix="%" /><DashboardMini label="Complaint rate" :v="data.sending.complaintRate" suffix="%" :decimals="2" />
            </div>
            <Notice v-else tone="plain">No sending events in this range. No placeholder numbers are shown. {{ data.sending.note }}</Notice>
          </div>
        </div>
      <div class="card" data-stagger>
        <div class="card-h"><Icon name="alert" /><h3>{{ simple ? 'Recent problems' : 'Recent infrastructure errors' }}</h3><span class="spacer" /><span class="muted small">{{ data.errors.length }} in this period</span></div>
        <div v-if="data.errors.length" class="table-wrap">
          <table class="t">
            <thead><tr><th>Source</th><th>Mailbox</th><th>Stage</th><th>Error</th><th>When</th></tr></thead>
            <tbody>
              <tr v-for="(e, i) in data.errors" :key="i"><td><span class="tag">{{ e.source }}</span></td><td class="mono">{{ e.subject }}</td><td>{{ e.detail }}</td><td class="small" style="max-width: 520px">{{ e.message }}</td><td class="nowrap muted">{{ fmtAgo(e.at) }}</td></tr>
            </tbody>
          </table>
        </div>
        <Empty v-else title="No problems in this period" icon="shield">Failed logins and creation errors would be listed here.</Empty>
      </div>
    </template>
  </div>
</template>
