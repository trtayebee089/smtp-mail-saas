<script setup lang="ts">
/** Probed 2026-11-28: answers /v1/user/stats with 401 + `www-authenticate: Bearer`. Still confirmed only by a health check with a real token. */
const MAILDOSO_API = 'https://api.maildoso.com';
const blank = () => ({
  id: undefined as string | undefined,
  name: '', kind: 'manual', baseUrl: '', allowCreate: false, usersTable: '', domainsTable: '', mailHostname: '', mxPort: '',
  smtpHost: '', smtpPort: '587', smtpSecurity: 'starttls', imapHost: '', imapPort: '993', connectTimeoutMs: '10000', authTimeoutMs: '10000',
  defaultDailyLimit: '30', domainDailyLimit: '', maxMailboxesPerDomain: '10', expectedMx: '', spfInclude: '', dkimSelectors: '',
});
type Form = ReturnType<typeof blank>;

const { can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const list = useQuery<any[]>('/api/providers');
const kinds = useQuery<any[]>('/api/provider-kinds');
const cap = useQuery<any>('/api/capacity');
const form = ref<Form | null>(null);
const secretFor = ref<any>(null);
const secret = ref('');
const syncFor = ref<any>(null);
const { run, busy } = useAction();
usePageEnter(root, () => !!list.data.value);

const toForm = (p: any): Form => ({
  id: p.id, name: p.name, kind: p.kind, baseUrl: p.config?.baseUrl ?? '', allowCreate: !!p.config?.allowCreate, usersTable: p.config?.usersTable ?? '', domainsTable: p.config?.domainsTable ?? '',
  mailHostname: p.config?.mailHostname ?? '', mxPort: p.config?.mxPort != null ? String(p.config.mxPort) : '',
  smtpHost: p.smtp_host ?? '', smtpPort: String(p.smtp_port ?? ''), smtpSecurity: p.smtp_security ?? 'starttls', imapHost: p.imap_host ?? '', imapPort: String(p.imap_port ?? ''),
  connectTimeoutMs: String(p.connect_timeout_ms), authTimeoutMs: String(p.auth_timeout_ms), defaultDailyLimit: String(p.default_daily_limit), domainDailyLimit: p.domain_daily_limit != null ? String(p.domain_daily_limit) : '',
  maxMailboxesPerDomain: String(p.max_mailboxes_per_domain), expectedMx: (p.expected_mx ?? []).join(', '), spfInclude: p.spf_include ?? '', dkimSelectors: (p.dkim_selectors ?? []).join(', '),
});
function save() {
  const f = form.value!;
  const num = (v: string) => (v === '' ? null : Number(v));
  const csv = (v: string) => v.split(/[\s,]+/).map((s) => s.trim()).filter(Boolean);
  const config = f.kind === 'maildoso' ? { baseUrl: f.baseUrl || null, allowCreate: f.allowCreate }
    : f.kind === 'dovecot_sql' ? { ...(f.usersTable && { usersTable: f.usersTable }), ...(f.domainsTable && { domainsTable: f.domainsTable }), ...(f.mailHostname && { mailHostname: f.mailHostname }), ...(f.mxPort && { mxPort: Number(f.mxPort) }) } : {};
  const body = {
    name: f.name, ...(f.id ? {} : { kind: f.kind }), config, smtpHost: f.smtpHost || null, smtpPort: num(f.smtpPort), smtpSecurity: f.smtpSecurity || null,
    imapHost: f.imapHost || null, imapPort: num(f.imapPort), connectTimeoutMs: num(f.connectTimeoutMs) ?? undefined, authTimeoutMs: num(f.authTimeoutMs) ?? undefined,
    defaultDailyLimit: num(f.defaultDailyLimit) ?? undefined, domainDailyLimit: num(f.domainDailyLimit), maxMailboxesPerDomain: num(f.maxMailboxesPerDomain) ?? undefined,
    expectedMx: csv(f.expectedMx), spfInclude: f.spfInclude || null, dkimSelectors: csv(f.dkimSelectors),
  };
  run(() => api(f.id ? `/api/providers/${f.id}` : '/api/providers', { method: f.id ? 'PATCH' : 'POST', body }), 'Provider saved').then((r) => { if (r) { form.value = null; list.reload(); } });
}
const health = (p: any) => run(() => api(`/api/providers/${p.id}/health`, { method: 'POST' }), (r: any) => `${r.ok ? 'Healthy' : 'Unhealthy'}: ${r.message}`).then(list.reload);
const serverCheck = (p: any) => run(() => api(`/api/providers/${p.id}/server-check`, { method: 'POST' }),
  (r: any) => r.ready ? 'Server check passed: no failing checks' : `Server check: ${r.checks.filter((c: any) => c.status === 'fail').length} failing check(s)`).then(list.reload);
function openSecret(p: any) { secret.value = ''; secretFor.value = p; }
const storeSecret = () => run(() => api(`/api/providers/${secretFor.value.id}/secret`, { method: 'PUT', body: { secret: secret.value } }), 'Secret stored (encrypted)')
  .then((r) => { if (r) { secret.value = ''; secretFor.value = null; list.reload(); } });
const makeDefault = (p: any) => run(() => api(`/api/providers/${p.id}`, { method: 'PATCH', body: { isDefault: true } }), `${p.name} is now the default for new domains`).then(list.reload);
const capFor = (id: string) => cap.data.value?.providers.find((x: any) => x.id === id);
const enabledCaps = (p: any) => Object.entries(p.capabilities).filter(([, v]) => v).map(([k]) => k);
const kindDescription = computed(() => kinds.data.value?.find((k) => k.kind === form.value?.kind)?.description);
</script>

<template>
  <div ref="root" class="page stack" style="gap: 18px">
    <PageHero icon="server" title="Mail servers" text="The servers that host the mailboxes. Only the platform owner can see and change them." />
    <div class="row" data-stagger>
      <div class="muted small">Where mailboxes are created. Only the platform owner sees this page: users add domains and mailboxes, and new domains go to the <b>default</b> server unless their MX already points at another one.</div>
      <span class="spacer" />
      <button v-if="can('owner')" class="btn primary" @click="form = blank()"><Icon name="plus" />Add provider</button>
    </div>
    <div v-if="list.data.value?.length === 0" class="card" data-stagger><Empty title="No providers configured">Start with a <b>Manual</b> provider for the existing Maildoso mailboxes, then add the Maildoso API once the base URL and token are confirmed.</Empty></div>
    <div class="grid g-2">
      <div v-for="p in list.data.value ?? []" :key="p.id" class="card" data-stagger>
        <div class="card-h">
          <Icon name="server" /><h3>{{ p.name }}</h3><span class="tag">{{ p.kind }}</span><Pill v-if="p.is_default" value="ok" label="default" /><Pill v-if="!p.enabled" value="disabled" />
          <span class="spacer" />
          <Pill v-if="p.last_health_at" :value="p.last_health_ok ? 'ok' : 'failed'" :label="p.last_health_ok ? 'healthy' : 'unhealthy'" />
        </div>
        <div class="card-b stack">
          <dl class="kv">
            <dt>SMTP defaults</dt><dd class="mono">{{ p.smtp_host ? `${p.smtp_host}:${p.smtp_port} · ${p.smtp_security}` : '—' }}</dd>
            <dt>Limits</dt><dd>{{ p.default_daily_limit }}/mailbox/day{{ p.domain_daily_limit ? ` · ${p.domain_daily_limit}/domain/day` : '' }} · max {{ p.max_mailboxes_per_domain }} mailboxes/domain</dd>
            <dt>Timeouts</dt><dd>connect {{ p.connect_timeout_ms }} ms · auth {{ p.auth_timeout_ms }} ms</dd>
            <dt>Expected DNS</dt><dd class="small">MX {{ p.expected_mx?.join(', ') || '—' }} · SPF {{ p.spf_include ?? '—' }} · DKIM {{ p.dkim_selectors?.join(', ') || '—' }}</dd>
            <dt>Inventory</dt><dd>{{ capFor(p.id) ? `${capFor(p.id).domains} domains · ${capFor(p.id).mailboxes} mailboxes (${capFor(p.id).active} active) · ${capFor(p.id).daily_send_capacity}/day capacity` : `${p.domain_count} domains · ${p.mailbox_count} mailboxes` }}</dd>
            <dt>Secret</dt><dd><template v-if="p.kind === 'manual'">not applicable</template><span v-else-if="p.has_secret" class="row"><Icon name="key" :size="14" />configured (write-only)</span><span v-else style="color: var(--warn)">not set</span></dd>
            <dt>Capabilities</dt><dd class="row wrap"><span v-for="k in enabledCaps(p)" :key="k" class="tag">{{ k }}</span></dd>
          </dl>
          <Notice v-if="p.create_blocked_reason" :tone="p.kind === 'manual' ? 'plain' : 'warn'"><b>Provisioning:</b> {{ p.create_blocked_reason }}</Notice>
          <Notice v-else tone="info">Provisioning through this provider is enabled.</Notice>
          <div v-if="p.last_health_message" class="muted small">Last health check {{ fmtAgo(p.last_health_at) }}: {{ p.last_health_message }}</div>
          <ProvidersServerCheck v-if="p.kind === 'dovecot_sql'" :p="p" :can-run="can('owner')" :busy="busy" @run="serverCheck(p)" />
          <ProvidersSendingIps v-if="p.kind === 'dovecot_sql' && can('owner')" :p="p" />
          <div class="row wrap">
            <button v-if="can('operator')" class="btn sm" :disabled="busy" @click="health(p)"><Icon name="zap" />Health check</button>
            <button v-if="can('owner') && !p.is_default && p.enabled" class="btn sm" :disabled="busy" @click="makeDefault(p)"><Icon name="flag" />Make default</button>
            <button v-if="can('owner')" class="btn sm" @click="form = toForm(p)">Edit</button>
            <button v-if="can('owner') && p.kind !== 'manual'" class="btn sm" @click="openSecret(p)"><Icon name="key" />{{ p.has_secret ? 'Rotate secret' : 'Set secret' }}</button>
            <button v-if="can('owner') && p.capabilities.listMailboxes" class="btn sm" :disabled="busy || !p.has_secret" :title="p.has_secret ? undefined : 'Set the API token first'" @click="syncFor = p"><Icon name="download" />Import inventory…</button>
          </div>
        </div>
      </div>
    </div>

    <Modal :open="!!form" wide :title="form?.id ? `Edit ${form.name}` : 'Add provider'" @close="form = null">
      <template v-if="form">
        <div class="grid g-2">
          <Field label="Name"><input v-model="form.name" class="input" placeholder="Maildoso (existing)"></Field>
          <Field label="Adapter"><select v-model="form.kind" class="select" :disabled="!!form.id"><option v-for="k in kinds.data.value ?? []" :key="k.kind" :value="k.kind">{{ k.label }}</option></select></Field>
        </div>
        <Notice tone="plain">{{ kindDescription }}</Notice>
        <div v-if="form.kind === 'maildoso'" class="grid g-2">
          <Field label="API base URL">
            <input v-model="form.baseUrl" class="input" :placeholder="MAILDOSO_API">
            <template #hint>Maildoso's OpenAPI spec doesn't state it. <code>{{ MAILDOSO_API }}</code> answers with Bearer auth. <b>Health check</b> confirms it once the token is set.<template v-if="form.baseUrl !== MAILDOSO_API"> <button type="button" class="link" @click="form.baseUrl = MAILDOSO_API">Use it</button></template></template>
          </Field>
          <Field label="Mailbox creation" hint="Uses paid Maildoso plan quota. Off = lookup and sync only."><label class="check" style="height: 34px"><input v-model="form.allowCreate" type="checkbox">Allow creating mailboxes via API</label></Field>
        </div>
        <div v-if="form.kind === 'dovecot_sql'" class="grid g-2">
          <Field label="Users table" hint="Default mail_users"><input v-model="form.usersTable" class="input"></Field>
          <Field label="Domains table" hint="Default mail_domains"><input v-model="form.domainsTable" class="input"></Field>
          <Field label="Server hostname" hint="FQDN in the SMTP banner and certificate; must match the IP's PTR"><input v-model="form.mailHostname" class="input" placeholder="mail1.example.com"></Field>
          <Field label="Inbound MX port" hint="Default 25"><input v-model="form.mxPort" class="input" type="number" placeholder="25"></Field>
        </div>
        <div class="section-title" style="margin: 4px 0 0">SMTP / IMAP defaults</div>
        <div class="grid g-3">
          <Field label="SMTP host"><input v-model="form.smtpHost" class="input"></Field>
          <Field label="SMTP port"><input v-model="form.smtpPort" class="input" type="number"></Field>
          <Field label="Encryption"><select v-model="form.smtpSecurity" class="select"><option value="starttls">STARTTLS (587)</option><option value="ssl">SSL/TLS (465)</option></select></Field>
          <Field label="IMAP host"><input v-model="form.imapHost" class="input"></Field>
          <Field label="IMAP port"><input v-model="form.imapPort" class="input" type="number"></Field>
          <div class="grid g-2">
            <Field label="Connect ms"><input v-model="form.connectTimeoutMs" class="input" type="number"></Field>
            <Field label="Auth ms"><input v-model="form.authTimeoutMs" class="input" type="number"></Field>
          </div>
        </div>
        <div class="section-title" style="margin: 4px 0 0">Limits</div>
        <div class="grid g-3">
          <Field label="Daily limit per mailbox"><input v-model="form.defaultDailyLimit" class="input" type="number"></Field>
          <Field label="Daily limit per domain" hint="Optional"><input v-model="form.domainDailyLimit" class="input" type="number"></Field>
          <Field label="Max mailboxes per domain"><input v-model="form.maxMailboxesPerDomain" class="input" type="number"></Field>
        </div>
        <div class="section-title" style="margin: 4px 0 0">Expected DNS (drives checks and recommendations)</div>
        <div class="grid g-3">
          <Field label="MX hosts" hint="Comma separated"><input v-model="form.expectedMx" class="input"></Field>
          <Field label="SPF include"><input v-model="form.spfInclude" class="input" placeholder="_spf.provider.net"></Field>
          <Field label="DKIM selectors"><input v-model="form.dkimSelectors" class="input"></Field>
        </div>
      </template>
      <template #footer>
        <button class="btn" @click="form = null">Cancel</button>
        <button class="btn primary" :disabled="busy || !form?.name" @click="save">Save</button>
      </template>
    </Modal>

    <Modal :open="!!secretFor" :title="`${secretFor?.has_secret ? 'Rotate' : 'Set'} secret · ${secretFor?.name ?? ''}`" @close="secretFor = null">
      <Field :label="secretFor?.kind === 'dovecot_sql' ? 'Mail-server database URL' : 'API token (Personal Access Token)'" hint="Write-only. Encrypted with AES-256-GCM and never returned by the API.">
        <input v-model="secret" class="input" type="password" autocomplete="off" :placeholder="secretFor?.kind === 'dovecot_sql' ? 'postgres://provisioner:…@mail-db:5432/mailserver' : 'pat_…'">
      </Field>
      <template #footer>
        <button class="btn" @click="secretFor = null">Cancel</button>
        <button class="btn primary" :disabled="busy || secret.length < 8" @click="storeSecret">Store secret</button>
      </template>
    </Modal>
    <ProvidersSyncModal v-if="syncFor" :p="syncFor" @close="syncFor = null" @done="syncFor = null; list.reload(); cap.reload()" />
  </div>
</template>
