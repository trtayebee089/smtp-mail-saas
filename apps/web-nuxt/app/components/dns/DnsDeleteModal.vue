<script setup lang="ts">
import type { DnsRec } from '~/utils/dnsRecords';
const props = defineProps<{ domainId: string; rec: DnsRec }>();
const emit = defineEmits<{ close: []; done: [] }>();
const typed = ref('');
const ack = ref(false);
const { run, busy } = useAction();
const ok = computed(() => typed.value.trim().toLowerCase().replace(/\.$/, '') === props.rec.name && (!props.rec.sensitive || ack.value));
function remove() {
  run(() => api(`/api/domains/${props.domainId}/dns/records/${encodeURIComponent(props.rec.id)}`, { method: 'DELETE', body: { name: typed.value.trim(), confirmSensitive: props.rec.sensitive ? ack.value : undefined } }),
    'Record deleted (can be restored from Plan & history)').then((r) => { if (r) emit('done'); });
}
</script>

<template>
  <Modal open :title="`Delete ${rec.type} record`" @close="emit('close')">
    <code class="code">{{ rec.type }} {{ rec.name }} {{ rec.priority !== undefined ? `${rec.priority} ` : '' }}{{ rec.content }}</code>
    <Field :label="`Type ${rec.name} to confirm`"><input v-model="typed" class="input mono" autofocus></Field>
    <label v-if="rec.sensitive" class="check dns-ack"><input v-model="ack" type="checkbox">This record authenticates or routes mail. Deleting it can stop sending or receiving for the domain.</label>
    <template #footer>
      <button class="btn" @click="emit('close')">Cancel</button>
      <button class="btn danger" :disabled="busy || !ok" @click="remove">Delete record</button>
    </template>
  </Modal>
</template>
