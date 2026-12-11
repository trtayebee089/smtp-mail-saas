<script setup lang="ts">
defineProps<{ open: boolean; providers: any[] }>();
const emit = defineEmits<{ close: []; done: [] }>();
const csv = ref('');
const providerId = ref('');
const createMissingDomains = ref(true);
const verify = ref(true);
const res = ref<any>(null);
const { run, busy } = useAction();
function close() { res.value = null; csv.value = ''; emit('close'); }
const body = (dryRun: boolean) => ({ csv: csv.value, providerId: providerId.value, createMissingDomains: createMissingDomains.value, verify: verify.value, ...(dryRun ? { dryRun: true } : {}) });
function preview() {
  run(() => api('/api/mailboxes/import', { method: 'POST', body: body(true) }),
    (r: any) => `Preview: ${r.summary.created} would be imported, ${r.summary.duplicate} duplicate, ${r.summary.invalid} invalid. Nothing was saved.`).then((r) => { if (r) res.value = r; });
}
function doImport() {
  run(() => api('/api/mailboxes/import', { method: 'POST', body: body(false) }), (r: any) => `${r.summary.created} imported${r.verifyBatch ? `, ${r.verifyBatch.queued} queued for verification` : ''}`)
    .then((r) => { if (r) { res.value = r; csv.value = ''; emit('done'); } });
}
</script>

<template>
  <Modal :open="open" wide title="Import existing mailboxes (with credentials)" @close="close">
    <Notice>Columns (header names are flexible): <span class="mono">email, password, smtp_host, smtp_port, smtp_security, smtp_username, imap_host, imap_port, daily_limit, first_name, last_name, external_id</span>. Missing SMTP fields fall back to the provider defaults. Passwords are encrypted per row; the file is not stored.</Notice>
    <div class="grid g-2">
      <Field label="Provider these mailboxes belong to"><select v-model="providerId" class="select"><option value="">Select…</option><option v-for="x in providers" :key="x.id" :value="x.id">{{ x.name }}</option></select></Field>
      <div class="stack" style="justify-content: flex-end; gap: 8px">
        <label class="check"><input v-model="createMissingDomains" type="checkbox">Add missing domains to the inventory</label>
        <label class="check"><input v-model="verify" type="checkbox">Queue verification (SMTP + DNS) after import</label>
      </div>
    </div>
    <CsvInput v-model="csv" :placeholder="'email,password,smtp_host,smtp_port,smtp_security\nanna@example.com,•••••,smtp.provider.net,587,starttls'" />
    <MailboxesColumnMap v-if="res?.columns" :c="res.columns" :dry-run="res.dryRun" />
    <ImportResults v-if="res" :res="res" />
    <template #footer>
      <button class="btn" @click="close">Close</button>
      <button class="btn" :disabled="busy || !csv || !providerId" @click="preview"><Icon name="eye" />Preview</button>
      <button class="btn primary" :disabled="busy || !csv || !providerId" @click="doImport">Import</button>
    </template>
  </Modal>
</template>
