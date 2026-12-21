<script setup lang="ts">
/** Provisioning → bulk allocation across domains. */
const emit = defineEmits<{ applied: [] }>();
const { can } = useAuth();
const text = ref('');
const pattern = ref('first.last');
const maxPerDomain = ref('');
const includeNotReady = ref(false);
const plan = ref<any>(null);
const { run, busy } = useAction();
const identities = computed(() => text.value.split(/\r?\n/).map((l) => l.trim()).filter(Boolean).map((l) => {
  const parts = l.split(/[\s,]+/).filter(Boolean);
  return parts.length === 1 ? { localPart: parts[0] } : { firstName: parts[0], lastName: parts.slice(1).join(' ') };
}));
const body = computed(() => ({ identities: identities.value, pattern: pattern.value, maxPerDomain: maxPerDomain.value ? Number(maxPerDomain.value) : undefined, includeNotReady: includeNotReady.value }));
// Any input change invalidates the previewed plan.
watch([text, pattern, maxPerDomain, includeNotReady], () => { plan.value = null; });

const preview = () => run(() => api<any>('/api/provisioning/allocation/plan', { method: 'POST', body: body.value })).then((p) => { if (p) plan.value = p; });
function apply() {
  if (!confirm(`Queue ${plan.value.summary.allocated} mailboxes over ${plan.value.summary.domainsUsed} domains?`)) return;
  run(() => api<any>('/api/provisioning/allocation/apply', { method: 'POST', body: { ...body.value, confirm: true, label: 'Bulk allocation' } }), (r: any) => `${r.batches.length} batches created`)
    .then((r) => { if (r) { text.value = ''; plan.value = null; emit('applied'); } });
}
const unallocatedText = computed(() => plan.value?.unallocated.slice(0, 10).map((u: any) => `${u.identity.firstName ?? u.identity.localPart ?? '?'} (${u.reason})`).join('; ') ?? '');
</script>

<template>
  <div v-if="can('operator')" class="card" data-stagger>
    <div class="card-h"><Icon name="list" /><h3>Bulk allocation across domains</h3><span class="spacer" /><span class="muted small">for large rollouts</span></div>
    <div class="card-b stack">
      <Notice tone="plain">Paste real sender identities. The planner spreads them over domains whose provider can create mailboxes and that have free capacity, emptiest first, skipping addresses that already exist. Domains whose DNS isn't ready are excluded unless you include them. Applying creates one normal batch per domain.</Notice>
      <div class="grid g-2">
        <textarea v-model="text" class="textarea" rows="7" :placeholder="'Anna Lee\nMark Turner\n…'" />
        <div class="stack">
          <Field label="Address format"><select v-model="pattern" class="select"><option v-for="f in ADDRESS_FORMATS" :key="f.value" :value="f.value">{{ f.value }} ({{ f.example }})</option></select></Field>
          <Field label="Max new mailboxes per domain (optional)"><input v-model="maxPerDomain" class="input" type="number" min="1"></Field>
          <label class="check"><input v-model="includeNotReady" type="checkbox">Include domains whose DNS is not ready yet</label>
        </div>
      </div>
      <div class="row"><span class="muted small">{{ identities.length }} identities</span><span class="spacer" />
        <button class="btn sm" :disabled="busy || !identities.length" @click="preview"><Icon name="search" />Preview plan</button>
        <button class="btn sm primary" :disabled="busy || !plan?.summary.allocated" @click="apply"><Icon name="rocket" />Apply plan</button></div>
      <template v-if="plan">
        <div class="row wrap"><span class="pill ok">{{ plan.summary.allocated }} allocated</span><span class="pill">{{ plan.summary.domainsUsed }} domains</span><span v-if="plan.summary.unallocated > 0" class="pill bad">{{ plan.summary.unallocated }} unallocated</span><span class="muted small">{{ plan.summary.freeSlots }} free slots available</span></div>
        <div class="card table-wrap" style="max-height: 260px; overflow-y: auto">
          <table class="t">
            <thead><tr><th>Domain</th><th>New</th><th>Addresses</th></tr></thead>
            <tbody><tr v-for="a in plan.allocation" :key="a.domainId"><td>{{ a.domain }}</td><td>{{ a.mailboxes.length }} / {{ a.freeBefore }}</td><td class="mono small">{{ a.mailboxes.map((m: any) => m.localPart).join(', ') }}</td></tr></tbody>
          </table>
        </div>
        <Notice v-if="plan.unallocated.length > 0" tone="warn">Not allocated: {{ unallocatedText }}{{ plan.unallocated.length > 10 ? ' …' : '' }}</Notice>
        <details v-if="plan.excluded.length > 0" class="small"><summary class="muted">{{ plan.excluded.length }} domain(s) excluded</summary><div v-for="e in plan.excluded.slice(0, 50)" :key="e.domain">{{ e.domain }}: {{ e.reason }}</div></details>
      </template>
    </div>
  </div>
</template>
