<script setup lang="ts">
const { can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const body = ref<HTMLTableSectionElement | null>(null);
const STATUSES = ['pending', 'configuring', 'active', 'warning', 'suspended', 'failed'];
const f = reactive({ page: 1, search: '', status: '', providerId: '', sort: 'created_at', dir: 'desc' as 'asc' | 'desc' });
const list = useQuery<Paged<any>>(() => `/api/domains${qs({ ...f, pageSize: 50 })}`);
const providers = useQuery<any[]>('/api/providers');
const openId = ref<string | null>(null);
const adding = ref(false);
const importing = ref(false);
const selected = ref<Set<string>>(new Set());
const { run, busy } = useAction();
usePageEnter(root);
useRowsIn(body, () => list.data.value);

const items = computed(() => list.data.value?.items ?? []);
const allSelected = computed(() => items.value.length > 0 && items.value.every((d) => selected.value.has(d.id)));
function sortBy(k: string) { f.dir = f.sort === k && f.dir === 'desc' ? 'asc' : 'desc'; f.sort = k; }
function selectAll(e: Event) { selected.value = (e.target as HTMLInputElement).checked ? new Set(items.value.map((d) => d.id)) : new Set(); }
function checkDns() {
  run(() => api('/api/domains/dns-check', { method: 'POST', body: { ids: [...selected.value] } }), (r: any) => `Queued ${r.queued} DNS checks`)
    .then(() => { selected.value = new Set(); });
}
</script>

<template>
  <div ref="root" class="page stack">
    <PageHero icon="globe" title="Your domains" text="Add a domain by its name. The panel finds its DNS host, registrar and mail provider, then tracks whether its DNS records are in place." />
    <div class="card" data-stagger>
      <div class="toolbar">
        <div class="row" style="position: relative">
          <span style="position: absolute; left: 10px; color: var(--muted); display: flex"><Icon name="search" :size="15" /></span>
          <input v-model="f.search" class="input" style="padding-left: 32px; width: 240px" placeholder="Search domains" @input="f.page = 1">
        </div>
        <select v-model="f.status" class="select" @change="f.page = 1">
          <option value="">All statuses</option><option v-for="s in STATUSES" :key="s">{{ s }}</option>
        </select>
        <select v-if="can('owner')" v-model="f.providerId" class="select" @change="f.page = 1">
          <option value="">All providers</option><option v-for="p in providers.data.value ?? []" :key="p.id" :value="p.id">{{ p.name }}</option>
        </select>
        <span class="spacer" />
        <button v-if="selected.size > 0 && can('operator')" class="btn" :disabled="busy" @click="checkDns"><Icon name="refresh" />Check DNS ({{ selected.size }})</button>
        <template v-if="can('operator')">
          <button class="btn" @click="importing = true"><Icon name="upload" />Import CSV</button>
          <button class="btn primary" @click="adding = true"><Icon name="plus" />Add domain</button>
        </template>
      </div>
      <div class="table-wrap">
        <table class="t">
          <thead><tr>
            <th class="w-check"><input type="checkbox" class="check" :checked="allSelected" @change="selectAll"></th>
            <th class="sortable" @click="sortBy('name')">Domain</th>
            <th class="sortable" @click="sortBy('status')">Status</th>
            <th>Provider</th><th>Mailboxes</th><th>MX</th><th>SPF</th><th>DKIM</th><th>DMARC</th>
            <th class="sortable" @click="sortBy('readiness_score')">Readiness</th>
            <th class="sortable" @click="sortBy('dns_checked_at')">Checked</th>
          </tr></thead>
          <tbody ref="body">
            <tr v-for="d in items" :key="d.id" :class="['clickable', selected.has(d.id) ? 'selected' : '']" @click="openId = d.id">
              <td @click.stop><input type="checkbox" :checked="selected.has(d.id)" @change="selected = toggleIn(selected, d.id)"></td>
              <td><div style="font-weight: 600">{{ d.name }}</div><div class="muted small">{{ d.registrar ?? '—' }} · DNS {{ d.dns_provider ?? '—' }}</div></td>
              <td><Pill :value="d.status" /></td>
              <td><template v-if="d.provider_name">{{ d.provider_name }}</template><span v-else class="muted">unassigned</span></td>
              <td class="nowrap">{{ d.mailbox_count }} / {{ d.mailbox_capacity }}</td>
              <td><Pill :value="d.mx_status" /></td><td><Pill :value="d.spf_status" /></td><td><Pill :value="d.dkim_status" /></td><td><Pill :value="d.dmarc_status" /></td>
              <td class="nowrap">{{ d.readiness_score ?? '—' }}</td>
              <td class="muted nowrap">{{ fmtAgo(d.dns_checked_at) }}</td>
            </tr>
          </tbody>
        </table>
        <Empty v-if="!list.loading.value && !items.length" title="No domains yet">Import your existing domains from CSV or add one manually.</Empty>
      </div>
      <Pager v-if="list.data.value" :page="f.page" :page-size="50" :total="list.data.value.total" @page="f.page = $event" />
    </div>

    <DomainsAddDomain :open="adding" :providers="providers.data.value ?? []" @close="adding = false" @done="adding = false; list.reload()" />
    <DomainsImportDomains :open="importing" :providers="providers.data.value ?? []" @close="importing = false" @done="list.reload()" />
    <DomainsDomainDrawer :id="openId" :providers="providers.data.value ?? []" @close="openId = null" @changed="list.reload()" />
  </div>
</template>
