<script setup lang="ts">
/** Go-live checklist → warm-up ramp: start a health-gated daily-limit ramp per mail server, and stop one per mailbox. */
defineProps<{ canEdit: boolean }>();
const emit = defineEmits<{ change: [] }>();
const w = useQuery<any>('/api/warmup');
const providers = useQuery<any[]>('/api/providers');
const form = reactive<{ providerId: string; startLimit: number | string; increment: number | string; target: number | string; everyDays: number | string }>({ providerId: '', startLimit: 5, increment: 5, target: 40, everyDays: 1 });
const { run, busy } = useAction();
const tbody = ref<HTMLTableSectionElement | null>(null);
useRowsIn(tbody, () => w.data.value);

const STATES = ['ramping', 'held', 'complete'] as const;
const pillOf = (s: string) => (s === 'ramping' ? 'running' : s === 'held' ? 'paused' : 'complete');
const counts = computed<Record<string, number>>(() => w.data.value?.counts ?? {});
const mailboxes = computed<any[]>(() => w.data.value?.mailboxes ?? []);
const days = computed(() => Math.max(0, Math.ceil((Number(form.target) - Number(form.startLimit)) / Math.max(1, Number(form.increment)))) * Math.max(1, Number(form.everyDays)));

function start() {
  run(() => api('/api/warmup/start', { method: 'POST', body: { providerId: form.providerId, startLimit: Number(form.startLimit), increment: Number(form.increment), target: Number(form.target), everyDays: Number(form.everyDays) } }),
    (x: any) => `Ramp started for ${x.updated} mailbox(es)`).then((x) => { if (x) { w.reload(); emit('change'); } });
}
function stop(id: string) {
  run(() => api('/api/warmup/stop', { method: 'POST', body: { mailboxIds: [id] } }), 'Ramp stopped; limit kept').then(() => { w.reload(); emit('change'); });
}
</script>

<template>
  <div id="warmup" class="card" data-stagger>
    <div class="card-h"><Icon name="gauge" /><h3>Warm-up ramp</h3><span class="spacer" />
      <Pill v-for="s in STATES" :key="s" :value="pillOf(s)" :label="`${counts[s] ?? 0} ${s}`" />
    </div>
    <div class="card-b stack">
      <Notice tone="plain">New mailboxes and new IPs start at a low daily limit that rises step by step, <b>only</b> while the mailbox's measured hard-bounce and complaint rates stay within the pilot thresholds and it actually used at least half of its current limit. Otherwise it is held, with the reason shown. The ramp sends nothing itself and fakes no engagement.</Notice>
      <Notice v-if="w.error.value" tone="bad">{{ w.error.value }}</Notice>
      <div v-if="canEdit" class="grid g-3" style="align-items: end">
        <Field label="Provider (active mailboxes without a ramp)">
          <select v-model="form.providerId" class="select"><option value="">Select…</option><option v-for="p in providers.data.value ?? []" :key="p.id" :value="p.id">{{ p.name }}</option></select>
        </Field>
        <div class="grid g-2">
          <Field label="Start / day"><input v-model="form.startLimit" class="input" type="number" min="1"></Field>
          <Field label="Step +"><input v-model="form.increment" class="input" type="number" min="1"></Field>
        </div>
        <div class="grid g-2">
          <Field label="Target / day"><input v-model="form.target" class="input" type="number" min="1"></Field>
          <Field label="Every N days"><input v-model="form.everyDays" class="input" type="number" min="1" max="30"></Field>
        </div>
      </div>
      <div v-if="canEdit" class="row wrap">
        <span class="muted small">Reaches {{ form.target }}/day in about {{ days }} healthy day{{ days === 1 ? '' : 's' }}, longer if any step is held.</span>
        <span class="spacer" />
        <button class="btn primary" :disabled="busy || !form.providerId || Number(form.target) < Number(form.startLimit)" @click="start"><Icon name="play" />Start ramp</button>
      </div>
      <Empty v-if="w.data.value && !mailboxes.length" title="No ramps yet">Start one for the own-infrastructure cohort before its first campaign.</Empty>
      <div v-if="mailboxes.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>Mailbox</th><th>Provider</th><th>Limit</th><th>Status</th><th>Last decision</th><th /></tr></thead>
          <tbody ref="tbody">
            <tr v-for="m in mailboxes" :key="m.id">
              <td class="mono small">{{ m.email }}</td><td class="small">{{ m.provider }}</td>
              <td class="nowrap"><b>{{ m.daily_limit }}</b><span class="muted"> → {{ m.warmup_target }}/day</span>
                <div class="bar" style="height: 4px; margin-top: 4px; width: 90px"><GrowBar :pct="(m.daily_limit / m.warmup_target) * 100" :cls="m.warmup_status === 'held' ? 'warn' : 'ok'" /></div></td>
              <td><Pill :value="pillOf(m.warmup_status)" :label="m.warmup_status" /></td>
              <td class="small muted" style="max-width: 360px">{{ m.warmup_note }}</td>
              <td><button v-if="canEdit && m.warmup_status !== 'complete'" class="btn sm" :disabled="busy" @click="stop(m.id)">Stop</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</template>
