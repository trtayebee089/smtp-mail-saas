<script setup lang="ts">
defineProps<{ open: boolean; providers: any[] }>();
const emit = defineEmits<{ close: []; done: [] }>();
const csv = ref('');
const providerId = ref('');
const res = ref<any>(null);
const { run, busy } = useAction();
function close() { res.value = null; csv.value = ''; emit('close'); }
function submit() {
  run(() => api('/api/domains/import', { method: 'POST', body: { csv: csv.value, providerId: providerId.value || null } }),
    (r: any) => `${r.summary.created} domains imported${r.autoSetup?.ran ? `; DNS host, registrar and provider detected for ${r.autoSetup.ran}` : r.autoSetup?.skipped ? '; use Detect & link all on the DNS page to detect their DNS hosts' : ''}`)
    .then((r) => { if (r) { res.value = r; emit('done'); } });
}
</script>

<template>
  <Modal :open="open" wide title="Import domains from CSV" @close="close">
    <Notice>Only <span class="mono">domain</span> is required. Optional: <span class="mono">registrar, provider, mailbox_capacity, dkim_selector, notes</span>. For imports of up to 25 domains the DNS host, registrar and provider are detected automatically. Duplicates and invalid names are reported, not imported.</Notice>
    <Field label="Default provider (when the row has no provider column)">
      <select v-model="providerId" class="select"><option value="">— none —</option><option v-for="p in providers" :key="p.id" :value="p.id">{{ p.name }}</option></select>
    </Field>
    <CsvInput v-model="csv" :placeholder="'domain\nexample.com\nexample.org'" />
    <ImportResults v-if="res" :res="res" />
    <template #footer>
      <button class="btn" @click="close">Close</button>
      <button class="btn primary" :disabled="busy || !csv" @click="submit">Import</button>
    </template>
  </Modal>
</template>
