<script setup lang="ts">
type Overview = Array<{
  id: string; name: string; dns_provider: string | null; dns_detected_kind: string | null; dns_detected_label: string | null; dns_detected_at: string | null;
  nameservers: string[] | null; dns_account_id: string | null; dns_account_name: string | null; allow_writes: boolean | null; dc_status: string | null; dc_provider: string | null;
  mx_status: string; spf_status: string; dkim_status: string; dmarc_status: string; readiness_score: number | null; provider_name: string | null;
}>;

function connection(d: Overview[number]) {
  if (d.dns_account_id) return { mode: 'api', text: d.dns_account_name ?? 'API', writes: !!d.allow_writes };
  if (d.dc_status === 'found') return { mode: 'domain_connect', text: d.dc_provider ?? 'Domain Connect', writes: false };
  return { mode: 'manual', text: d.dns_detected_at ? 'Records to paste' : 'Not detected yet', writes: false };
}

const { can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const body = ref<HTMLTableSectionElement | null>(null);
const list = useQuery<Overview>('/api/dns/overview');
const providers = useQuery<any>('/api/dns/providers');
const openId = ref<string | null>(null);
const linkResult = ref<any>(null);
const filter = ref('');
const { run, busy } = useAction();
usePageEnter(root, () => !!list.data.value);
useRowsIn(body, () => list.data.value);

const items = computed(() => (list.data.value ?? []).filter((d) => !filter.value || d.name.includes(filter.value.toLowerCase()) || (d.dns_detected_label ?? '').toLowerCase().includes(filter.value.toLowerCase())));
const counts = computed(() => (list.data.value ?? []).reduce((acc, d) => { const m = connection(d).mode; acc[m] = (acc[m] ?? 0) + 1; return acc; }, {} as Record<string, number>));
const undetected = computed(() => (list.data.value ?? []).filter((d) => !d.dns_detected_at).length);
const MODES = ['api', 'domain_connect', 'manual'] as const;
const MODE_TEXT: Record<string, string> = { api: 'through an API account', domain_connect: 'Domain Connect capable', manual: 'copy-paste records' };

function autoLink() {
  run(() => api<any>('/api/dns/auto-link', { method: 'POST', body: {} }), (r: any) => `Checked ${r.results.length} domains: ${r.summary.linked ?? 0} linked`)
    .then((r) => { if (r) { linkResult.value = r; list.reload(); } });
}
</script>

<template>
  <div ref="root" class="page stack" style="gap: 18px">
    <div class="card dns-hero" data-stagger>
      <div class="card-b">
        <div class="dns-hero-row">
          <div class="stack" style="gap: 6px; flex: 1; min-width: 260px">
            <div class="dns-hero-title">Connect DNS without choosing a provider</div>
            <div class="muted small">Each domain's DNS host is read from its public nameservers. Domains at a provider with an API account are linked automatically and get reviewed change plans; others use Domain Connect (one click, approved at the DNS provider) or exact records to paste. Detection and linking only read: nothing is written without an approval.</div>
          </div>
          <button v-if="can('operator')" class="btn primary" :disabled="busy || !list.data.value?.length" @click="autoLink"><Icon name="zap" />Detect &amp; link all</button>
        </div>
        <div class="dns-modes">
          <div v-for="m in MODES" :key="m" class="dns-mode"><span :class="['dot', MODE_LABEL[m]!.tone]" /><b>{{ counts[m] ?? 0 }}</b><span class="muted small">{{ MODE_TEXT[m] }}</span></div>
          <div v-if="undetected > 0" class="dns-mode"><span class="dot neutral" /><b>{{ undetected }}</b><span class="muted small">not detected yet</span></div>
        </div>
        <div v-if="providers.data.value && !providers.data.value.domainConnect.configured" class="muted small" style="margin-top: 10px">Domain Connect is not set up for this panel yet (see docs/DNS_CONNECT.md). Detection still shows which hosts support it.</div>
      </div>
    </div>

    <DnsAutoLinkResult v-if="linkResult" :r="linkResult" @close="linkResult = null" />

    <div class="card" data-stagger>
      <div class="toolbar">
        <div class="row" style="position: relative">
          <span style="position: absolute; left: 10px; color: var(--muted); display: flex"><Icon name="search" :size="15" /></span>
          <input v-model="filter" class="input" style="padding-left: 32px; width: 240px" placeholder="Search domain or DNS host">
        </div>
        <span class="spacer" /><span class="muted small">{{ items.length }} domains</span>
      </div>
      <div class="table-wrap">
        <table class="t">
          <thead><tr><th>Domain</th><th>DNS host</th><th>Connection</th><th>MX</th><th>SPF</th><th>DKIM</th><th>DMARC</th><th>Readiness</th></tr></thead>
          <tbody ref="body">
            <tr v-for="d in items" :key="d.id" class="clickable" @click="openId = d.id">
              <td><div style="font-weight: 600">{{ d.name }}</div><div class="muted small">{{ d.provider_name ?? 'no mail provider' }}</div></td>
              <td><template v-if="d.dns_detected_label">{{ d.dns_detected_label }}</template><span v-else class="muted">—</span><div class="muted small mono">{{ d.nameservers?.[0] ?? '' }}</div></td>
              <td><span :class="['pill', MODE_LABEL[connection(d).mode]!.tone]">{{ MODE_LABEL[connection(d).mode]!.label }}</span> <span class="muted small">{{ connection(d).text }}{{ connection(d).mode === 'api' && !connection(d).writes ? ' · read-only' : '' }}</span></td>
              <td><Pill :value="d.mx_status" /></td><td><Pill :value="d.spf_status" /></td><td><Pill :value="d.dkim_status" /></td><td><Pill :value="d.dmarc_status" /></td>
              <td class="nowrap">{{ d.readiness_score ?? '—' }}</td>
            </tr>
          </tbody>
        </table>
        <div v-if="list.loading.value && !list.data.value" class="card-b stack"><Skeleton /><Skeleton /><Skeleton /></div>
        <Empty v-if="!list.loading.value && !items.length" title="No domains">Add domains on the Domains page, then detect their DNS hosts here.</Empty>
      </div>
    </div>

    <DnsDomainDrawer v-if="openId" :domain-id="openId" @close="openId = null; list.reload()" />
  </div>
</template>
