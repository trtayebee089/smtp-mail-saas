<script setup lang="ts">
import type { DnsRec } from '~/utils/dnsRecords';
const props = defineProps<{ domainId: string; zone: string; rec?: DnsRec }>();
const emit = defineEmits<{ close: []; saved: [] }>();
const rec = props.rec;
const v = reactive({
  type: rec?.type ?? 'TXT', name: rec ? relName(rec.name, props.zone) : '', content: rec?.content ?? '',
  priority: rec?.priority ?? 10, ttl: (rec && rec.ttl > 1 ? rec.ttl : '') as number | '',
});
const ack = ref(false);
const { run, busy } = useAction();
const sensitive = computed(() => isMailAuthRecord(v.type, v.name.includes('.') ? v.name : `${v.name}.${props.zone}`, v.content) || !!rec?.sensitive);
function save() {
  const body = { type: v.type, name: v.name || '@', content: v.content, ...(v.type === 'MX' ? { priority: Number(v.priority) } : {}), ...(v.ttl ? { ttl: Number(v.ttl) } : {}), confirmSensitive: sensitive.value ? ack.value : undefined };
  run(() => rec ? api(`/api/domains/${props.domainId}/dns/records/${encodeURIComponent(rec.id)}`, { method: 'PUT', body }) : api(`/api/domains/${props.domainId}/dns/records`, { method: 'POST', body }),
    rec ? 'Record updated (logged, can be rolled back)' : 'Record created (logged, can be rolled back)').then((r) => { if (r) emit('saved'); });
}
const setTtl = (e: Event) => { const x = (e.target as HTMLInputElement).value; v.ttl = x ? Number(x) : ''; };
</script>

<template>
  <Modal open :title="rec ? `Edit ${rec.type} record` : 'Add DNS record'" @close="emit('close')">
    <div class="grid g-2">
      <Field label="Type"><select v-model="v.type" class="select" :disabled="!!rec"><option v-for="t in ['A', 'AAAA', 'CNAME', 'MX', 'TXT']" :key="t">{{ t }}</option></select></Field>
      <Field label="Name" :hint="`@ for ${zone}, or a label like mail`"><input v-model="v.name" class="input mono" placeholder="@"></Field>
    </div>
    <Field :label="v.type === 'TXT' ? 'Value' : v.type === 'MX' || v.type === 'CNAME' ? 'Target host' : 'IP address'">
      <textarea v-if="v.type === 'TXT'" v-model="v.content" class="textarea mono" rows="3" />
      <input v-else v-model="v.content" class="input mono">
    </Field>
    <div class="grid g-2">
      <Field v-if="v.type === 'MX'" label="Priority"><input v-model.number="v.priority" class="input" type="number" min="0" max="65535"></Field>
      <Field label="TTL (seconds)" hint="Empty = provider default"><input class="input" type="number" min="1" max="86400" :value="v.ttl" @input="setTtl"></Field>
    </div>
    <div v-if="rec" class="muted small">Before: <code class="code">{{ rec.priority !== undefined ? `${rec.priority} ` : '' }}{{ rec.content }}</code></div>
    <label v-if="sensitive" class="check dns-ack"><input v-model="ack" type="checkbox">This is a mail-authentication record (MX, SPF, DKIM or DMARC). I understand a mistake can stop mail for the whole domain.</label>
    <Notice tone="plain">The panel refuses a second SPF or DMARC record and CNAME clashes. The previous value is logged so the change can be rolled back from Plan &amp; history.</Notice>
    <template #footer>
      <button class="btn" @click="emit('close')">Cancel</button>
      <button class="btn primary" :disabled="busy || !v.content || (sensitive && !ack)" @click="save">{{ rec ? 'Save change' : 'Create record' }}</button>
    </template>
  </Modal>
</template>
