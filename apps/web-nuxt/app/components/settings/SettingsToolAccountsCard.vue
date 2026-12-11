<script setup lang="ts">
/** Settings → Sending tools (Instantly, Smartlead). API keys are encrypted; mailboxes are sent from the Mailboxes page. */
const TOOL: Record<string, string> = { instantly: 'Instantly', smartlead: 'Smartlead' };
const { can } = useAuth();
const list = useQuery<any[]>('/api/tool-accounts');
const adding = ref(false);
const v = reactive({ kind: 'instantly', name: '', apiKey: '' });
const { run, busy } = useAction();
const add = () => run(() => api('/api/tool-accounts', { method: 'POST', body: { ...v } }), 'Tool added')
  .then((r) => { if (r) { v.name = ''; v.apiKey = ''; adding.value = false; list.reload(); } });
const verify = (a: any) => run(() => api<any>(`/api/tool-accounts/${a.id}/verify`, { method: 'POST' }), (r: any) => r.ok ? 'API key accepted' : `Check failed: ${r.error}`).then(list.reload);
function remove(a: any) {
  if (!confirm(`Remove ${a.name}? Its API key is deleted here; mailboxes already in ${TOOL[a.kind]} stay there.`)) return;
  run(() => api(`/api/tool-accounts/${a.id}`, { method: 'DELETE' }), 'Tool removed').then(list.reload);
}
</script>

<template>
  <div class="card" data-stagger>
    <div class="card-h"><Icon name="send" /><h3>Sending tools</h3><span class="spacer" /><span class="muted small">Instantly · Smartlead</span>
      <button v-if="can('admin')" class="btn sm primary" @click="adding = true"><Icon name="plus" />Add tool</button></div>
    <div v-if="list.data.value?.length" class="table-wrap">
      <table class="t">
        <thead><tr><th>Name</th><th>Tool</th><th>API key</th><th>Mailboxes sent</th><th /></tr></thead>
        <tbody>
          <tr v-for="a in list.data.value" :key="a.id">
            <td>{{ a.name }}</td><td>{{ TOOL[a.kind] }}</td>
            <td class="small"><Pill v-if="a.last_verified_at" :value="a.last_verify_ok ? 'ok' : 'failed'" :label="a.last_verify_ok ? 'verified' : 'invalid'" /><span v-else class="muted">not verified</span> <span class="muted">{{ a.last_verify_ok === false ? a.last_verify_message : '' }} {{ a.last_verified_at ? fmtAgo(a.last_verified_at) : '' }}</span></td>
            <td>{{ a.mailboxes }}</td>
            <td class="nowrap">
              <button v-if="can('operator')" class="btn sm" :disabled="busy" @click="verify(a)"><Icon name="zap" />Verify</button>
              <button v-if="can('admin')" class="btn sm ghost" @click="remove(a)">Remove</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <Empty v-else title="No sending tools">Add an Instantly or Smartlead API key to send verified mailboxes to them directly, with no passwords in any file.</Empty>
    <Modal :open="adding" title="Add sending tool" @close="adding = false">
      <Field label="Tool"><select v-model="v.kind" class="select"><option value="instantly">Instantly</option><option value="smartlead">Smartlead</option></select></Field>
      <Field label="Name"><input v-model="v.name" class="input" :placeholder="`${TOOL[v.kind]} workspace`"></Field>
      <Field label="API key" :hint="v.kind === 'instantly' ? 'API v2 key with scopes accounts:read and accounts:create. Encrypted and write-only.' : 'Account API key from Smartlead settings. Encrypted and write-only.'">
        <input v-model="v.apiKey" class="input" type="password" autocomplete="off">
      </Field>
      <Notice>Only mailboxes whose login has been verified are sent. The tool's own warm-up is left off; the daily limit sent along is this panel's.</Notice>
      <template #footer>
        <button class="btn" @click="adding = false">Cancel</button>
        <button class="btn primary" :disabled="busy || !v.name || v.apiKey.length < 10" @click="add">Add</button>
      </template>
    </Modal>
  </div>
</template>
