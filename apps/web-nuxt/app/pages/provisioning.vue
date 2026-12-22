<script setup lang="ts">
/** One-click role addresses (transparent, not invented personas). */
const ROLE_ADDRESSES = ['hello', 'info', 'contact', 'sales', 'support'];

const { can, mailboxMode: simple } = useAuth();
const route = useRoute();
const root = ref<HTMLDivElement | null>(null);
const batches = useQuery<any[]>('/api/provisioning/batches', { poll: 2500 });
const domains = useQuery<Paged<any>>('/api/domains?pageSize=200&sort=name&dir=asc');
const sys = useQuery<any>('/api/system');
const openBatch = ref<string | null>(null);
const domainId = ref((route.query.domain as string | undefined) ?? ''); // preselected from "Next: create mailboxes"
let rowSeq = 0;
const newRow = (custom: string | null = null): MailboxRow => ({ id: ++rowSeq, first: '', last: '', custom });
const rows = ref<MailboxRow[]>([newRow()]);
const format = ref<AddressFormat>('first.last');
const dailyLimit = ref('');
const { run, busy } = useAction();
const lastResult = ref<any>(null);
usePageEnter(root);

const domain = computed(() => domains.data.value?.items.find((d) => d.id === domainId.value));
/** The address a row will get: the user's own text if they typed one, otherwise built from the name and the format. */
const addressOf = (r: MailboxRow) => r.custom ?? formatLocalPart(r.first, r.last, format.value);
const isBlank = (r: MailboxRow) => !r.first.trim() && !r.last.trim() && !r.custom;
const filled = computed(() => rows.value.filter((r) => addressOf(r)));
const rowError = computed(() => {
  const out: Record<number, string> = {}; const seen = new Set<string>();
  for (const r of filled.value) {
    const a = addressOf(r);
    if (!LOCAL_PART_RE.test(a)) out[r.id] = 'Use a-z, 0-9 and . _ + - only, starting and ending with a letter or digit';
    else if (seen.has(a)) out[r.id] = 'Same address as a row above';
    seen.add(a);
  }
  return out;
});
const hasErrors = computed(() => Object.keys(rowError.value).length > 0);
const specs = computed(() => filled.value.map((r) => ({ localPart: addressOf(r), firstName: r.first.trim() || undefined, lastName: r.last.trim() || undefined })));
const free = computed(() => (domain.value ? domain.value.mailbox_capacity - domain.value.mailbox_count : 0));
const domainHint = computed(() => domain.value ? `${domain.value.mailbox_count}/${domain.value.mailbox_capacity} used · provider ${domain.value.provider_name ?? 'unassigned'} · DNS ${domain.value.status}` : 'Mailboxes are created through the domain\'s provider adapter.');
function setAddress(r: MailboxRow, v: string) { r.custom = tidyCustomAddress(v) || null; } // emptied = back to the format
function addRows(extra: MailboxRow[]) { rows.value = [...rows.value.filter((r) => !isBlank(r)), ...extra]; }
function addRole(role: string) { addRows([newRow(role)]); }
function removeRow(id: number) { rows.value = rows.value.filter((r) => r.id !== id); if (!rows.value.length) rows.value = [newRow()]; }
/** Pasting several lines (a name list from a sheet) fills one row per line. */
function onPaste(e: ClipboardEvent) {
  const text = e.clipboardData?.getData('text') ?? '';
  if (!/\r?\n/.test(text.trim())) return;
  e.preventDefault();
  addRows(rowsFromText(text, () => ++rowSeq));
}
function submit() {
  run(() => api('/api/provisioning/batches', { method: 'POST', body: { domainId: domainId.value, mailboxes: specs.value, dailyLimit: dailyLimit.value ? Number(dailyLimit.value) : undefined } }),
    (r: any) => `${r.queued} mailbox(es) queued${r.rejected.length ? `, ${r.rejected.length} rejected` : ''}`)
    .then((r) => { if (r) { lastResult.value = r; rows.value = [newRow()]; batches.reload(); domains.reload(); } });
}
const reloadAll = () => { batches.reload(); domains.reload(); };
</script>

