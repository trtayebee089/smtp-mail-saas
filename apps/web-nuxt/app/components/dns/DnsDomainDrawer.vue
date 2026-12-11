<script setup lang="ts">
const props = defineProps<{ domainId: string }>();
const emit = defineEmits<{ close: [] }>();
const { can } = useAuth();
const refreshKey = ref(0);
const ov = useQuery<any>(() => `/api/domains/${props.domainId}/dns/connect${refreshKey.value ? `?refresh=true&k=${refreshKey.value}` : ''}`);
const domain = useQuery<any>(() => `/api/domains/${props.domainId}`);
const tab = ref('connect');
const o = computed(() => ov.data.value);
const linked = computed(() => !!o.value?.api.linked);
const tabs = computed(() => [{ id: 'connect', label: 'Connect' }, { id: 'records', label: 'Records', disabled: !linked.value }, { id: 'plan', label: 'Plan & history', disabled: !linked.value }, { id: 'dkim', label: 'DKIM keys' }]);
const reloadBoth = () => { ov.reload(); domain.reload(); };
</script>

<template>
  <Drawer open :title="o?.domain.name ?? 'DNS'" @close="emit('close')">
    <template #subtitle>
      <template v-if="o">DNS at <b>{{ o.detected.label ?? 'unknown' }}</b>{{ o.detected.checkedAt ? ` · detected ${fmtAgo(o.detected.checkedAt)}` : '' }}</template>
      <template v-else>Detecting…</template>
    </template>
    <template v-if="can('operator')" #actions>
      <button class="btn sm" :disabled="ov.loading.value" @click="refreshKey++"><Icon name="refresh" />Re-detect</button>
    </template>
    <div class="stack" style="gap: 14px">
      <Seg v-model="tab" :options="tabs" />
      <div v-if="!o" class="stack"><Skeleton :h="60" /><Skeleton :h="120" /></div>
      <DnsConnectPanel v-else-if="tab === 'connect'" :o="o" @reload="reloadBoth" />
      <DnsRecordsTab v-else-if="tab === 'records'" :domain-id="domainId" />
      <DnsAutomation v-else-if="tab === 'plan' && domain.data.value" :domain="domain.data.value" @changed="reloadBoth" />
      <DnsDkimKeys v-else-if="tab === 'dkim' && domain.data.value" :domain="domain.data.value" @changed="reloadBoth" />
      <Skeleton v-else :h="120" />
    </div>
  </Drawer>
</template>
