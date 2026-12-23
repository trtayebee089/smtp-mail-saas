<script setup lang="ts">
const props = defineProps<{ id: string | null }>();
const emit = defineEmits<{ close: []; changed: [] }>();
const { can } = useAuth();
const { data: m, reload } = useQuery<any>(() => (props.id ? `/api/mailboxes/${props.id}` : null));
const recipients = useQuery<string[]>(() => (props.id ? '/api/test-recipients' : null));
const { run, busy } = useAction();
type Tab = 'overview' | 'tests' | 'jobs' | 'edit';
const tab = ref<Tab>('overview');
const pw = ref('');
const rcpt = ref('');
const edit = ref<any>(null);
/** Result of the last Test pressed in this drawer (SMTP keys at the top level, IMAP under `imap`). */
const lastTest = ref<any>(null);
watch(() => props.id, () => { lastTest.value = null; });
const TLS_LABEL: Record<string, string> = { implicit: 'SSL/TLS', starttls: 'STARTTLS', none: 'no encryption' };
const tabs = computed<Tab[]>(() => ['overview', 'tests', 'jobs', ...(can('operator') ? ['edit' as const] : [])]);
const after = () => { reload(); emit('changed'); };

function close() { tab.value = 'overview'; edit.value = null; emit('close'); }
function pickTab(t: Tab) {
  tab.value = t;
  if (t === 'edit') {
    const x = m.value;
    edit.value = { dailyLimit: x.daily_limit, smtpHost: x.smtp_host, smtpPort: x.smtp_port, smtpSecurity: x.smtp_security, smtpUsername: x.smtp_username, firstName: x.first_name, lastName: x.last_name };
  }
}
function testMessage(r: any) {
  const smtp = r.auth === 'ok' ? `SMTP sign-in OK (${r.durationMs} ms).` : `SMTP test failed at ${r.stageFailed}: ${r.error}`;
  if (!r.imap) return smtp;
  return `${smtp} ${r.imap.auth === 'ok' ? 'IMAP sign-in OK.' : `IMAP test failed at ${r.imap.stageFailed}: ${r.imap.error}`}`;
}
const test = () => run(() => api(`/api/mailboxes/${props.id}/test`, { method: 'POST' }), testMessage).then((r) => { if (r) lastTest.value = r; after(); });
const retry = () => run(() => api(`/api/mailboxes/${props.id}/retry`, { method: 'POST' }), 'Re-verification queued').then(after);
const pause = () => run(() => api('/api/mailboxes/bulk', { method: 'POST', body: { ids: [props.id], action: 'pause', reason: 'Paused from detail view' } }), 'Paused').then(after);
const resume = () => run(() => api('/api/mailboxes/bulk', { method: 'POST', body: { ids: [props.id], action: 'resume' } }), 'Resumed').then(after);
function disable() {
  if (!confirm('Disable this mailbox? Nothing is deleted on the mail server.')) return;
  run(() => api('/api/mailboxes/bulk', { method: 'POST', body: { ids: [props.id], action: 'disable' } }), 'Disabled').then(after);
}
const replacePw = () => run(() => api(`/api/mailboxes/${props.id}/password`, { method: 'PUT', body: { password: pw.value } }), 'Credential replaced. Run a test.').then(() => { pw.value = ''; after(); });
const sendTest = () => run(() => api(`/api/mailboxes/${props.id}/test-send`, { method: 'POST', body: { recipient: rcpt.value } }),
  (r: any) => r.messageAccepted ? 'Message accepted by SMTP server (not proof of delivery or inbox placement)' : `Not accepted: ${r.error}`).then((r) => { if (r) lastTest.value = r; after(); });
const save = () => run(() => api(`/api/mailboxes/${props.id}`, { method: 'PATCH', body: edit.value }), 'Saved').then((r) => { if (r) { tab.value = 'overview'; after(); } });
</script>

