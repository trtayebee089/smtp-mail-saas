<script setup lang="ts">
const props = defineProps<{ id: string | null; providers: any[] }>();
const emit = defineEmits<{ close: []; changed: [] }>();
const { can } = useAuth();
const { data: d, reload } = useQuery<any>(() => (props.id ? `/api/domains/${props.id}` : null));
const { run, busy } = useAction();
const edit = ref<any>(null);
const after = () => { reload(); emit('changed'); };
const check = () => run(() => api(`/api/domains/${props.id}/dns-check`, { method: 'POST' }), (r: any) => `DNS checked: readiness ${r.score}/100`).then(after);
const save = () => run(() => api(`/api/domains/${props.id}`, { method: 'PATCH', body: edit.value }), 'Domain updated').then((r) => { if (r) { edit.value = null; after(); } });
const setStatus = (status: string, msg: string) => run(() => api(`/api/domains/${props.id}`, { method: 'PATCH', body: { status } }), msg).then(after);
const records = computed<Record<string, any>>(() => Object.fromEntries((d.value?.dns_records ?? []).map((r: any) => [r.record_type, r])));
const breakdown = computed(() => d.value?.last_dns_run?.summary?.breakdown?.map((b: any) => `${b.type.toUpperCase()} ${b.points}/${b.max}`).join(' · ') ?? 'Not checked yet');
function startEdit() {
  const x = d.value;
  edit.value = { providerId: x.provider_id, mailboxCapacity: x.mailbox_capacity, dkimSelector: x.dkim_selector ?? '', registrar: x.registrar, dnsProvider: x.dns_provider, notes: x.notes };
}
const AUTH_TYPES = ['mx', 'spf', 'dkim', 'dmarc'] as const;

// Owner only: change the domain's fixed set of sending IPs on its mail server (audited, with a reason; refused while listed).
const MAX_POOL = 4;
const moving = ref(false);
const move = ref<{ ipIds: string[]; reason: string }>({ ipIds: [], reason: '' });
const ipList = useQuery<any>(() => (moving.value && d.value?.provider_id ? `/api/providers/${d.value.provider_id}/sending-ips` : null));
function openMove() { move.value = { ipIds: (d.value?.sending_ips ?? []).map((i: any) => i.id), reason: '' }; moving.value = true; }
function togglePick(id: string) {
  const cur = move.value.ipIds;
  move.value.ipIds = cur.includes(id) ? cur.filter((x) => x !== id) : cur.length < MAX_POOL ? [...cur, id] : cur;
}
const doMove = () => run(() => api(`/api/domains/${props.id}/sending-ip`, { method: 'POST', body: { sendingIpIds: move.value.ipIds, reason: move.value.reason } }),
  (r: any) => `${r.domain} now sends from ${r.to.length ? r.to.join(', ') : 'the server default IP'}`).then((r) => { if (r) { moving.value = false; after(); } });
</script>

