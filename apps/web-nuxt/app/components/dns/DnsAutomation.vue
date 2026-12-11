<script setup lang="ts">
/** DNS automation panel inside the domain drawer: link → plan → approve → apply → history/rollback. */
const RISK: Record<string, string> = { low: 'ok', medium: 'warning', high: 'failed' };
const props = defineProps<{ domain: any }>();
const emit = defineEmits<{ changed: [] }>();
const { can } = useAuth();
const accounts = useQuery<any[]>('/api/dns-accounts');
const history = useQuery<any[]>(() => `/api/domains/${props.domain.id}/dns-history`);
const plan = ref<any>(null);
const approved = ref<Set<string>>(new Set());
const link = reactive({ accountId: '', dmarcRua: '' });
const { run, busy } = useAction();

const loadPlan = () => run(() => api<any>(`/api/domains/${props.domain.id}/dns-plan`)).then((p) => { if (p) { plan.value = p; approved.value = new Set(); } });
const linkZone = () => run(() => api(`/api/domains/${props.domain.id}/dns-link`, { method: 'POST', body: { accountId: link.accountId, dmarcRua: link.dmarcRua || null } }), 'Zone linked').then(() => emit('changed'));
function apply() {
  if (!confirm(`Write ${approved.value.size} DNS change(s) to Cloudflare now?`)) return;
  run(() => api<any>(`/api/domains/${props.domain.id}/dns-apply`, { method: 'POST', body: { changeIds: [...approved.value], confirm: true } }), (r: any) => r.results.map((x: any) => x.status).join(', '))
    .then(() => { history.reload(); loadPlan(); emit('changed'); });
}
function rollback(id: string) {
  if (!confirm('Roll back this change in Cloudflare?')) return;
  run(() => api(`/api/dns-changes/${id}/rollback`, { method: 'POST', body: { confirm: true } }), 'Rolled back').then(() => { history.reload(); plan.value = null; });
}
const clip = (c: string) => (c.length > 160 ? c.slice(0, 157) + '…' : c);
</script>

<template>
  <div v-if="!domain.dns_account_id" class="stack">
    <Notice tone="plain">Link this domain to a Cloudflare account to get a reviewed change plan (MX, SPF merge, DMARC, DKIM). Linking only reads the zone; nothing is written.</Notice>
    <template v-if="accounts.data.value?.length">
      <div v-if="can('admin')" class="grid g-2">
        <Field label="DNS account"><select v-model="link.accountId" class="select"><option value="">Select…</option><option v-for="a in accounts.data.value" :key="a.id" :value="a.id">{{ a.name }}</option></select></Field>
        <Field label="DMARC report address (optional)"><input v-model="link.dmarcRua" class="input" :placeholder="`dmarc@${domain.name}`"></Field>
        <div><button class="btn sm primary" :disabled="busy || !link.accountId" @click="linkZone">Link zone</button></div>
      </div>
    </template>
    <div v-else class="muted small">No DNS accounts yet. An admin can add one under Settings → DNS accounts.</div>
  </div>
  <div v-else class="stack">
    <div class="row"><span class="muted small">Zone <span class="mono">{{ domain.dns_zone_id }}</span></span><span class="spacer" />
      <button v-if="can('operator')" class="btn sm" :disabled="busy" @click="loadPlan"><Icon name="search" />Plan changes</button></div>
    <template v-if="plan">
      <Notice v-if="!plan.writesEnabled" tone="warn">Writes are disabled for this DNS account. You can review the plan; an owner must enable writes (Settings → DNS accounts) before anything can be applied.</Notice>
      <Notice v-for="(w, i) in plan.warnings" :key="i" tone="warn">{{ w }}</Notice>
      <div v-if="plan.changes.length" class="card table-wrap">
        <table class="t">
          <thead><tr><th class="w-check" /><th>Change</th><th>Record</th><th>Risk</th></tr></thead>
          <tbody>
            <tr v-for="c in plan.changes" :key="c.id">
              <td><input type="checkbox" :checked="approved.has(c.id)" :disabled="!can('admin')" @change="approved = toggleIn(approved, c.id)"></td>
              <td><b>{{ c.action }} {{ c.type }}</b><div class="muted small">{{ c.reason }}</div></td>
              <td class="small"><div class="mono">{{ c.name }}{{ c.priority ? ` (prio ${c.priority})` : '' }}</div>
                <code v-if="c.previous" class="code" style="margin-top: 4px; text-decoration: line-through; opacity: 0.7">{{ c.previous }}</code>
                <code class="code" style="margin-top: 4px">{{ clip(c.content) }}</code></td>
              <td><Pill :value="RISK[c.risk]" :label="c.risk" /></td>
            </tr>
          </tbody>
        </table>
      </div>
      <Notice v-else tone="info">The zone already matches the desired records. Nothing to change.</Notice>
      <div v-if="plan.changes.length > 0 && can('admin')" class="row">
        <span class="muted small">{{ approved.size }} of {{ plan.changes.length }} approved. Records are never deleted, and existing DMARC/DKIM are never overwritten.</span><span class="spacer" />
        <button class="btn sm primary" :disabled="busy || !approved.size || !plan.writesEnabled" @click="apply">Apply approved changes</button>
      </div>
    </template>
    <div class="section-title" style="margin: 8px 0 0">Change history</div>
    <div v-if="history.data.value?.length" class="card table-wrap">
      <table class="t">
        <thead><tr><th>When</th><th>Change</th><th>Status</th><th /></tr></thead>
        <tbody>
          <tr v-for="h in history.data.value" :key="h.id">
            <td class="muted nowrap small">{{ fmtAgo(h.created_at) }}<div>{{ h.applied_by }}</div></td>
            <td class="small"><b>{{ h.action }} {{ h.record_type }}</b> <span class="mono">{{ h.record_name }}</span>
              <div v-if="h.new_content" class="mono muted">{{ String(h.new_content).slice(0, 90) }}</div>
              <div v-if="h.error" style="color: var(--bad)">{{ h.error }}</div></td>
            <td><Pill :value="h.status === 'applied' ? 'ok' : h.status === 'failed' ? 'failed' : 'disabled'" :label="h.status.replace('_', ' ')" /></td>
            <td><button v-if="can('admin') && h.status === 'applied' && ['create', 'update'].includes(h.action)" class="btn sm ghost" @click="rollback(h.id)">Roll back</button></td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-else class="muted small">No changes made through automation yet.</div>
  </div>
</template>
