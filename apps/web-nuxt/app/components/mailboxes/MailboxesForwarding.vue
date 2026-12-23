<script setup lang="ts">
/** Forwarding of one mailbox: a copy of incoming mail goes to one other address. Admins and owners can change it. */
const props = defineProps<{ m: any }>();
const emit = defineEmits<{ changed: [] }>();
const { can } = useAuth();
const { run, busy } = useAction();
const address = ref('');
watch(() => [props.m?.id, props.m?.forward_to], () => { address.value = props.m?.forward_to ?? ''; }, { immediate: true });

const clean = computed(() => address.value.trim().toLowerCase());
const problem = computed(() => forwardingProblem(clean.value, props.m?.email));
const unchanged = computed(() => clean.value === (props.m?.forward_to ?? ''));

function put(forwardTo: string | null, ok: string) {
  return run(() => api(`/api/mailboxes/${props.m.id}/forwarding`, { method: 'PUT', body: { forwardTo } }), ok).then((r) => { if (r) emit('changed'); });
}
const save = () => put(clean.value, `Forwarding to ${clean.value} is on`);
function turnOff() {
  if (!confirm(`Stop forwarding mail of ${props.m.email}?`)) return;
  put(null, 'Forwarding is off');
}
</script>

<template>
  <div class="stack" style="gap: 10px">
    <dl class="kv">
      <dt>Forwards to</dt>
      <dd><span v-if="m.forward_to" class="mono">{{ m.forward_to }}</span><span v-else class="muted">Off</span></dd>
    </dl>
    <template v-if="can('admin')">
      <div class="row">
        <input v-model="address" class="input" type="email" autocomplete="off" spellcheck="false" maxlength="254" placeholder="name@example.com" style="flex: 1" @keydown.enter="!busy && clean && !problem && !unchanged && save()">
        <button class="btn sm" :disabled="busy || !clean || !!problem || unchanged" @click="save">Save</button>
        <button v-if="m.forward_to" class="btn sm" :disabled="busy" @click="turnOff">Turn off</button>
      </div>
      <div v-if="clean && problem" class="small" style="color: var(--bad)">{{ problem }}</div>
    </template>
    <div class="muted small">A copy of every incoming message is sent to this address. The mailbox keeps its own copy.</div>
  </div>
</template>
