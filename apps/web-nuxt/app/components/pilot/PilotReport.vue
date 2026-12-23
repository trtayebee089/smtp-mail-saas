<script setup lang="ts">
/** Pilot → report: go/no-go checks per mail server, seed placement, cohort comparison and the scaling recommendation. */
const RANGES = [{ k: '7d', d: 7 }, { k: '14d', d: 14 }, { k: '30d', d: 30 }, { k: '90d', d: 90 }];
const VERDICT: Record<string, { tone: string; label: string }> = {
  go: { tone: 'ok', label: 'Go' }, no_go: { tone: 'failed', label: 'No-go' }, insufficient_data: { tone: 'pending', label: 'Insufficient data' },
};
const CHECK: Record<string, string> = { pass: 'ok', fail: 'failed', insufficient_data: 'pending' };

const range = ref('30d');
// Recomputed only when the range changes, so polling keeps asking for the same window.
const from = computed(() => new Date(Date.now() - (RANGES.find((r) => r.k === range.value)?.d ?? 30) * 86400_000).toISOString());
const { data: r, error } = useQuery<any>(() => `/api/pilot/report${qs({ from: from.value })}`, { poll: 30000 });

const verdict = (v: string) => VERDICT[v] ?? { tone: 'pending', label: String(v).replace(/_/g, ' ') };
const noticeTone = (x: string) => (/^Do not scale/.test(x) ? 'bad' : /not enough data|not yet measured/.test(x) ? 'warn' : 'plain');
const placeTotal = (p: any) => p.inbox + p.spam + p.missing || 1;
</script>

