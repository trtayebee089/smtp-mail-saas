<script setup lang="ts">
/** Mailboxes → send to Instantly / Smartlead: preview, confirm, then follow the run. */
const TOOL: Record<string, string> = { instantly: 'Instantly', smartlead: 'Smartlead' };
const props = defineProps<{ open: boolean; mailboxIds: string[]; providerId: string; providers: any[] }>();
const emit = defineEmits<{ close: [] }>();
const { can } = useAuth();
const tools = useQuery<any[]>(() => (props.open ? '/api/tool-accounts' : null));
const toolId = ref('');
const scope = ref<'selected' | 'provider'>(props.mailboxIds.length ? 'selected' : 'provider');
const prov = ref(props.providerId);
const preview = ref<any>(null);
const runId = ref<string | null>(null);
const pushRun = useQuery<any>(() => (runId.value ? `/api/tool-push/${runId.value}` : null), { poll: () => (runId.value ? 2000 : undefined) });
const { run, busy } = useAction();
const body = computed(() => ({ toolAccountId: toolId.value, ...(scope.value === 'selected' ? { mailboxIds: props.mailboxIds } : { providerId: prov.value }) }));
const tool = computed(() => tools.data.value?.find((t) => t.id === toolId.value));
const r = computed(() => pushRun.data.value);
// Changing what is sent invalidates the preview.
watch([toolId, scope, prov], () => { preview.value = null; });

function close() { preview.value = null; runId.value = null; emit('close'); }
const doPreview = () => run(() => api<any>('/api/tool-push/preview', { method: 'POST', body: body.value })).then((p) => { if (p) preview.value = p; });
function send() {
  if (!confirm(`Send ${preview.value.summary.ready} mailbox(es) with their SMTP/IMAP logins to ${tool.value?.name}? Passwords go directly from the server to ${TOOL[tool.value?.kind]} over HTTPS.`)) return;
  run(() => api<any>('/api/tool-push', { method: 'POST', body: { ...body.value, confirm: true } }), (x: any) => x.mode === 'inline' ? 'Done' : `Queued ${x.queued} mailboxes`)
    .then((x) => { if (x) runId.value = x.runId; });
}
const count = (status: string) => r.value?.items.filter((i: any) => i.status === status).length ?? 0;
</script>

<template>
  <Modal :open="open" title="Send mailboxes to a sending tool" wide @close="close">
    <Notice v-if="tools.data.value && !tools.data.value.length" tone="warn">No sending tools yet. An admin can add an Instantly or Smartlead API key under Settings → Sending tools.</Notice>
    <template v-if="!runId">
      <div class="grid g-2">
        <Field label="Tool account"><select v-model="toolId" class="select"><option value="">Select…</option><option v-for="t in tools.data.value ?? []" :key="t.id" :value="t.id">{{ t.name }} ({{ TOOL[t.kind] }})</option></select></Field>
        <Field label="Mailboxes">
          <div class="row">
            <select v-model="scope" class="select">
              <option value="selected" :disabled="!mailboxIds.length">{{ mailboxIds.length }} selected</option><option value="provider">All of a provider</option>
            </select>
            <select v-if="scope === 'provider'" v-model="prov" class="select"><option value="">Provider…</option><option v-for="p in providers" :key="p.id" :value="p.id">{{ p.name }}</option></select>
          </div>
        </Field>
      </div>
      <Notice tone="plain">Logins are decrypted only on the server and sent straight to the tool's API; they never appear in a file, the browser or the logs. Only mailboxes with a verified login and a first and last name are sent; ones already sent to this account are skipped. The tool's warm-up stays off.</Notice>
      <template v-if="preview">
        <div class="push-steps">
          <div class="push-stat"><b>{{ preview.summary.ready }}</b><span class="muted small">ready to send</span></div>
          <div class="push-stat"><b>{{ preview.summary.already }}</b><span class="muted small">already sent</span></div>
          <div class="push-stat"><b>{{ preview.summary.blocked }}</b><span class="muted small">need attention</span></div>
        </div>
        <div v-if="preview.items.some((i: any) => i.state === 'blocked')" class="table-wrap" style="max-height: 220px; overflow-y: auto">
          <table class="t"><tbody>
            <tr v-for="i in preview.items.filter((i: any) => i.state === 'blocked').slice(0, 300)" :key="i.id"><td class="small">{{ i.email }}</td><td class="muted small">{{ i.reason }}</td></tr>
          </tbody></table>
        </div>
      </template>
    </template>
    <template v-else-if="r">
      <div class="row"><Pill :value="r.status === 'done' ? 'ok' : 'running'" :label="r.status" /><span class="muted small">{{ r.account_name }} · {{ r.total }} mailboxes</span></div>
      <div class="push-steps">
        <div class="push-stat"><b>{{ count('pushed') }}</b><span class="muted small">added</span></div>
        <div class="push-stat"><b>{{ count('exists') }}</b><span class="muted small">already in the tool</span></div>
        <div class="push-stat"><b>{{ count('failed') }}</b><span class="muted small">failed</span></div>
        <div class="push-stat"><b>{{ count('pending') }}</b><span class="muted small">waiting</span></div>
      </div>
      <div v-if="r.items.some((i: any) => i.error)" class="table-wrap" style="max-height: 220px; overflow-y: auto">
        <table class="t"><tbody>
          <tr v-for="i in r.items.filter((i: any) => i.error)" :key="i.email"><td class="small">{{ i.email }}</td><td><Pill :value="i.status === 'failed' ? 'failed' : 'ok'" :label="i.status" /></td><td class="muted small">{{ i.error }}</td></tr>
        </tbody></table>
      </div>
    </template>
    <div v-else class="muted small">Starting…</div>
    <template #footer>
      <button class="btn" @click="close">{{ runId ? 'Close' : 'Cancel' }}</button>
      <button v-if="!runId" class="btn" :disabled="busy || !toolId || (scope === 'provider' && !prov)" @click="doPreview"><Icon name="eye" />Preview</button>
      <button v-if="!runId && can('admin')" class="btn primary" :disabled="busy || !preview?.summary.ready" @click="send"><Icon name="send" />Send {{ preview?.summary.ready ?? '' }}</button>
    </template>
  </Modal>
</template>
