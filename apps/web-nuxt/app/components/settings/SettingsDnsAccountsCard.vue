<script setup lang="ts">
/** Settings → DNS accounts (Cloudflare, GoDaddy, DigitalOcean, Porkbun). Writes stay off until an owner turns them on. */
type Catalog = { api: Array<{ kind: string; label: string; liveTested: boolean; fields: Array<{ key: string; label: string; hint?: string }> }> };
const { me, can } = useAuth();
const list = useQuery<any[]>('/api/dns-accounts');
const cat = useQuery<Catalog>('/api/dns/providers');
const adding = ref(false);
const v = reactive<{ name: string; kind: string; credentials: Record<string, string> }>({ name: '', kind: 'cloudflare', credentials: {} });
const { run, busy } = useAction();
const kinds = computed(() => cat.data.value?.api ?? []);
const kind = computed(() => kinds.value.find((k) => k.kind === v.kind));
const label = (k: string) => kinds.value.find((x) => x.kind === k)?.label ?? k;
const complete = computed(() => !!v.name && !!kind.value && kind.value.fields.every((f) => (v.credentials[f.key] ?? '').trim().length >= 8));
watch(() => v.kind, () => { v.credentials = {}; });
const add = () => run(() => api('/api/dns-accounts', { method: 'POST', body: { name: v.name, kind: v.kind, credentials: v.credentials } }), 'Account added (read-only)')
  .then((r) => { if (r) { v.name = ''; v.credentials = {}; adding.value = false; list.reload(); } });
function enable(a: any) {
  if (!confirm(`Allow approved DNS changes to be written to this ${label(a.kind)} account? Every change still needs explicit approval and is logged.`)) return;
  run(() => api(`/api/dns-accounts/${a.id}/writes`, { method: 'POST', body: { allow: true } }), 'DNS writes enabled').then(list.reload);
}
const disableWrites = (a: any) => run(() => api(`/api/dns-accounts/${a.id}/writes`, { method: 'POST', body: { allow: false } }), 'DNS writes disabled').then(list.reload);
const verify = (a: any) => run(() => api<any>(`/api/dns-accounts/${a.id}/verify`, { method: 'POST' }), (r: any) => r.ok ? `Credentials accepted: ${r.status}` : `Check failed: ${r.error}`).then(list.reload);
const setCred = (key: string, e: Event) => { v.credentials = { ...v.credentials, [key]: (e.target as HTMLInputElement).value }; };
</script>

<template>
  <div class="card" data-stagger>
    <div class="card-h"><Icon name="globe" /><h3>DNS accounts</h3><span class="spacer" /><span class="muted small">used by DNS → Detect &amp; link</span>
      <button v-if="can('admin')" class="btn sm primary" @click="adding = true"><Icon name="plus" />Add account</button></div>
    <div v-if="list.data.value?.length" class="table-wrap">
      <table class="t">
        <thead><tr><th>Name</th><th>Provider</th><th>Credentials</th><th>Domains</th><th>Writes</th><th /></tr></thead>
        <tbody>
          <tr v-for="a in list.data.value" :key="a.id">
            <td>{{ a.name }}</td><td>{{ label(a.kind) }}</td>
            <td class="small"><Pill v-if="a.last_verified_at" :value="a.last_verify_ok ? 'ok' : 'failed'" :label="a.last_verify_ok ? 'verified' : 'invalid'" /><span v-else class="muted">not verified</span> <span class="muted">{{ a.last_verify_message ?? '' }} {{ a.last_verified_at ? fmtAgo(a.last_verified_at) : '' }}</span></td>
            <td>{{ a.domains }}</td>
            <td><Pill :value="a.allow_writes ? 'warning' : 'disabled'" :label="a.allow_writes ? 'enabled' : 'read-only'" /></td>
            <td class="nowrap">
              <button v-if="can('operator')" class="btn sm" :disabled="busy" @click="verify(a)"><Icon name="zap" />Verify</button>
              <button v-if="a.allow_writes && can('admin')" class="btn sm ghost" @click="disableWrites(a)">Disable writes</button>
              <button v-if="!a.allow_writes && me.role === 'owner'" class="btn sm danger" @click="enable(a)">Enable writes</button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <Empty v-else title="No DNS accounts">Add an API account for each DNS host you use. Domains are matched to accounts automatically from their nameservers.</Empty>
    <Modal :open="adding" title="Add DNS account" @close="adding = false">
      <Field label="DNS provider"><select v-model="v.kind" class="select"><option v-for="k in kinds" :key="k.kind" :value="k.kind">{{ k.label }}</option></select></Field>
      <Field label="Name"><input v-model="v.name" class="input" :placeholder="`${kind?.label ?? 'Provider'}: sending domains`"></Field>
      <Field v-for="fld in kind?.fields ?? []" :key="fld.key" :label="fld.label" :hint="`${fld.hint ? `${fld.hint}. ` : ''}Encrypted and write-only.`">
        <input class="input" type="password" autocomplete="off" :value="v.credentials[fld.key] ?? ''" @input="setCred(fld.key, $event)">
      </Field>
      <Notice v-if="kind && !kind.liveTested" tone="warn">The {{ kind.label }} adapter follows the provider's API documentation and is covered by tests, but has not run against a real account yet. Use Verify first and review the first plan carefully.</Notice>
      <Notice>New accounts start read-only. Linking and plans only read; an owner must enable writes before any change is applied.</Notice>
      <template #footer>
        <button class="btn" @click="adding = false">Cancel</button>
        <button class="btn primary" :disabled="busy || !complete" @click="add">Add</button>
      </template>
    </Modal>
  </div>
</template>
