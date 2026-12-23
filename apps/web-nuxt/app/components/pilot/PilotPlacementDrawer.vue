<script setup lang="ts">
const props = defineProps<{ id: string | null }>();
const emit = defineEmits<{ close: [] }>();
const { can } = useAuth();
const { data: t, reload } = useQuery<any>(() => (props.id ? `/api/pilot/placement-tests/${props.id}` : null), { poll: 5000 });
const { run, busy } = useAction();
// The results of the previously opened test must not show under another test's id.
watch(() => props.id, (id) => { if (id) t.value = null; });

const PLACE_COLOR: Record<string, string> = { inbox: 'var(--ok)', spam: 'var(--bad)', missing: 'var(--warn)', send_failed: 'var(--muted)', pending: 'var(--border-strong)' };
const results = computed<any[]>(() => t.value?.results ?? []);
const seeds = computed(() => [...new Map<string, string>(results.value.map((r) => [r.seed, r.provider_label])).entries()]);
const mailboxes = computed(() => [...new Set<string>(results.value.map((r) => r.mailbox))]);
const cell = (m: string, s: string) => results.value.find((r) => r.mailbox === m && r.seed === s);
const placement = (m: string, s: string): string => cell(m, s)?.placement ?? 'pending';

const check = () => run(() => api<any>(`/api/pilot/placement-tests/${props.id}/check`, { method: 'POST' }), (r: any) => `Checked: ${r.pending} still pending`).then(reload);
const cancel = () => run(() => api(`/api/pilot/placement-tests/${props.id}/cancel`, { method: 'POST' }), 'Cancelled').then(reload);
</script>

<template>
  <Drawer :open="!!id" :title="t?.name ?? '…'" @close="emit('close')">
    <template v-if="t" #subtitle>{{ t.results.length }} probes · created {{ fmtAgo(t.created_at) }} · {{ t.status }}</template>
    <template v-if="t && t.status === 'running' && can('operator')" #actions>
      <div class="row">
        <button class="btn sm" :disabled="busy" @click="check"><Icon name="refresh" />Check now</button>
        <button class="btn sm danger" :disabled="busy" @click="cancel">Cancel</button>
      </div>
    </template>
    <template v-if="t">
      <div class="row wrap"><span v-for="(c, label) in (t.bySeedLabel as Record<string, any>)" :key="label" class="tag">{{ label }}: {{ c.inbox }} inbox · {{ c.spam }} spam · {{ c.missing }} missing{{ c.pending ? ` · ${c.pending} pending` : '' }}</span></div>
      <div class="legend" style="margin: 12px 0"><span v-for="(color, k) in PLACE_COLOR" :key="k"><i :style="{ background: color }" />{{ k.replace('_', ' ') }}</span></div>
      <div class="card table-wrap">
        <table class="t">
          <thead><tr><th>Mailbox</th><th v-for="[s, l] in seeds" :key="s" :title="s">{{ l }}<div class="mono" style="text-transform: none; font-weight: 400">{{ s.split('@')[0] }}</div></th></tr></thead>
          <tbody>
            <tr v-for="m in mailboxes" :key="m">
              <td class="mono small">{{ m }}</td>
              <td v-for="[s] in seeds" :key="s" :title="cell(m, s)?.note ?? cell(m, s)?.folder ?? ''">
                <span class="pill" :style="{ background: 'var(--surface-3)', color: PLACE_COLOR[placement(m, s)] }">{{ placement(m, s).replace('_', ' ') }}</span>
                <div v-if="cell(m, s)?.auth_dmarc" class="small muted" style="margin-top: 4px">SPF {{ cell(m, s).auth_spf ?? '?' }} · DKIM {{ cell(m, s).auth_dkim ?? '?' }} · DMARC {{ cell(m, s).auth_dmarc }}</div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="muted small" style="margin-top: 10px">Authentication verdicts are read from the receiving provider's Authentication-Results header on the delivered probe.</div>
    </template>
  </Drawer>
</template>