<template>
  <Drawer :open="!!id" @close="close">
    <template #title><span class="mono">{{ m?.email ?? '…' }}</span></template>
    <template v-if="m" #subtitle>
      <span class="row"><Pill :value="m.status" /><Pill :value="m.auth_status" :label="`auth ${m.auth_status}`" /><Pill :value="m.sending_status" :label="`sending ${m.sending_status.replace('_', ' ')}`" /></span>
    </template>
    <template v-if="m && can('operator')" #actions>
      <button class="btn sm primary" :disabled="busy" @click="test"><span v-if="busy" class="spinner" /><Icon v-else name="zap" />Test</button>
    </template>
    <template v-if="m">
      <div class="tabs">
        <button v-for="t in tabs" :key="t" :class="tab === t ? 'on' : ''" @click="pickTab(t)">{{ t[0]!.toUpperCase() + t.slice(1) }}</button>
      </div>

      <div v-if="tab === 'overview'" class="stack">
        <Notice v-if="m.last_error" tone="bad">{{ m.last_error }}</Notice>
        <div v-if="lastTest" class="dns-rec">
          <div class="row wrap">
            <b class="small">Test just now</b><span class="spacer" />
          </div>
          <div class="row wrap" style="margin-top: 8px">
            <span class="tag">SMTP</span>
            <Pill :value="lastTest.auth === 'ok' ? 'ok' : lastTest.auth === 'failed' ? 'failed' : 'not_attempted'" :label="lastTest.auth === 'ok' ? 'sign-in ok' : lastTest.auth === 'failed' ? 'sign-in failed' : 'sign-in not tried'" />
            <span class="muted small">{{ lastTest.durationMs }} ms</span>
          </div>
          <div v-if="lastTest.error" class="small" style="color: var(--bad); margin-top: 6px">{{ lastTest.stageFailed }}: {{ lastTest.error }}</div>
          <div class="row wrap" style="margin-top: 10px">
            <span class="tag">IMAP</span>
            <template v-if="lastTest.imap">
              <Pill :value="lastTest.imap.connected ? 'ok' : 'failed'" :label="lastTest.imap.connected ? 'connected' : 'no connect'" />
              <Pill v-if="lastTest.imap.connected" :value="lastTest.imap.tls === 'none' ? 'warn' : 'ok'" :label="TLS_LABEL[lastTest.imap.tls] ?? lastTest.imap.tls" />
              <Pill :value="lastTest.imap.auth === 'ok' ? 'ok' : lastTest.imap.auth === 'failed' ? 'failed' : 'not_attempted'" :label="lastTest.imap.auth === 'ok' ? 'sign-in ok' : lastTest.imap.auth === 'failed' ? 'sign-in failed' : 'sign-in not tried'" />
              <span class="muted small">{{ lastTest.imap.durationMs }} ms</span>
            </template>
            <span v-else class="muted small">Not tested. This mailbox has no IMAP host or port.</span>
          </div>
          <div v-if="lastTest.imap?.error" class="small" style="color: var(--bad); margin-top: 6px">{{ lastTest.imap.stageFailed }}: {{ lastTest.imap.error }}</div>
        </div>
        <MailboxesConnectionSettings :m="m" />
        <dl class="kv">
          <dt>Domain</dt><dd>{{ m.domain_name }}</dd>
          <template v-if="can('owner')">
            <dt>Mail server</dt><dd>{{ m.provider_name }} <span class="tag">{{ m.provider_kind }}</span></dd>
            <dt>Server mailbox ID</dt><dd class="mono">{{ m.external_id ?? '—' }}</dd>
          </template>
          <dt>Daily limit / used today</dt><dd>{{ m.daily_limit }} / {{ m.sent_today }}</dd>
          <dt>Last successful test</dt><dd>{{ fmtDate(m.last_success_test_at) }}</dd>
          <dt>IMAP sign-in</dt>
          <dd>
            <div class="row wrap">
              <Pill v-if="m.imap_status === 'ok' || m.imap_status === 'failed'" :value="m.imap_status" />
              <Pill v-else value="unknown" label="not tested" />
              <span v-if="m.last_imap_test_at" class="muted small" :title="fmtDate(m.last_imap_test_at)">tested {{ fmtAgo(m.last_imap_test_at) }}</span>
            </div>
            <div v-if="m.imap_status === 'failed' && m.last_imap_error" class="small" style="color: var(--bad); margin-top: 4px">{{ m.last_imap_error }}</div>
          </dd>
          <dt>Created</dt><dd>{{ fmtDate(m.created_at) }}</dd>
          <template v-if="m.paused_reason"><dt>Paused reason</dt><dd>{{ m.paused_reason }}</dd></template>
        </dl>
        <div class="row wrap">
          <button v-if="can('operator')" class="btn sm" @click="retry"><Icon name="refresh" />Retry / re-verify</button>
          <button v-if="can('operator') && m.status !== 'paused' && m.status !== 'disabled'" class="btn sm" @click="pause"><Icon name="pause" />Pause</button>
          <button v-if="can('operator') && (m.status === 'paused' || m.status === 'disabled')" class="btn sm" @click="resume"><Icon name="play" />Resume</button>
          <button v-if="can('admin') && m.status !== 'disabled'" class="btn sm danger" @click="disable">Disable</button>
        </div>
        <div class="section-title">Sent per day</div>
        <MailboxesVolumeChart :id="m.id" />
        <div class="section-title">Forwarding</div>
        <MailboxesForwarding :m="m" @changed="after" />
        <template v-if="can('admin')">
          <div class="section-title">Rotate credential</div>
          <div class="row"><input v-model="pw" class="input" type="password" autocomplete="new-password" placeholder="New SMTP password" style="flex: 1">
            <button class="btn sm" :disabled="!pw || busy" @click="replacePw">Replace</button></div>
          <div class="muted small">Change the password on the mail server first, then store it here. The old ciphertext is overwritten.</div>
          <div class="section-title">Safe test email</div>
          <div v-if="recipients.data.value?.length" class="row">
            <select v-model="rcpt" class="select" style="flex: 1"><option value="">Authorized test recipient…</option><option v-for="r in recipients.data.value" :key="r">{{ r }}</option></select>
            <button class="btn sm" :disabled="!rcpt || busy" @click="sendTest">Send test</button>
          </div>
          <Notice v-else>No authorized test recipients are set on the server, so test sends are off.</Notice>
        </template>
      </div>

      <template v-if="tab === 'tests'">
        <div v-if="m.tests.length" class="stack" style="gap: 8px">
          <Notice tone="plain">Each test records connect, TLS and authentication separately. Acceptance means the SMTP server took the message; it is not delivery or inbox placement.</Notice>
          <div v-for="t in m.tests" :key="t.id" class="dns-rec">
            <div class="row wrap"><span class="tag">{{ t.kind }}</span><Pill :value="t.connected ? 'ok' : 'failed'" :label="t.connected ? 'connected' : 'no connect'" /><Pill :value="t.tls" :label="`TLS ${t.tls.replace('_', ' ')}`" /><Pill :value="t.auth" :label="`auth ${t.auth.replace('_', ' ')}`" />
              <Pill v-if="t.message_accepted !== null" :value="t.message_accepted ? 'ok' : 'failed'" :label="t.message_accepted ? 'accepted' : 'not accepted'" />
              <span class="spacer" /><span class="muted small">{{ t.duration_ms }} ms · {{ fmtAgo(t.created_at) }}</span></div>
            <div v-if="t.tls_detail" class="muted small" style="margin-top: 6px">{{ t.tls_detail }}</div>
            <div v-if="t.error" class="small" style="color: var(--bad); margin-top: 6px">{{ t.stage_failed }}: {{ t.error }}</div>
            <code v-if="t.smtp_response" class="code" style="margin-top: 6px">{{ t.smtp_response.split('\n').slice(-1)[0] }}</code>
          </div>
        </div>
        <Empty v-else title="No tests yet" />
      </template>

      <template v-if="tab === 'jobs'">
        <div v-if="m.jobs.length" class="stack" style="gap: 8px">
          <div v-for="j in m.jobs" :key="j.id" class="dns-rec">
            <div class="row"><span class="tag">{{ j.mode }}</span><Pill :value="j.status" /><span class="muted small">step {{ j.step }} · attempts {{ j.attempts }}</span><span class="spacer" /><span class="muted small">{{ fmtAgo(j.created_at) }}</span></div>
            <div v-if="j.last_error" class="small" style="color: var(--bad); margin-top: 6px">{{ j.last_error }}</div>
            <ol class="small" style="margin: 8px 0 0; padding-left: 18px"><li v-for="(s, i) in j.steps_log" :key="i" :style="{ color: s.ok ? undefined : 'var(--bad)' }"><b>{{ s.step }}</b>{{ s.detail ? `: ${s.detail}` : '' }}</li></ol>
          </div>
        </div>
        <Empty v-else title="No provisioning jobs" />
      </template>

      <div v-if="tab === 'edit' && edit" class="stack">
        <div class="grid g-2">
          <Field label="Daily sending limit"><input v-model.number="edit.dailyLimit" class="input" type="number"></Field>
          <Field label="SMTP username"><input v-model="edit.smtpUsername" class="input"></Field>
          <Field label="SMTP host"><input v-model="edit.smtpHost" class="input"></Field>
          <div class="grid g-2">
            <Field label="Port"><input v-model.number="edit.smtpPort" class="input" type="number"></Field>
            <Field label="Encryption"><select v-model="edit.smtpSecurity" class="select"><option value="starttls">STARTTLS</option><option value="ssl">SSL/TLS</option></select></Field>
          </div>
          <Field label="First name"><input v-model="edit.firstName" class="input"></Field>
          <Field label="Last name"><input v-model="edit.lastName" class="input"></Field>
        </div>
        <Notice>Changing SMTP settings resets the auth status to unknown until the next test.</Notice>
        <div class="row"><button class="btn primary sm" :disabled="busy" @click="save">Save</button></div>
      </div>
    </template>
  </Drawer>
</template>
