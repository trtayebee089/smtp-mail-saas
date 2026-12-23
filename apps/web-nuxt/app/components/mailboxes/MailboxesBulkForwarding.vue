<script setup lang="ts">
/** Set or turn off forwarding for the selected mailboxes. Each mailbox is handled on its own; failures are listed. */
type Result = { updated: number; failed: Array<{ id: string; email: string; error: string }> };
const props = defineProps<{ ids: string[] }>();
const emit = defineEmits<{ close: []; done: [] }>();
const { run, busy } = useAction();
const address = ref('');
const result = ref<Result | null>(null);
const sentTo = ref<string | null>(null);

const clean = computed(() => address.value.trim().toLowerCase());
const problem = computed(() => forwardingProblem(clean.value));
const tooMany = computed(() => props.ids.length > 500);

function apply() {
  const forwardTo = clean.value || null;
  if (!forwardTo && !confirm(`Turn off forwarding for ${props.ids.length} mailbox(es)?`)) return;
  run(() => api<Result>('/api/mailboxes/forwarding', { method: 'POST', body: { ids: props.ids, forwardTo } })).then((r) => {
    if (!r) return;
    sentTo.value = forwardTo;
    result.value = { updated: r.updated ?? 0, failed: r.failed ?? [] };
    emit('done');
  });
}
</script>

<template>
  <Modal open title="Set forwarding" @close="emit('close')">
    <template v-if="!result">
      <div class="small">This changes forwarding for <b>{{ ids.length }} selected mailbox(es)</b>.</div>
      <Field label="Forward to" hint="Leave empty to turn forwarding off.">
        <input v-model="address" class="input" type="email" autocomplete="off" spellcheck="false" maxlength="254" placeholder="name@example.com">
      </Field>
      <div v-if="problem" class="small" style="color: var(--bad)">{{ problem }}</div>
      <Notice tone="plain">A copy of every incoming message is sent to this address. Each mailbox keeps its own copy.</Notice>
      <Notice v-if="tooMany" tone="warn">You can change up to 500 mailboxes at a time. Select fewer mailboxes.</Notice>
    </template>
    <template v-else>
      <Notice :tone="result.failed.length ? 'warn' : 'info'">
        <b>{{ result.updated }}</b> mailbox(es) updated.
        {{ sentTo ? `Forwarding to ${sentTo} is on.` : 'Forwarding is off.' }}
        <template v-if="result.failed.length"> {{ result.failed.length }} could not be changed.</template>
      </Notice>
      <div v-if="result.failed.length" class="table-wrap" style="max-height: 320px; overflow-y: auto">
        <table class="t">
          <thead><tr><th>Mailbox</th><th>Why it was not changed</th></tr></thead>
          <tbody>
            <tr v-for="x in result.failed" :key="x.id"><td class="mono nowrap">{{ x.email }}</td><td class="small" style="color: var(--bad)">{{ x.error }}</td></tr>
          </tbody>
        </table>
      </div>
    </template>
    <template #footer>
      <template v-if="!result">
        <button class="btn" @click="emit('close')">Cancel</button>
        <button class="btn primary" :disabled="busy || !!problem || tooMany || !ids.length" @click="apply"><span v-if="busy" class="spinner" />{{ clean ? 'Set forwarding' : 'Turn off forwarding' }}</button>
      </template>
      <button v-else class="btn primary" @click="emit('close')">Done</button>
    </template>
  </Modal>
</template>
