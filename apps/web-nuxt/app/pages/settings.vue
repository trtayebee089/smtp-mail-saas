<script setup lang="ts">
const { me, can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const sys = useQuery<any>('/api/system');
const users = useQuery<any[]>(() => (can('admin') ? '/api/users' : null));
const tokens = useQuery<any[]>(() => (can('admin') ? '/api/api-tokens' : null));
const newUser = ref<any>(null);
const newToken = ref<any>(null);
const shownToken = ref<string | null>(null);
const { run, busy } = useAction();
usePageEnter(root, () => !!sys.data.value);
const roles = computed(() => (me.value.role === 'owner' ? ['viewer', 'operator', 'admin', 'owner'] : ['viewer', 'operator']));
const tokenRoles = computed(() => (me.value.role === 'owner' ? ['viewer', 'operator', 'admin'] : ['viewer', 'operator']));

const canToggle = (u: any) => u.id !== me.value.id && (me.value.role === 'owner' || !['admin', 'owner'].includes(u.role));
const toggleUser = (u: any) => run(() => api(`/api/users/${u.id}`, { method: 'PATCH', body: { disabled: !u.disabled_at } }), u.disabled_at ? 'User enabled' : 'User disabled').then(users.reload);
function revoke(t: any) {
  if (!confirm(`Revoke ${t.name}?`)) return;
  run(() => api(`/api/api-tokens/${t.id}`, { method: 'DELETE' }), 'Token revoked').then(tokens.reload);
}
const createUser = () => run(() => api('/api/users', { method: 'POST', body: newUser.value }), 'User created').then((r) => { if (r) { newUser.value = null; users.reload(); } });
const createToken = () => run(() => api<any>('/api/api-tokens', { method: 'POST', body: newToken.value })).then((r) => { if (r) { shownToken.value = r.token; newToken.value = null; tokens.reload(); } });
const copyToken = () => navigator.clipboard?.writeText(shownToken.value ?? '');
</script>

<template>
  <div ref="root" class="page stack" style="gap: 18px">
    <PageHero icon="gear" title="Team and system settings" text="Manage who can sign in, API tokens and the tools this panel is connected to." />
    <div class="grid g-2">
      <div class="card" data-stagger>
        <div class="card-h"><Icon name="gear" /><h3>System configuration</h3><span class="spacer" /><span class="muted small">read-only · set via environment</span></div>
        <div class="card-b">
          <dl v-if="sys.data.value" class="kv">
            <dt>Provisioning</dt><dd>concurrency {{ sys.data.value.provisioning.concurrency }} · {{ sys.data.value.provisioning.ratePerMinute }}/min · {{ sys.data.value.provisioning.maxAttempts }} attempts · async timeout {{ sys.data.value.provisioning.asyncTimeoutMinutes }} min</dd>
            <dt>Required DNS for Active</dt><dd>{{ sys.data.value.requiredDnsChecks.map((c: string) => c.toUpperCase()).join(', ') }}</dd>
            <dt>SMTP probe</dt><dd>connect {{ sys.data.value.smtp.connectTimeoutMs }} ms · auth {{ sys.data.value.smtp.authTimeoutMs }} ms · {{ sys.data.value.smtp.testConcurrency }} parallel tests</dd>
            <dt>DNS checks</dt><dd>resolvers {{ sys.data.value.dns.resolvers.join(', ') }} · every {{ sys.data.value.dns.intervalMinutes }} min</dd>
            <dt>Test recipients</dt><dd>{{ sys.data.value.authorizedTestRecipients }} authorized</dd>
          </dl>
        </div>
      </div>
      <div class="card" data-stagger>
        <div class="card-h"><Icon name="shield" /><h3>Security model</h3></div>
        <div class="card-b small stack" style="gap: 6px">
          <div>• SMTP passwords and provider secrets are encrypted with AES-256-GCM, bound to their row. The encryption keys can be rotated without downtime.</div>
          <div>• Sessions use httpOnly, SameSite=Strict cookies plus a CSRF token on every write.</div>
          <div>• Roles: viewer (read), operator (provision, test, pause), admin (providers, secrets, disable, users), owner (admins).</div>
          <div>• Every sensitive operation is written to the activity log with secrets redacted.</div>
        </div>
      </div>
    </div>

    <template v-if="can('admin')">
      <div class="card" data-stagger>
        <div class="card-h"><h3>Administrators</h3><span class="spacer" /><button class="btn sm primary" @click="newUser = { email: '', name: '', role: 'operator', password: '' }"><Icon name="plus" />Add user</button></div>
        <div class="table-wrap">
          <table class="t">
            <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last login</th><th /></tr></thead>
            <tbody>
              <tr v-for="u in users.data.value ?? []" :key="u.id">
                <td>{{ u.name }}</td><td class="mono">{{ u.email }}</td><td><span class="tag">{{ u.role }}</span></td><td><Pill :value="u.disabled_at ? 'disabled' : 'active'" /></td><td class="muted">{{ fmtAgo(u.last_login_at) }}</td>
                <td><button v-if="canToggle(u)" class="btn sm ghost" @click="toggleUser(u)">{{ u.disabled_at ? 'Enable' : 'Disable' }}</button></td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>

      <SettingsDnsAccountsCard />
      <SettingsToolAccountsCard />

      <div class="card" data-stagger>
        <div class="card-h"><Icon name="key" /><h3>API tokens (internal campaign tools)</h3><span class="spacer" /><button class="btn sm primary" @click="newToken = { name: '', role: 'operator' }"><Icon name="plus" />Create token</button></div>
        <div class="table-wrap">
          <table class="t">
            <thead><tr><th>Name</th><th>Prefix</th><th>Role</th><th>Last used</th><th>Status</th><th /></tr></thead>
            <tbody>
              <tr v-for="t in tokens.data.value ?? []" :key="t.id">
                <td>{{ t.name }}</td><td class="mono">{{ t.token_prefix }}…</td><td><span class="tag">{{ t.role }}</span></td><td class="muted">{{ fmtAgo(t.last_used_at) }}</td><td><Pill :value="t.revoked_at ? 'disabled' : 'active'" :label="t.revoked_at ? 'revoked' : 'active'" /></td>
                <td><button v-if="!t.revoked_at" class="btn sm danger" @click="revoke(t)">Revoke</button></td>
              </tr>
            </tbody>
          </table>
        </div>
        <div class="card-b"><Notice tone="plain">Send tokens as <span class="mono">Authorization: Bearer mi_…</span>. Bearer requests skip CSRF but follow the token's role. Only a SHA-256 hash is stored.</Notice></div>
      </div>
    </template>

    <Modal :open="!!newUser" title="Add administrator" @close="newUser = null">
      <div v-if="newUser" class="grid g-2">
        <Field label="Name"><input v-model="newUser.name" class="input"></Field>
        <Field label="Email"><input v-model="newUser.email" class="input" type="email"></Field>
        <Field label="Role"><select v-model="newUser.role" class="select"><option v-for="r in roles" :key="r">{{ r }}</option></select></Field>
        <Field label="Initial password" hint="At least 12 characters"><input v-model="newUser.password" class="input" type="password" autocomplete="new-password"></Field>
      </div>
      <template #footer>
        <button class="btn" @click="newUser = null">Cancel</button>
        <button class="btn primary" :disabled="busy" @click="createUser">Create</button>
      </template>
    </Modal>
    <Modal :open="!!newToken" title="Create API token" @close="newToken = null">
      <div v-if="newToken" class="grid g-2">
        <Field label="Name"><input v-model="newToken.name" class="input" placeholder="campaign-runner"></Field>
        <Field label="Role"><select v-model="newToken.role" class="select"><option v-for="r in tokenRoles" :key="r">{{ r }}</option></select></Field>
      </div>
      <template #footer>
        <button class="btn" @click="newToken = null">Cancel</button>
        <button class="btn primary" :disabled="busy || !newToken?.name" @click="createToken">Create</button>
      </template>
    </Modal>
    <Modal :open="!!shownToken" title="Token created" @close="shownToken = null">
      <Notice tone="warn">This token is shown only once. Store it in your secrets manager now.</Notice>
      <code class="code">{{ shownToken }}</code>
      <button class="btn sm" @click="copyToken">Copy</button>
      <template #footer>
        <button class="btn primary" @click="shownToken = null">I have stored it</button>
      </template>
    </Modal>
  </div>
</template>
