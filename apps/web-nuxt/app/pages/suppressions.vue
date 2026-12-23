<script setup lang="ts">
const { can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const body = ref<HTMLTableSectionElement | null>(null);
const f = reactive({ page: 1, search: '', reason: '' });
const list = useQuery<Paged<any>>(() => `/api/suppressions${qs({ ...f, pageSize: 50 })}`);
const adding = ref(false);
const text = ref('');
const reason = ref('manual');
const importing = ref(false);
const csv = ref('');
const { run, busy } = useAction();
usePageEnter(root);
useRowsIn(body, () => list.data.value);

const FILTER_REASONS = ['unsubscribe', 'hard_bounce', 'complaint', 'manual'];
const ADD_REASONS = ['manual', 'unsubscribe', 'hard_bounce', 'complaint'];

function remove(s: any) {
  const j = prompt('Removing a suppression is exceptional and audited. Justification (min 10 chars):');
  if (j) run(() => api(`/api/suppressions/${s.id}`, { method: 'DELETE', body: { justification: j } }), 'Removed').then(() => list.reload());
}
function add() {
  run(() => api('/api/suppressions', { method: 'POST', body: { entries: text.value.split(/[\s,;]+/).filter(Boolean).map((email) => ({ email, reason: reason.value })) } }),
    (r: any) => `${r.added} added, ${r.existing} already present, ${r.invalid} invalid`).then((r) => { if (r) { text.value = ''; adding.value = false; list.reload(); } });
}
function importCsv() {
  run(() => api('/api/suppressions/import', { method: 'POST', body: { csv: csv.value } }), (r: any) => `${r.added} added, ${r.existing} existing, ${r.invalid} invalid`)
    .then((r) => { if (r) { csv.value = ''; importing.value = false; list.reload(); } });
}
</script>

<template>
  <div ref="root" class="page stack">
    <PageHero icon="ban" title="Suppression list" text="Addresses that must never be mailed again: unsubscribes, hard bounces, complaints and the ones you add yourself." />
    <Notice tone="plain">A recipient who unsubscribed, hard-bounced or complained is never sent another campaign message. The sending engine checks this list before every send. Unsubscribes, hard bounces and complaints are added automatically.</Notice>
    <div class="card" data-stagger>
      <div class="toolbar">
        <input v-model="f.search" class="input" style="width: 240px" placeholder="Search email" @input="f.page = 1">
        <select v-model="f.reason" class="select" @change="f.page = 1"><option value="">All reasons</option><option v-for="r in FILTER_REASONS" :key="r">{{ r }}</option></select>
        <span class="spacer" />
        <a class="btn" href="/api/suppressions/export.csv"><Icon name="download" />Export</a>
        <template v-if="can('operator')">
          <button class="btn" @click="importing = true"><Icon name="upload" />Import</button>
          <button class="btn primary" @click="adding = true"><Icon name="plus" />Add</button>
        </template>
      </div>
      <Notice v-if="list.error.value" tone="bad">{{ list.error.value }}</Notice>
      <div class="table-wrap">
        <table class="t">
          <thead><tr><th>Email</th><th>Reason</th><th>Source</th><th>Added</th><th v-if="can('admin')" /></tr></thead>
          <tbody ref="body">
            <tr v-for="s in list.data.value?.items ?? []" :key="s.id">
              <td class="mono">{{ s.email }}</td><td><Pill :value="s.reason === 'manual' ? 'pending' : 'failed'" :label="s.reason.replace('_', ' ')" /></td><td class="muted">{{ s.source }}</td><td class="muted">{{ fmtDate(s.created_at) }}</td>
              <td v-if="can('admin')"><button class="btn sm ghost" @click="remove(s)">Remove</button></td>
            </tr>
          </tbody>
        </table>
        <Empty v-if="list.data.value && !list.data.value.items.length" title="Suppression list is empty" />
      </div>
      <Pager v-if="list.data.value" :page="f.page" :page-size="50" :total="list.data.value.total" @page="f.page = $event" />
    </div>

    <Modal :open="adding" title="Add suppressions" @close="adding = false">
      <Field label="Reason"><select v-model="reason" class="select"><option v-for="r in ADD_REASONS" :key="r">{{ r }}</option></select></Field>
      <Field label="Email addresses" hint="One per line, or comma separated"><textarea v-model="text" class="textarea" rows="8" /></Field>
      <template #footer>
        <button class="btn" @click="adding = false">Cancel</button>
        <button class="btn primary" :disabled="busy || !text.trim()" @click="add">Add</button>
      </template>
    </Modal>
    <Modal :open="importing" title="Import suppressions" @close="importing = false">
      <Notice>Columns: <span class="mono">email, reason, source</span>. Reason is one of unsubscribe, hard_bounce, complaint or manual.</Notice>
      <CsvInput v-model="csv" :placeholder="'email,reason\nperson@example.com,unsubscribe'" />
      <template #footer>
        <button class="btn" @click="importing = false">Cancel</button>
        <button class="btn primary" :disabled="busy || !csv" @click="importCsv">Import</button>
      </template>
    </Modal>
  </div>
</template>
