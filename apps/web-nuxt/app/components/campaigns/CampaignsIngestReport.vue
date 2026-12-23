<script setup lang="ts">
defineProps<{ open: boolean }>();
const emit = defineEmits<{ close: []; done: [] }>();
const raw = ref('');
const { run, busy } = useAction();
function ingest() {
  run(() => api<any>('/api/v1/inbound/raw', { method: 'POST', body: { raw: raw.value } }), (r: any) => (r.duplicate ? 'Already ingested' : `${r.kind}: ${r.applied.join('; ') || 'nothing to apply'}`))
    .then((r) => { if (r) { raw.value = ''; emit('done'); } });
}
</script>

<template>
  <Modal :open="open" wide title="Ingest a raw bounce or complaint report" @close="emit('close')">
    <Notice>Paste the full source of a DSN (bounce) or ARF (complaint) email, headers included. Hard bounces and complaints suppress the recipient. Ingesting the same report twice is ignored.</Notice>
    <textarea v-model="raw" class="textarea" rows="14" spellcheck="false" />
    <template #footer>
      <button class="btn" @click="emit('close')">Close</button>
      <button class="btn primary" :disabled="busy || raw.length < 20" @click="ingest">Ingest</button>
    </template>
  </Modal>
</template>
