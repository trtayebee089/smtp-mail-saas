<script setup lang="ts">
/**
 * Preview → confirm import of a provider's existing inventory. The preview reads the provider and writes nothing;
 * the import is read-only at the provider and stores passwords encrypted. Passwords never reach the browser.
 */
type SyncResult = {
  dryRun: boolean; remoteDomains: number; remoteMailboxes: number; domainsCreated: number; domainsExisting: number;
  mailboxesCreated: number; mailboxesExisting: number; mailboxesSkipped: number; namesFilled: number;
  mailboxes: Array<{ email: string; domain: string; remoteStatus: string | null; smtp: string | null; name: string | null; action: 'create' | 'existing' | 'skip'; reason: string | null }>;
  domains: Array<{ name: string; action: string; remoteStatus: string | null; mailboxes: number }>;
  verifyBatch: { id: string } | null;
};
const ACTION_PILL: Record<string, [string, string]> = { create: ['ok', 'import'], skip: ['warn', 'skip'], existing: ['unknown', 'existing'] };

const props = defineProps<{ p: any }>();
const emit = defineEmits<{ close: []; done: [] }>();
const { run, busy } = useAction();
const includeNotActive = ref(false);
const verify = ref(true);
const res = ref<SyncResult | null>(null);
const tab = ref('create');

function preview(inc = includeNotActive.value) {
  run(() => api<SyncResult>(`/api/providers/${props.p.id}/sync`, { method: 'POST', body: { dryRun: true, includeNotActive: inc } }))
    .then((r) => { if (r) { res.value = r; tab.value = r.mailboxesCreated ? 'create' : r.mailboxesSkipped ? 'skip' : 'existing'; } });
}
onMounted(() => preview());
function onIncludeChange() { preview(includeNotActive.value); }
function apply() {
  run(() => api<SyncResult>(`/api/providers/${props.p.id}/sync`, { method: 'POST', body: { dryRun: false, includeNotActive: includeNotActive.value, verify: verify.value } }),
    (r) => `Imported ${r.mailboxesCreated} mailboxes and ${r.domainsCreated} domains${r.verifyBatch ? '; verification queued' : ''}`)
    .then((r) => { if (r) emit('done'); });
}
const rows = computed(() => res.value?.mailboxes.filter((m) => m.action === tab.value) ?? []);
const reasons = computed(() => res.value ? Object.entries(res.value.mailboxes.filter((m) => m.action === 'skip').reduce<Record<string, number>>((acc, m) => { acc[m.reason ?? ''] = (acc[m.reason ?? ''] ?? 0) + 1; return acc; }, {})) : []);
const tabs = computed(() => res.value ? [
  { id: 'create', label: `Import (${res.value.mailboxesCreated})` },
  { id: 'skip', label: `Skipped (${res.value.mailboxesSkipped})` },
  { id: 'existing', label: `Existing (${res.value.mailboxesExisting})` },
] : []);
const nothingToImport = computed(() => !res.value || res.value.mailboxesCreated + res.value.domainsCreated + (res.value.namesFilled ?? 0) === 0);
const unnamed = computed(() => rows.value.filter((m) => !m.name).length);
</script>

<template>
  <Modal open wide :title="`Import inventory · ${p.name}`" @close="emit('close')">
    <Notice tone="plain">Reads {{ p.name }}'s domains and mailboxes. <b>Nothing is created or changed at the provider.</b> New mailboxes land as <i>pending</i> with their passwords encrypted in the vault, and become <i>active</i> only after the SMTP login test passes. Mailboxes already in the inventory are left as they are; only missing first and last names are filled in.</Notice>
    <div class="row wrap" style="gap: 18px">
      <label class="check"><input v-model="includeNotActive" type="checkbox" :disabled="busy" @change="onIncludeChange">Also import accounts that aren't active at the provider (setting up, failed, suspended)</label>
      <label class="check"><input v-model="verify" type="checkbox">Test SMTP login after import</label>
    </div>
    <div v-if="!res" class="muted small">
      <template v-if="busy">Reading {{ p.name }}…</template>
      <template v-else>Preview failed. Check the provider's health and try again. <button class="link" @click="preview()">Retry</button></template>
    </div>
    <template v-if="res">
      <dl class="kv">
        <dt>At the provider</dt><dd>{{ res.remoteMailboxes }} mailboxes on {{ res.remoteDomains }} domains</dd>
        <dt>Will import</dt><dd><b>{{ res.mailboxesCreated }}</b> mailboxes · <b>{{ res.domainsCreated }}</b> new domains ({{ res.domainsExisting }} already known)</dd>
        <dt>Skipped</dt><dd>{{ res.mailboxesSkipped ? reasons.map(([r, n]) => `${n} × ${r}`).join(' · ') : 'none' }}</dd>
        <dt>Already here</dt><dd>{{ res.mailboxesExisting }} mailboxes, left unchanged</dd>
      </dl>
      <Seg v-model="tab" :options="tabs" />
      <div v-if="rows.length === 0" class="muted small">Nothing in this group.</div>
      <div v-else class="table-wrap" style="max-height: 320px; overflow: auto">
        <table class="t">
          <thead><tr><th>Mailbox</th><th>Name</th><th>Provider status</th><th>SMTP</th><th>Result</th></tr></thead>
          <tbody>
            <tr v-for="m in rows.slice(0, 500)" :key="m.email">
              <td class="mono">{{ m.email }}</td><td><template v-if="m.name">{{ m.name }}</template><span v-else class="muted">—</span></td><td>{{ m.remoteStatus ?? '—' }}</td><td class="mono small">{{ m.smtp ?? '—' }}</td>
              <td><Pill :value="ACTION_PILL[m.action]![0]" :label="ACTION_PILL[m.action]![1]" /><div v-if="m.reason" class="muted small">{{ m.reason }}</div></td>
            </tr>
          </tbody>
        </table>
        <div v-if="rows.length > 500" class="muted small" style="padding: 8px">Showing the first 500 of {{ rows.length }}.</div>
      </div>
      <Notice v-if="tab === 'create' && unnamed > 0" tone="warn">{{ unnamed }} mailbox(es) have no name at the provider. Add names before sending them to Instantly or Smartlead.</Notice>
    </template>
    <template #footer>
      <button class="btn" @click="emit('close')">Cancel</button>
      <button class="btn primary" :disabled="busy || nothingToImport" @click="apply"><Icon name="download" />{{ res ? `Import ${res.mailboxesCreated} mailbox${res.mailboxesCreated === 1 ? '' : 'es'}` : 'Import' }}</button>
    </template>
  </Modal>
</template>
