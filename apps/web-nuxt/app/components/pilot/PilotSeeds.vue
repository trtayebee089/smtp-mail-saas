<script setup lang="ts">
/** Pilot → seed inboxes: our own mailboxes at the receiving providers, read over IMAP. The password is write-only. */
const { can } = useAuth();
const list = useQuery<any[]>('/api/pilot/seeds');
const adding = ref(false);
const blank = () => ({ email: '', providerLabel: 'gmail', imapHost: 'imap.gmail.com', imapPort: 993 as number | string, imapUsername: '', password: '', spamFolders: '' });
const v = ref(blank());
const checks = ref<Record<string, any>>({});
const { run, busy } = useAction();
const LABELS = ['gmail', 'outlook', 'yahoo', 'other'];
const PRESET: Record<string, string> = { gmail: 'imap.gmail.com', outlook: 'outlook.office365.com', yahoo: 'imap.mail.yahoo.com', other: '' };
// Picking a provider fills in its IMAP host; "other" keeps what is typed.
watch(() => v.value.providerLabel, (label) => { v.value.imapHost = PRESET[label] || v.value.imapHost; });

function test(s: any) {
  run(() => api<any>(`/api/pilot/seeds/${s.id}/check`, { method: 'POST' }), (r: any) => (r.ok ? `Connected · spam folders: ${r.spamFolders.join(', ') || 'none'}` : `Failed: ${r.error}`))
    .then((r) => { if (r) checks.value = { ...checks.value, [s.id]: r }; list.reload(); });
}
function toggle(s: any) {
  run(() => api(`/api/pilot/seeds/${s.id}`, { method: 'PATCH', body: { enabled: !s.enabled } }), s.enabled ? 'Disabled' : 'Enabled').then(() => list.reload());
}
function add() {
  run(() => api('/api/pilot/seeds', { method: 'POST', body: { ...v.value, imapPort: Number(v.value.imapPort), imapUsername: v.value.imapUsername || null, spamFolders: v.value.spamFolders.split(',').map((x) => x.trim()).filter(Boolean) } }), 'Seed inbox added')
    .then((r) => { if (r) { v.value = blank(); adding.value = false; list.reload(); } });
}
</script>

<template>
  <div class="stack" style="gap: 16px">
    <div class="row" data-stagger>
      <Notice tone="plain">Seed inboxes are mailboxes we own at the big receiving providers. Use app passwords where the provider requires them. They are read over IMAP only (BODY.PEEK); nothing is moved, deleted or marked as read. Credentials are encrypted and write-only.</Notice>
      <button v-if="can('admin')" class="btn primary" style="flex: none" @click="adding = true"><Icon name="plus" />Add seed inbox</button>
    </div>
    <div class="card" data-stagger>
      <Notice v-if="!list.data.value && list.error.value" tone="bad">{{ list.error.value }}</Notice>
      <div v-else-if="list.data.value?.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>Seed</th><th>Provider</th><th>IMAP</th><th>Spam folders</th><th>Last check</th><th /></tr></thead>
          <tbody>
            <tr v-for="s in list.data.value" :key="s.id">
              <td class="mono">{{ s.email }}<template v-if="!s.enabled">&nbsp;<Pill value="disabled" /></template></td><td><span class="tag">{{ s.provider_label }}</span></td><td class="mono small">{{ s.imap_host }}:{{ s.imap_port }}</td>
              <td class="small">
                <template v-if="checks[s.id]?.ok"><template v-if="checks[s.id].spamFolders.length">{{ checks[s.id].spamFolders.join(', ') }}</template><span v-else style="color: var(--warn)">none detected</span></template>
                <template v-else-if="s.spam_folders.length">{{ s.spam_folders.join(', ') }}</template>
                <span v-else class="muted">auto (\Junk)</span>
              </td>
              <td class="small"><span v-if="s.last_error" style="color: var(--bad)">{{ s.last_error }}</span><span v-else class="muted">{{ fmtAgo(s.last_checked_at) }}</span></td>
              <td class="nowrap">
                <button v-if="can('operator')" class="btn sm" :disabled="busy" @click="test(s)"><Icon name="zap" />Test</button>
                <button v-if="can('admin')" class="btn sm ghost" @click="toggle(s)">{{ s.enabled ? 'Disable' : 'Enable' }}</button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <Empty v-else-if="list.data.value" title="No seed inboxes yet">Add at least one each at Gmail, Outlook and Yahoo to measure placement at the providers that matter.</Empty>
    </div>

    <Modal :open="adding" title="Add seed inbox" @close="adding = false">
      <div class="grid g-2">
        <Field label="Email"><input v-model="v.email" class="input"></Field>
        <Field label="Provider"><select v-model="v.providerLabel" class="select"><option v-for="x in LABELS" :key="x">{{ x }}</option></select></Field>
        <Field label="IMAP host"><input v-model="v.imapHost" class="input"></Field>
        <Field label="IMAP port"><input v-model="v.imapPort" class="input" type="number"></Field>
        <Field label="Username" hint="Defaults to the email"><input v-model="v.imapUsername" class="input"></Field>
        <Field label="Password / app password" hint="Encrypted; never shown again"><input v-model="v.password" class="input" type="password" autocomplete="new-password"></Field>
      </div>
      <Field label="Extra spam folder names (optional)" hint="Comma separated. The \Junk special-use folder and common names like [Gmail]/Spam, Junk and Bulk are detected automatically."><input v-model="v.spamFolders" class="input"></Field>
      <template #footer>
        <button class="btn" @click="adding = false">Cancel</button>
        <button class="btn primary" :disabled="busy || !v.email || !v.password || !v.imapHost" @click="add">Add</button>
      </template>
    </Modal>
  </div>
</template>
