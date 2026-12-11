<script setup lang="ts">
const props = defineProps<{ id: string | null }>();
const emit = defineEmits<{ close: [] }>();
const { can } = useAuth();
const { data: b, reload } = useQuery<any>(() => (props.id ? `/api/provisioning/batches/${props.id}` : null), { poll: 2500 });
const { run, busy } = useAction();
const filter = ref('');
const FILTERS = ['', 'queued', 'running', 'waiting_provider', 'succeeded', 'failed', 'cancelled'];
const jobs = computed(() => (b.value?.jobs ?? []).filter((j: any) => !filter.value || j.status === filter.value));
const failed = computed(() => (b.value?.jobs ?? []).filter((j: any) => j.status === 'failed'));
async function retryAll() {
  for (const j of failed.value) await run(() => api(`/api/provisioning/jobs/${j.id}/retry`, { method: 'POST' }));
  reload();
}
const retry = (id: string) => run(() => api(`/api/provisioning/jobs/${id}/retry`, { method: 'POST' }), 'Retry queued').then(reload);
const cancel = (id: string) => run(() => api(`/api/provisioning/jobs/${id}/cancel`, { method: 'POST' }), 'Cancelled').then(reload);
</script>

<template>
  <Drawer :open="!!id" :title="b?.label ?? '…'" @close="emit('close')">
    <template v-if="b" #subtitle>{{ b.mode }} · {{ b.total }} jobs · {{ b.succeeded }} succeeded · {{ b.failed }} failed · {{ b.in_flight }} in flight</template>
    <template v-if="b && can('operator') && failed.length > 0" #actions>
      <button class="btn sm" :disabled="busy" @click="retryAll"><Icon name="refresh" />Retry {{ failed.length }} failed</button>
    </template>
    <template v-if="b">
      <div class="row" style="margin-bottom: 12px">
        <button v-for="s in FILTERS" :key="s" :class="['btn sm', filter === s ? 'primary' : 'ghost']" @click="filter = s">{{ s ? s.replace('_', ' ') : 'all' }}</button>
      </div>
      <div class="table-wrap card">
        <table class="t">
          <thead><tr><th>Mailbox</th><th>Status</th><th>Step</th><th>Tries</th><th /></tr></thead>
          <tbody>
            <tr v-for="j in jobs" :key="j.id">
              <td class="mono">{{ j.email }}<div v-if="j.last_error" class="small" style="color: var(--bad); font-family: var(--font)">{{ j.last_error }}</div></td>
              <td><Pill :value="j.status" /></td><td class="small">{{ j.step }}</td><td>{{ j.attempts }}</td>
              <td class="nowrap">
                <button v-if="can('operator') && j.status === 'failed'" class="btn sm" @click="retry(j.id)">Retry</button>
                <button v-if="can('operator') && ['queued', 'waiting_provider'].includes(j.status)" class="btn sm ghost" @click="cancel(j.id)">Cancel</button>
              </td>
            </tr>
          </tbody>
        </table>
        <Empty v-if="!jobs.length" title="No jobs with this status" />
      </div>
    </template>
  </Drawer>
</template>
