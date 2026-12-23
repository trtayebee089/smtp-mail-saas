<script setup lang="ts">
const props = defineProps<{ open: boolean }>();
const emit = defineEmits<{ close: []; done: [id: string] }>();
const boxes = useQuery<any[]>(() => (props.open ? '/api/v1/mailboxes/sendable' : null));
const seeds = useQuery<any[]>(() => (props.open ? '/api/pilot/seeds' : null));
const v = reactive<{ name: string; fromName: string; subject: string; text: string; physicalAddress: string; includeUnsubscribe: boolean; waitMinutes: number | string; timeoutMinutes: number | string }>(
  { name: 'Seed placement check', fromName: '', subject: '', text: 'Hi,\n\n', physicalAddress: '', includeUnsubscribe: true, waitMinutes: 5, timeoutMinutes: 60 });
const mbx = ref<Set<string>>(new Set());
const sds = ref<Set<string>>(new Set());
const { run, busy } = useAction();
const enabledSeeds = computed(() => (seeds.data.value ?? []).filter((s) => s.enabled));

function send() {
  run(() => api<any>('/api/pilot/placement-tests', { method: 'POST', body: { ...v, waitMinutes: Number(v.waitMinutes), timeoutMinutes: Number(v.timeoutMinutes), mailboxIds: [...mbx.value], seedIds: [...sds.value] } }), (r: any) => `${r.results.length} probes queued`)
    .then((r) => { if (r) emit('done', r.id); });
}
</script>

<template>
  <Modal :open="open" wide title="New placement test" @close="emit('close')">
    <div class="grid g-2">
      <Field label="Test name"><input v-model="v.name" class="input"></Field>
      <Field label="From name"><input v-model="v.fromName" class="input"></Field>
      <Field label="Subject" hint="Use the subject of the campaign you want to measure."><input v-model="v.subject" class="input"></Field>
      <Field label="Postal address" hint="Required when mirroring campaign mail."><input v-model="v.physicalAddress" class="input"></Field>
    </div>
    <Field label="Body (plain text)" hint="Use real campaign content for a meaningful result."><textarea v-model="v.text" class="textarea" rows="5" style="font-family: var(--font)" /></Field>
    <div class="row wrap">
      <label class="check"><input v-model="v.includeUnsubscribe" type="checkbox">Mirror campaign mail (List-Unsubscribe + footer)</label>
      <span class="spacer" />
      <Field label="First check after (min)"><input v-model="v.waitMinutes" class="input" type="number" style="width: 90px"></Field>
      <Field label="Give up after (min)"><input v-model="v.timeoutMinutes" class="input" type="number" style="width: 90px"></Field>
    </div>
    <div class="grid g-2">
      <div>
        <div class="section-title" style="margin-top: 0">Pilot mailboxes ({{ mbx.size }})</div>
        <div class="card" style="max-height: 220px; overflow-y: auto; padding: 8px">
          <template v-if="boxes.data.value?.length">
            <label v-for="b in boxes.data.value" :key="b.id" class="check" style="display: flex; padding: 4px 6px"><input type="checkbox" :checked="mbx.has(b.id)" @change="mbx = toggleIn(mbx, b.id)"><span class="mono small">{{ b.email }}</span><span class="spacer" /><span class="muted small">{{ b.remaining_today }} left today</span></label>
          </template>
          <div v-else-if="boxes.error.value" class="small" style="padding: 8px; color: var(--bad)">{{ boxes.error.value }}</div>
          <div v-else-if="boxes.data.value" class="muted small" style="padding: 8px">No active sending mailboxes.</div>
        </div>
      </div>
      <div>
        <div class="section-title" style="margin-top: 0">Seed inboxes ({{ sds.size }})</div>
        <div class="card" style="max-height: 220px; overflow-y: auto; padding: 8px">
          <template v-if="enabledSeeds.length">
            <label v-for="s in enabledSeeds" :key="s.id" class="check" style="display: flex; padding: 4px 6px"><input type="checkbox" :checked="sds.has(s.id)" @change="sds = toggleIn(sds, s.id)"><span class="tag">{{ s.provider_label }}</span><span class="mono small">{{ s.email }}</span></label>
          </template>
          <div v-else-if="seeds.error.value" class="small" style="padding: 8px; color: var(--bad)">{{ seeds.error.value }}</div>
          <div v-else-if="seeds.data.value" class="muted small" style="padding: 8px">No seed inboxes. Add them in the Seed inboxes tab.</div>
        </div>
      </div>
    </div>
    <template #footer>
      <button class="btn" @click="emit('close')">Cancel</button>
      <button class="btn primary" :disabled="busy || !mbx.size || !sds.size || !v.subject || !v.fromName" @click="send"><Icon name="play" />Send {{ mbx.size * sds.size || '' }} probes</button>
    </template>
  </Modal>
</template>
