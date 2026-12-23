<script setup lang="ts">
const { can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const list = useQuery<any[]>('/api/v1/campaigns', { poll: 3000 });
const reports = useQuery<any[]>('/api/v1/inbound/reports', { poll: 15000 });
const creating = ref(false);
const openId = ref<string | null>(null);
const pasting = ref(false);
usePageEnter(root, () => !!list.data.value);

const statusPill = (s: string) => (s === 'sending' ? 'running' : s === 'completed' ? 'complete' : s);
function created(id: string) { creating.value = false; list.reload(); openId.value = id; }
</script>

<template>
  <div ref="root" class="page stack" style="gap: 18px">
    <PageHero icon="play" title="Campaigns" text="Permission-based sending with enforced limits. Create a campaign, follow its progress and see the bounce and complaint reports.">
      <button v-if="can('operator')" class="btn primary" @click="creating = true"><Icon name="plus" />New campaign</button>
    </PageHero>
    <div class="row" data-stagger>
      <Notice tone="plain">Permission-based campaigns only. Every message carries one-click unsubscribe and your postal address. Suppression is checked before each send, and daily limits per mailbox and domain are enforced. When a mailbox hits its limit, its messages wait; they are never moved to another mailbox.</Notice>
    </div>

    <div class="card" data-stagger>
      <div class="card-h"><Icon name="mail" /><h3>Campaigns</h3><span class="spacer" /><span class="muted small">Live · refreshes every 3s</span></div>
      <Notice v-if="!list.data.value && list.error.value" tone="bad">{{ list.error.value }}</Notice>
      <div v-else-if="list.data.value?.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>Campaign</th><th>Status</th><th style="width: 30%">Progress</th><th>Accepted</th><th>Pending</th><th>Failed</th><th>Suppressed</th><th>Created</th></tr></thead>
          <tbody>
            <tr v-for="c in list.data.value" :key="c.id" class="clickable" @click="openId = c.id">
              <td><div style="font-weight: 600">{{ c.name }}</div><div class="muted small">{{ c.created_by_label }}</div></td>
              <td><Pill :value="statusPill(c.status)" :label="c.status" /><div v-if="c.paused_reason" class="small" style="color: var(--warn); max-width: 260px">{{ c.paused_reason }}</div></td>
              <td>
                <div class="bar" style="height: 10px"><GrowBar :pct="(c.accepted / (c.total_recipients || 1)) * 100" cls="ok" /><GrowBar :pct="(c.failed / (c.total_recipients || 1)) * 100" cls="bad" /><GrowBar :pct="(c.suppressed / (c.total_recipients || 1)) * 100" cls="neutral" /></div>
                <div class="muted small" style="margin-top: 4px">{{ c.accepted + c.failed + c.suppressed }} / {{ c.total_recipients }} processed</div>
              </td>
              <td style="color: var(--ok); font-weight: 600"><CountUp :value="c.accepted" /></td>
              <td><CountUp :value="c.pending" /></td>
              <td :style="c.failed ? 'color: var(--bad)' : undefined"><CountUp :value="c.failed" /></td>
              <td><CountUp :value="c.suppressed" /></td>
              <td class="muted nowrap">{{ fmtAgo(c.created_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <Empty v-else-if="list.data.value" title="No campaigns yet">Create one here, or submit one from your campaign tool through the API.</Empty>
    </div>

    <div class="card" data-stagger>
      <div class="card-h"><Icon name="alert" /><h3>Bounce &amp; complaint reports</h3><span class="spacer" />
        <button v-if="can('operator')" class="btn sm" @click="pasting = true"><Icon name="upload" />Ingest raw report</button>
      </div>
      <Notice v-if="!reports.data.value && reports.error.value" tone="bad">{{ reports.error.value }}</Notice>
      <div v-else-if="reports.data.value?.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>When</th><th>Kind</th><th>Source</th><th>Mailbox</th><th>Applied</th></tr></thead>
          <tbody>
            <tr v-for="r in reports.data.value" :key="r.id">
              <td class="muted nowrap">{{ fmtAgo(r.created_at) }}</td><td><span class="tag">{{ r.kind }}</span></td><td>{{ r.source }}</td><td class="mono small">{{ r.mailbox ?? '—' }}</td>
              <td class="small"><template v-if="r.applied?.length">{{ r.applied.join('; ') }}</template><span v-else class="muted">nothing to apply</span></td>
            </tr>
          </tbody>
        </table>
      </div>
      <Empty v-else-if="reports.data.value" title="No reports ingested yet">Async bounces (DSN) and complaints (ARF) appear here, from mailbox polling or the inbound API.</Empty>
    </div>

    <CampaignsNewCampaign :open="creating" @close="creating = false" @done="created" />
    <CampaignsCampaignDrawer :id="openId" @close="openId = null" @changed="list.reload()" />
    <CampaignsIngestReport :open="pasting" @close="pasting = false" @done="reports.reload()" />
  </div>
</template>