<template>
  <Drawer :open="!!id" :title="d?.name ?? '…'" @close="emit('close')">
    <template v-if="d" #subtitle><span class="row"><Pill :value="d.status" /> <span>Provisioning: <Pill :value="d.provisioning_status" /></span></span></template>
    <template v-if="d && can('operator')" #actions>
      <button class="btn sm" :disabled="busy" @click="check"><span v-if="busy" class="spinner" /><Icon v-else name="refresh" />Run DNS check</button>
    </template>
    <template v-if="d">
      <div class="row" style="gap: 18px">
        <ScoreRing :score="d.readiness_score" />
        <div class="small">
          <div style="font-weight: 600; font-size: 13px">DNS readiness score</div>
          <div class="muted">{{ breakdown }}</div>
          <div class="muted" style="margin-top: 4px; max-width: 460px">{{ d.last_dns_run?.summary?.disclaimer ?? 'Readiness covers DNS authentication only. It does not guarantee deliverability.' }}</div>
        </div>
      </div>

      <div class="section-title">DNS authentication</div>
      <div v-for="t in AUTH_TYPES" :key="t" class="dns-rec">
        <div class="row"><b>{{ t.toUpperCase() }}</b><Pill :value="records[t]?.status ?? 'unknown'" /><span class="spacer" /><span class="muted small">{{ records[t] ? fmtAgo(records[t].checked_at) : 'not checked' }}</span></div>
        <div v-if="records[t]" class="stack" style="gap: 8px; margin-top: 10px">
          <div><div class="muted small">Expected</div><code class="code">{{ records[t].expected ?? 'Provider-specific: set the expected values on the provider' }}</code></div>
          <div><div class="muted small">Detected</div>
            <template v-if="records[t].actual.length"><code v-for="(a, i) in records[t].actual" :key="i" class="code" style="margin-top: 4px">{{ a }}</code></template>
            <code v-else class="code">none</code>
          </div>
          <ul v-if="records[t].issues.length" style="margin: 0; padding-left: 18px" class="small"><li v-for="(i, k) in records[t].issues" :key="k">{{ i }}</li></ul>
          <Notice v-if="records[t].recommendation" :tone="records[t].status === 'fail' ? 'bad' : 'warn'"><b>Recommended (manual) change:</b> {{ records[t].recommendation }}</Notice>
        </div>
      </div>
      <Notice tone="plain">DNS records only change when you apply them yourself at your DNS provider, or when an admin approves a plan under DNS automation below. Run the check again afterwards. Propagation can take minutes to hours.</Notice>

      <div class="section-title">DNS automation (Cloudflare)</div>
      <DnsAutomation :domain="d" @changed="after" />

      <div class="section-title">DKIM keys (own MTA)</div>
      <DnsDkimKeys :domain="d" @changed="after" />

      <div class="section-title">Details</div>
      <template v-if="!edit">
        <dl class="kv">
          <template v-if="can('owner')">
            <dt>Mail server</dt><dd>{{ d.provider_name ?? '—' }} <span v-if="d.provider_kind" class="tag">{{ d.provider_kind }}</span></dd>
            <template v-if="d.provider_kind === 'dovecot_sql'">
              <dt>Sending IPs</dt>
              <dd class="row wrap">
                <template v-if="d.sending_ips?.length">
                  <span v-for="ip in d.sending_ips" :key="ip.id" class="row" style="gap: 4px"><span class="mono">{{ ip.ip }}</span><Pill v-if="ip.paused" value="failed" label="paused" /></span>
                </template>
                <span v-else class="mono">server default</span>
                <span class="spacer" /><button v-if="can('owner')" class="btn sm ghost" @click="openMove">Change…</button>
              </dd>
            </template>
          </template>
          <dt>Registrar</dt><dd>{{ d.registrar ?? '—' }}</dd>
          <dt>DNS provider</dt><dd>{{ d.dns_provider ?? '—' }}</dd>
          <dt>Mailboxes</dt><dd>{{ d.mailbox_count }} of {{ d.mailbox_capacity }} ({{ d.active_mailbox_count }} active)</dd>
          <dt>DKIM selector</dt><dd class="mono">{{ d.dkim_selector ?? '— (provider default)' }}</dd>
          <dt>DNS verified</dt><dd>{{ fmtDate(d.dns_verified_at) }}</dd>
          <dt>Created</dt><dd>{{ fmtDate(d.created_at) }}</dd>
          <dt>Notes</dt><dd>{{ d.notes ?? '—' }}</dd>
        </dl>
        <div v-if="can('operator')" class="row" style="margin-top: 14px">
          <button class="btn sm" @click="startEdit">Edit</button>
          <template v-if="can('admin')">
            <button v-if="d.status === 'suspended'" class="btn sm" @click="setStatus('pending', 'Domain resumed')">Resume</button>
            <button v-else class="btn sm danger" @click="setStatus('suspended', 'Domain suspended')">Suspend</button>
          </template>
        </div>
      </template>
      <div v-else class="stack">
        <div class="grid g-2">
          <Field v-if="can('owner')" label="Mail server">
            <select class="select" :value="edit.providerId ?? ''" @change="edit.providerId = ($event.target as HTMLSelectElement).value || null">
              <option value="">— unassigned —</option><option v-for="p in providers" :key="p.id" :value="p.id">{{ p.name }}</option>
            </select>
          </Field>
          <Field label="Mailbox capacity"><input v-model.number="edit.mailboxCapacity" class="input" type="number"></Field>
          <Field label="DKIM selector"><input v-model="edit.dkimSelector" class="input"></Field>
          <Field label="Registrar"><input class="input" :value="edit.registrar ?? ''" @input="edit.registrar = ($event.target as HTMLInputElement).value"></Field>
        </div>
        <Field label="Notes"><textarea class="textarea" rows="2" style="font-family: inherit" :value="edit.notes ?? ''" @input="edit.notes = ($event.target as HTMLTextAreaElement).value" /></Field>
        <div class="row"><button class="btn primary sm" :disabled="busy" @click="save">Save</button><button class="btn sm" @click="edit = null">Cancel</button></div>
      </div>
    </template>
    <Modal :open="moving" title="Change sending IPs" @close="moving = false">
      <Notice tone="plain">Pick up to {{ MAX_POOL }} IPs. Each mailbox of the domain always sends from the same one of them. Make sure the domain's SPF covers every IP. Changes are recorded with your reason. A domain on a blocklist cannot be changed. Pick none to use the server's default IP.</Notice>
      <Field :label="`Sending IPs (${move.ipIds.length} of ${MAX_POOL})`">
        <div class="stack" style="gap: 6px">
          <label v-for="ip in ipList.data.value?.ips ?? []" :key="ip.id" class="row" style="gap: 8px">
            <input type="checkbox" :checked="move.ipIds.includes(ip.id)" :disabled="!ip.transport || (!!ip.paused_at && !move.ipIds.includes(ip.id)) || (!move.ipIds.includes(ip.id) && move.ipIds.length >= MAX_POOL)" @change="togglePick(ip.id)">
            <span class="mono">{{ ip.ip }}</span><span class="tag">{{ ip.transport ?? 'no name' }}</span>
            <Pill v-if="ip.paused_at" value="failed" label="paused" />
            <span class="muted small">{{ ip.domain_count }} domain(s)</span>
          </label>
          <div v-if="!(ipList.data.value?.ips ?? []).length" class="muted small">This mail server has no named IPs.</div>
        </div>
      </Field>
      <Field label="Reason"><input v-model="move.reason" class="input" placeholder="e.g. retiring this IP"></Field>
      <template #footer>
        <button class="btn" @click="moving = false">Cancel</button>
        <button class="btn primary" :disabled="busy || move.reason.trim().length < 5" @click="doMove">Save</button>
      </template>
    </Modal>
  </Drawer>
</template>
