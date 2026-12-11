<script setup lang="ts">
const props = defineProps<{ domain: any }>();
const emit = defineEmits<{ changed: [] }>();
const { can } = useAuth();
const keys = useQuery<any[]>(() => `/api/domains/${props.domain.id}/dkim`);
const selector = ref('');
const { run, busy } = useAction();
function retire(id: string) {
  if (!confirm('Retire this key? Make sure the MTA already signs with a newer selector.')) return;
  run(() => api(`/api/dkim/${id}/retire`, { method: 'POST' }), 'Key retired').then(keys.reload);
}
function generate() {
  run(() => api(`/api/domains/${props.domain.id}/dkim`, { method: 'POST', body: selector.value ? { selector: selector.value } : {} }), 'DKIM key generated. Plan DNS to publish it')
    .then(() => { selector.value = ''; keys.reload(); emit('changed'); });
}
</script>

<template>
  <div class="stack">
    <Notice tone="plain">Only for domains signed by our own MTA. Keys are RSA-2048, and private keys stay encrypted in the vault; export them on the mail server with <span class="mono">npm run dkim:export</span>. For Maildoso domains, use Maildoso's own DKIM.</Notice>
    <template v-if="keys.data.value?.length">
      <div v-for="k in keys.data.value" :key="k.id" class="dns-rec">
        <div class="row"><b class="mono">{{ k.selector }}._domainkey</b><Pill :value="k.status === 'active' ? 'ok' : 'disabled'" :label="k.status" /><span class="muted small">{{ k.bits }}-bit · {{ fmtAgo(k.created_at) }}</span><span class="spacer" />
          <button v-if="can('admin') && k.status === 'active'" class="btn sm ghost" @click="retire(k.id)">Retire</button></div>
        <code class="code" style="margin-top: 8px">{{ k.public_txt }}</code>
      </div>
    </template>
    <Empty v-else title="No DKIM keys" />
    <div v-if="can('admin')" class="row">
      <input v-model="selector" class="input" placeholder="selector (default miYYYYMM)" style="max-width: 260px">
      <button class="btn sm" :disabled="busy" @click="generate"><Icon name="key" />Generate key</button>
    </div>
  </div>
</template>
