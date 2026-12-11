<script setup lang="ts">
import type { DnsRec } from '~/utils/dnsRecords';
const props = defineProps<{ domainId: string }>();
const { can } = useAuth();
const z = useQuery<{ zone: string; providerKind: string; accountName: string; writesEnabled: boolean; records: DnsRec[] }>(() => `/api/domains/${props.domainId}/dns/records`);
const edit = ref<null | { rec?: DnsRec }>(null);
const del = ref<DnsRec | null>(null);
const type = ref('');
const body = ref<HTMLTableSectionElement | null>(null);
useRowsIn(body, () => z.data.value);
const canWrite = computed(() => can('admin') && !!z.data.value?.writesEnabled);
const recs = computed(() => (z.data.value?.records ?? []).filter((r) => !type.value || r.type === type.value));
const types = computed(() => [...new Set((z.data.value?.records ?? []).map((r) => r.type))]);
const clip = (c: string) => (c.length > 200 ? `${c.slice(0, 197)}…` : c);
</script>

<template>
  <Notice v-if="z.error.value" tone="bad">{{ z.error.value }}</Notice>
  <div v-else-if="!z.data.value" class="stack"><Skeleton /><Skeleton /><Skeleton /></div>
  <div v-else class="stack" style="gap: 10px">
    <Notice v-if="!z.data.value.writesEnabled" tone="warn">{{ z.data.value.accountName }} is read-only. An owner can enable writes under Settings → DNS accounts; every change still needs confirmation and is logged with a rollback.</Notice>
    <div class="row">
      <select v-model="type" class="select"><option value="">All types ({{ z.data.value.records.length }})</option><option v-for="t in types" :key="t">{{ t }}</option></select>
      <span class="muted small">Live from {{ z.data.value.accountName }}</span><span class="spacer" />
      <button class="btn sm" @click="z.reload()"><Icon name="refresh" />Reload</button>
      <button v-if="canWrite" class="btn sm primary" @click="edit = {}"><Icon name="plus" />Add record</button>
    </div>
    <div class="card table-wrap">
      <table class="t">
        <thead><tr><th>Type</th><th>Name</th><th>Value</th><th>TTL</th><th /></tr></thead>
        <tbody ref="body">
          <tr v-for="r in recs" :key="r.id">
            <td class="nowrap"><b>{{ r.type }}</b><div v-if="r.sensitive"><span class="pill warn" title="Mail authentication record">mail auth</span></div></td>
            <td class="mono small">{{ relName(r.name, z.data.value.zone) }}</td>
            <td><code class="code">{{ r.priority !== undefined ? `${r.priority} ` : '' }}{{ clip(r.content) }}</code></td>
            <td class="muted small">{{ r.ttl === 1 ? 'auto' : r.ttl }}</td>
            <td class="nowrap"><template v-if="canWrite && r.editable"><button class="btn sm ghost" @click="edit = { rec: r }">Edit</button><button class="btn sm ghost danger-text" @click="del = r">Delete</button></template></td>
          </tr>
        </tbody>
      </table>
    </div>
    <DnsRecordModal v-if="edit" :domain-id="domainId" :zone="z.data.value.zone" :rec="edit.rec" @close="edit = null" @saved="edit = null; z.reload()" />
    <DnsDeleteModal v-if="del" :domain-id="domainId" :rec="del" @close="del = null" @done="del = null; z.reload()" />
  </div>
</template>
