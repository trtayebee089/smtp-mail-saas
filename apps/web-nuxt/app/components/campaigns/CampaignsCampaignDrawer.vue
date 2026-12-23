<script setup lang="ts">
const props = defineProps<{ id: string | null }>();
const emit = defineEmits<{ close: []; changed: [] }>();
const { can } = useAuth();
const { data: c, reload } = useQuery<any>(() => (props.id ? `/api/v1/campaigns/${props.id}` : null), { poll: 3000 });
const f = reactive({ page: 1, status: '' });
const msgs = useQuery<Paged<any>>(() => (props.id ? `/api/v1/campaigns/${props.id}/messages${qs({ ...f, pageSize: 50 })}` : null), { poll: 5000 });
const body = ref<HTMLTableSectionElement | null>(null);
useRowsIn(body, () => `${f.page}${f.status}`);
const { run, busy } = useAction();
// The data of the previously opened campaign must not show under another campaign's id.
watch(() => props.id, (id) => { if (id) { c.value = null; msgs.data.value = null; f.page = 1; f.status = ''; } });

const MSG_STATUSES = ['', 'queued', 'deferred', 'accepted', 'bounced', 'rejected', 'failed', 'suppressed', 'cancelled'];
const k = computed<Record<string, number>>(() => c.value?.counts ?? {});
const statusPill = (s: string) => (s === 'sending' ? 'running' : s === 'completed' ? 'complete' : s);
const msgPill = (s: string) => (s === 'accepted' ? 'ok' : s === 'deferred' ? 'waiting_provider' : ['bounced', 'rejected', 'failed'].includes(s) ? 'failed' : s);
const msgDetail = (m: any) => m.hold_reason ?? (m.last_response ? `${m.last_smtp_code ?? ''} ${m.last_response}`.slice(0, 140) : '');
const kpis = computed(() => [
  { label: 'Accepted', n: k.value.accepted ?? 0, tone: 'ok' },
  { label: 'Waiting', n: (k.value.queued ?? 0) + (k.value.deferred ?? 0) + (k.value.sending ?? 0), tone: '' },
  { label: 'Bounced / rejected / failed', n: (k.value.bounced ?? 0) + (k.value.rejected ?? 0) + (k.value.failed ?? 0), tone: 'bad' },
  { label: 'Suppressed', n: k.value.suppressed ?? 0, tone: '' },
]);

function act(a: 'start' | 'pause' | 'resume' | 'cancel') {
  run(() => api(`/api/v1/campaigns/${props.id}/${a}`, { method: 'POST', body: {} }), `Campaign ${a === 'start' ? 'started' : `${a}d`}`).then(() => { reload(); emit('changed'); });
}
function cancel() {
  if (confirm('Cancel this campaign? Messages not yet sent will be cancelled.')) act('cancel');
}
function setStatus(s: string) { f.page = 1; f.status = s; }
</script>

<template>
  <Drawer :open="!!id" :title="c?.name ?? '…'" @close="emit('close')">
    <template v-if="c" #subtitle>
      <span class="row"><Pill :value="statusPill(c.status)" :label="c.status" /><span>{{ c.total_recipients }} recipients · from {{ c.from_name }}</span></span>
    </template>
    <template v-if="c && can('operator')" #actions>
      <div class="row">
        <button v-if="c.status === 'draft'" class="btn sm primary" :disabled="busy" @click="act('start')"><Icon name="play" />Start</button>
        <button v-if="['queued', 'sending'].includes(c.status)" class="btn sm" :disabled="busy" @click="act('pause')"><Icon name="pause" />Pause</button>
        <button v-if="c.status === 'paused'" class="btn sm primary" :disabled="busy" @click="act('resume')"><Icon name="play" />Resume</button>
        <button v-if="!['completed', 'cancelled'].includes(c.status)" class="btn sm danger" :disabled="busy" @click="cancel">Cancel</button>
      </div>
    </template>
    <template v-if="c">
      <Notice v-if="c.paused_reason" tone="warn"><b>Paused:</b> {{ c.paused_reason }}</Notice>
      <div class="grid g-4" style="margin-top: 12px">
        <div v-for="x in kpis" :key="x.label" :class="['card kpi', x.tone]"><div class="kpi-label">{{ x.label }}</div><div class="kpi-value" style="font-size: 22px"><CountUp :value="x.n" /></div></div>
      </div>
      <div class="row wrap small" style="margin-top: 10px">
        <span>Hard bounces {{ c.events.hard_bounce ?? 0 }} ({{ c.rates.hardBounce ?? 0 }}%)</span>·<span>Complaints {{ c.events.complaint ?? 0 }} ({{ c.rates.complaint ?? 0 }}%)</span>·<span>Unsubscribes {{ c.events.unsubscribe ?? 0 }} ({{ c.rates.unsubscribe ?? 0 }}%)</span>·<span>Deferrals {{ c.events.deferred ?? 0 }}</span>
      </div>
      <div class="muted small" style="margin-top: 4px">{{ c.note }}</div>

      <div class="section-title">Sending mailboxes</div>
      <div class="card table-wrap">
        <table class="t">
          <thead><tr><th>Mailbox</th><th>Status</th><th>Sent today</th><th>Accepted</th><th>Waiting</th></tr></thead>
          <tbody><tr v-for="m in c.mailboxes" :key="m.id"><td class="mono">{{ m.email }}</td><td><Pill :value="m.sending_status" /></td><td>{{ m.sent_today }} / {{ m.daily_limit }}</td><td>{{ m.accepted }}</td><td>{{ m.pending }}</td></tr></tbody>
        </table>
      </div>

      <div class="section-title">Messages</div>
      <div class="row wrap" style="margin-bottom: 10px">
        <button v-for="s in MSG_STATUSES" :key="s" :class="['btn sm', f.status === s ? 'primary' : 'ghost']" @click="setStatus(s)">{{ s || 'all' }}{{ s && k[s] ? ` (${k[s]})` : '' }}</button>
      </div>
      <div class="card table-wrap">
        <table class="t">
          <thead><tr><th>Recipient</th><th>Status</th><th>Mailbox</th><th>Detail</th><th>When</th></tr></thead>
          <tbody ref="body">
            <tr v-for="m in msgs.data.value?.items ?? []" :key="m.id">
              <td class="mono small">{{ m.recipient }}</td><td><Pill :value="msgPill(m.status)" :label="m.status" /></td>
              <td class="mono small">{{ m.mailbox }}</td>
              <td class="small" style="max-width: 260px">{{ msgDetail(m) }}<div v-if="m.status === 'deferred'" class="muted">next try {{ fmtDate(m.next_attempt_at) }}</div></td>
              <td class="muted nowrap small">{{ m.sent_at ? fmtAgo(m.sent_at) : '—' }}</td>
            </tr>
          </tbody>
        </table>
        <Pager v-if="msgs.data.value" :page="f.page" :page-size="50" :total="msgs.data.value.total" @page="f.page = $event" />
      </div>

      <div class="section-title">Content</div>
      <dl class="kv"><dt>Subject</dt><dd>{{ c.subject }}</dd><dt>Reply-To</dt><dd>{{ c.reply_to ?? '—' }}</dd><dt>Postal address</dt><dd>{{ c.physical_address }}</dd><dt>Consent basis</dt><dd>{{ c.consent_basis }}</dd></dl>
      <code class="code" style="white-space: pre-wrap; margin-top: 10px">{{ c.text_body }}</code>
    </template>
  </Drawer>
</template>