<template>
  <div ref="root" class="page stack" style="gap: 18px">
    <PageHero icon="rocket" title="New mailboxes in three steps" text="Pick a domain, enter the names and press Create. Each mailbox is created, tested and marked Active automatically." />
    <div class="grid g-3">
      <div v-if="can('operator')" class="card" data-stagger style="grid-column: span 2">
        <div class="card-h"><Icon name="rocket" /><h3>{{ simple ? 'Create mailboxes on a domain' : 'New provisioning batch' }}</h3></div>
        <div class="card-b stack">
          <div class="grid g-2">
            <Field label="Domain" :hint="domainHint">
              <select v-model="domainId" class="select">
                <option value="">Select domain…</option>
                <option v-for="d in domains.data.value?.items ?? []" :key="d.id" :value="d.id" :disabled="!d.provider_id">{{ d.name }} ({{ d.mailbox_count }}/{{ d.mailbox_capacity }}){{ !d.provider_id ? ': no provider' : '' }}</option>
              </select>
            </Field>
            <div class="grid g-2">
              <Field label="Address format" hint="How a name becomes the address">
                <select v-model="format" class="select"><option v-for="f in ADDRESS_FORMATS" :key="f.value" :value="f.value">{{ f.value }} ({{ f.example }})</option></select>
              </Field>
              <Field label="Daily limit" hint="Provider default if blank"><input v-model="dailyLimit" class="input" type="number" min="0"></Field>
            </div>
          </div>
          <div class="stack" style="gap: 8px">
            <div class="mbx-row small" style="color: var(--text-2); font-weight: 550"><span>First name</span><span>Last name</span><span>Email address</span><span /></div>
            <div v-for="(r, i) in rows" :key="r.id">
              <div class="mbx-row">
                <input v-model="r.first" class="input" placeholder="Anna" :aria-label="`First name, row ${i + 1}`" @paste="onPaste">
                <input v-model="r.last" class="input" placeholder="Lee" :aria-label="`Last name, row ${i + 1}`" @paste="onPaste">
                <div class="row" style="gap: 6px; min-width: 0">
                  <input class="input mono" style="min-width: 0; flex: 1" :style="rowError[r.id] ? { borderColor: 'var(--bad)' } : undefined" :value="addressOf(r)" placeholder="anna.lee" :aria-label="`Email address, row ${i + 1}`" @input="setAddress(r, ($event.target as HTMLInputElement).value)" @paste="onPaste">
                  <span class="muted mono small nowrap">@{{ domain?.name ?? 'domain' }}</span>
                </div>
                <button type="button" class="btn sm ghost" title="Remove this row" :aria-label="`Remove row ${i + 1}`" @click="removeRow(r.id)"><Icon name="x" /></button>
              </div>
              <div v-if="rowError[r.id]" class="small" style="color: var(--bad); margin-top: 4px">{{ rowError[r.id] }}</div>
              <div v-else-if="r.custom && (r.first || r.last)" class="small muted" style="margin-top: 4px">Your own address. <a href="#" @click.prevent="r.custom = null">Use the format instead</a></div>
            </div>
            <div class="small muted">The address fills in from the name and the format above. Type in the address box to write it your own way. Real, identifiable sender names only. Pasting a list of names adds one row per line.</div>
          </div>
          <div class="row wrap small">
            <button type="button" class="btn sm" @click="rows.push(newRow())"><Icon name="plus" />Add another</button>
            <span class="muted" style="margin-left: 8px">Quick add:</span>
            <button v-for="r in ROLE_ADDRESSES" :key="r" type="button" class="btn sm ghost" @click="addRole(r)">+ {{ r }}</button>
          </div>
          <div v-if="specs.length > 0 && domain" class="row wrap small">
            <span class="muted">Preview:</span>
            <span v-for="(s, i) in specs.slice(0, 8)" :key="i" class="tag mono">{{ s.localPart }}@{{ domain.name }}</span>
            <span v-if="specs.length > 8" class="muted">+{{ specs.length - 8 }} more</span>
          </div>
          <Notice v-if="domain && specs.length > free" tone="bad">This batch needs {{ specs.length }} slots but the domain has {{ free }} free. Raise its capacity or split the batch.</Notice>
          <div class="row">
            <span class="muted small">Queue: concurrency {{ sys.data.value?.provisioning.concurrency ?? '…' }} · max {{ sys.data.value?.provisioning.ratePerMinute ?? '…' }}/min · {{ sys.data.value?.provisioning.maxAttempts ?? '…' }} attempts with backoff</span>
            <span class="spacer" />
            <button class="btn primary" :disabled="busy || !domainId || !specs.length || hasErrors || specs.length > free" @click="submit"><Icon name="rocket" />{{ simple ? 'Create' : 'Provision' }} {{ specs.length || '' }} mailbox{{ specs.length === 1 ? '' : 'es' }}</button>
          </div>
          <Notice v-if="simple && lastResult?.queued > 0" tone="info">{{ lastResult.queued }} mailbox(es) are being created and tested; progress is shown below. When they show <b>Active</b>, go to <NuxtLink to="/mailboxes">Mailboxes</NuxtLink> to download the Instantly or Smartlead file, or send them straight to the tool.</Notice>
          <Notice v-if="lastResult?.rejected?.length > 0" tone="warn"><b>Rejected:</b> {{ lastResult.rejected.map((r: any) => `${r.value} (${r.reason})`).join('; ') }}</Notice>
        </div>
      </div>
      <div class="card" data-stagger>
        <div class="card-h"><Icon name="shield" /><h3>How a mailbox becomes Active</h3></div>
        <div class="card-b">
          <ol v-if="simple" class="small" style="margin: 0; padding-left: 18px; line-height: 1.9">
            <li>The panel checks the domain has room and the address is valid</li><li>It creates the mailbox at the mail provider</li>
            <li>It saves the password, encrypted</li><li>It logs in once to prove the mailbox works</li><li>It checks the domain's DNS records</li><li>If everything passes, the mailbox is <b>Active</b></li>
          </ol>
          <ol v-else class="small" style="margin: 0; padding-left: 18px; line-height: 1.9">
            <li>Validate domain, capacity and address</li><li>Create (or adopt) at provider, idempotently</li><li>Store credential encrypted</li>
            <li>Validate SMTP host, port and encryption</li><li>Connect → TLS → AUTH test</li><li>Required DNS checks ({{ sys.data.value?.requiredDnsChecks?.join(', ').toUpperCase() ?? '…' }})</li><li>Mark <b>Active</b> only if all pass</li>
          </ol>
          <Notice tone="plain">If the provider cannot create mailboxes (manual, or creation disabled), the batch is refused with the reason. Nothing is ever simulated.</Notice>
        </div>
      </div>
    </div>

    <ProvisioningBulkAllocationCard @applied="reloadAll" />

    <div class="card" data-stagger>
      <div class="card-h"><h3>Batches</h3><span class="spacer" /><span class="muted small">Live progress · refreshes every 2.5s</span></div>
      <div v-if="batches.data.value?.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>Batch</th><th>Mode</th><th style="width: 32%">Progress</th><th>Succeeded</th><th>Failed</th><th>In flight</th><th>Created</th></tr></thead>
          <tbody>
            <tr v-for="b in batches.data.value" :key="b.id" class="clickable" @click="openBatch = b.id">
              <td><div style="font-weight: 600">{{ b.label }}</div><div class="muted small">{{ b.created_by_email ?? 'system' }}</div></td>
              <td><span class="tag">{{ b.mode }}</span></td>
              <td>
                <div class="bar" style="height: 10px">
                  <GrowBar :pct="b.total ? (b.succeeded / b.total) * 100 : 0" cls="ok" /><GrowBar :pct="b.total ? (b.failed / b.total) * 100 : 0" cls="bad" /><GrowBar :pct="b.total ? (b.waiting / b.total) * 100 : 0" cls="warn" />
                </div>
                <div class="muted small" style="margin-top: 4px">{{ b.succeeded + b.failed + b.cancelled }} / {{ b.total }} done
                  <Pill v-if="b.queued + b.running + b.waiting > 0" value="running" :label="`${b.running} running · ${b.queued} queued${b.waiting ? ` · ${b.waiting} waiting on provider` : ''}`" /></div>
              </td>
              <td style="color: var(--ok); font-weight: 600"><CountUp :value="b.succeeded" /></td>
              <td :style="{ color: b.failed ? 'var(--bad)' : undefined, fontWeight: 600 }"><CountUp :value="b.failed" /></td>
              <td><CountUp :value="b.queued + b.running + b.waiting" /></td>
              <td class="muted nowrap">{{ fmtAgo(b.created_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <Empty v-else title="No batches yet">Create a batch above, or import or sync existing mailboxes and verify them.</Empty>
    </div>
    <ProvisioningBatchDrawer :id="openBatch" @close="openBatch = null" />
  </div>
</template>