<template>
  <div class="stack" style="gap: 16px">
    <div class="row wrap" data-stagger>
      <div class="row" style="gap: 4px; background: var(--surface); border: 1px solid var(--border); border-radius: 9px; padding: 3px">
        <button v-for="x in RANGES" :key="x.k" :class="['btn sm', range === x.k ? 'primary' : 'ghost']" @click="range = x.k">{{ x.k }}</button>
      </div>
      <span class="spacer" />
      <a class="btn sm" :href="`/api/pilot/report.md${qs({ from })}`"><Icon name="download" />Report (.md)</a>
      <a class="btn sm" :href="`/api/pilot/report.csv${qs({ from, level: 'mailbox' })}`"><Icon name="download" />Mailboxes CSV</a>
      <a class="btn sm" :href="`/api/pilot/report.csv${qs({ from, level: 'domain' })}`"><Icon name="download" />Domains CSV</a>
    </div>
    <Notice tone="plain">Cohorts are providers, e.g. Maildoso compared with our own MTA. Each check shows its target, the measured value and the sample it rests on. Below the minimum sample the verdict is "insufficient data", never a guess. Inbox placement comes only from our own seed inboxes.</Notice>
    <Notice v-if="!r && error" tone="bad">{{ error }}</Notice>
    <Skeleton v-else-if="!r" :h="180" />
    <div v-else-if="!r.cohorts.length" class="card"><Empty title="No providers yet">Add a provider and mailboxes to start the pilot.</Empty></div>
    <template v-else>
      <div class="grid" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 560px), 1fr))">
        <div v-for="c in r.cohorts" :key="c.id" class="card" data-stagger>
          <div class="card-h"><Icon name="server" /><h3>{{ c.name }}</h3><span class="tag">{{ c.kind }}</span><span class="spacer" /><Pill :value="verdict(c.verdict).tone" :label="verdict(c.verdict).label" /></div>
          <div class="card-b stack">
            <div class="grid g-4" style="gap: 10px">
              <PilotMini label="Active mailboxes" :v="c.active" :sub="`of ${c.mailboxes}`" />
              <PilotMini label="Accepted" :v="c.sending.accepted" :sub="`${c.sending.deferred} deferrals`" />
              <PilotMini label="Seed inbox" :v="c.placement.inboxRate == null ? null : c.placement.inboxRate * 100" suffix="%" :decimals="1" :sub="`${c.placement.resolved} probes`" />
              <PilotMini label="DNS readiness" :v="c.readiness" suffix="/100" :sub="`${c.domains} domains`" />
            </div>
            <div class="table-wrap">
              <table class="t">
                <thead><tr><th>Check</th><th>Target</th><th>Measured</th><th>Sample</th><th>Result</th></tr></thead>
                <tbody>
                  <tr v-for="k in c.checks" :key="k.key">
                    <td>{{ k.label }}</td><td class="muted nowrap">{{ k.threshold }}</td><td class="nowrap" style="font-weight: 600">{{ k.display }}</td>
                    <td class="muted nowrap">{{ k.sample }} / {{ k.minSample }}</td><td><Pill :value="CHECK[k.status]" :label="k.status.replace('_', ' ')" /></td>
                  </tr>
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>

      <div class="grid g-2">
        <div class="card" data-stagger>
          <div class="card-h"><h3>Placement by seed provider</h3></div>
          <div v-if="r.placementByLabel.length" class="card-b stack">
            <div v-for="(p, i) in r.placementByLabel" :key="i">
              <div class="row small" style="margin-bottom: 6px"><b>{{ p.provider }}</b><span class="muted">→ {{ p.seed }}</span><span class="spacer" /><span class="muted">{{ p.inbox }} inbox · {{ p.spam }} spam · {{ p.missing }} missing</span></div>
              <div class="bar"><GrowBar :pct="(p.inbox / placeTotal(p)) * 100" cls="ok" /><GrowBar :pct="(p.spam / placeTotal(p)) * 100" cls="bad" /><GrowBar :pct="(p.missing / placeTotal(p)) * 100" cls="warn" /></div>
            </div>
          </div>
          <Empty v-else title="No placement data in this range">Add seed inboxes and run a placement test.</Empty>
        </div>
        <div class="card" data-stagger>
          <div class="card-h"><h3>Cohort comparison</h3><span class="spacer" /><Pill :value="r.comparison.status === 'ok' ? 'ok' : 'pending'" :label="r.comparison.status === 'ok' ? 'comparable' : 'insufficient data'" /></div>
          <div class="card-b stack">
            <div class="muted small">{{ r.comparison.note }}</div>
            <div v-for="c in r.comparison.cohorts" :key="c.name" class="row"><b>{{ c.name }}</b><span>{{ (c.inboxRate * 100).toFixed(1) }}% inbox</span><span class="muted">gap {{ c.gapPoints }} pts</span><span class="spacer" /><Pill :value="c.parity ? 'ok' : 'warning'" :label="c.parity ? 'parity' : 'behind'" /></div>
          </div>
        </div>
      </div>

      <div class="card" data-stagger>
        <div class="card-h"><Icon name="gauge" /><h3>Scaling recommendation</h3><span class="spacer" /><span class="muted small">derived from measured data</span></div>
        <div class="card-b stack">
          <Notice v-for="(x, i) in r.scaling.recommendations" :key="i" :tone="noticeTone(x)">{{ x }}</Notice>
          <div class="table-wrap">
            <table class="t">
              <thead><tr><th>Target mailboxes</th><th>Additional mailboxes</th><th>Additional domains</th><th>Provisioning time at measured rate</th></tr></thead>
              <tbody>
                <tr v-for="t in r.scaling.targets" :key="t.target">
                  <td><b>{{ t.target.toLocaleString() }}</b></td><td>{{ t.additionalMailboxes }}</td><td>{{ t.additionalDomains }}</td>
                  <td><span v-if="t.provisioningHours == null" class="muted">not measured yet</span><template v-else>{{ t.provisioningHours }} h</template></td>
                </tr>
              </tbody>
            </table>
          </div>
          <div class="muted small">Measured: provisioning peak {{ r.scaling.provisioning.peak_per_hour ?? '—' }}/h (avg job {{ r.scaling.provisioning.avg_job_seconds ?? '—' }}s) · sending peak {{ r.scaling.sending.peak_per_hour }}/h · {{ r.scaling.sending.avgPerDay }}/day average · configured capacity {{ r.scaling.inventory.daily_capacity }}/day</div>
        </div>
      </div>
    </template>
  </div>
</template>
