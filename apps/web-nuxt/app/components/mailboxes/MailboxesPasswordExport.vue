<script setup lang="ts">
/**
 * Owner-only download of a ready-to-import Instantly/Smartlead file WITH passwords, like the files Maildoso provides.
 * The server re-checks the role and the typed phrase, sends it with no-store, and logs who exported how many (never the values).
 */
const CONFIRM = 'INCLUDE PASSWORDS';
const props = defineProps<{ format: 'instantly' | 'smartlead'; scope: Record<string, unknown>; scopeLabel: string }>();
const emit = defineEmits<{ close: [] }>();
const typed = ref('');
const { run, busy } = useAction();
const tool = computed(() => (props.format === 'instantly' ? 'Instantly' : 'Smartlead'));
function download() {
  run(() => api<string>(`/api/mailboxes/export/${props.format}.csv`, { method: 'POST', body: { confirm: typed.value, ...props.scope } }), `${tool.value} file downloaded. Delete it once imported.`)
    .then((csv) => {
      if (typeof csv !== 'string') return;
      const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
      const a = document.createElement('a');
      a.href = url; a.download = `mailboxes-${props.format}-with-passwords-${new Date().toISOString().slice(0, 10)}.csv`;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
      emit('close');
    });
}
</script>

<template>
  <Modal open :title="`${tool} file with passwords`" @close="emit('close')">
    <Notice tone="warn">This file holds the <b>login password of {{ scopeLabel }}</b> in plain text, the same as the files Maildoso provides. Anyone with the file can send as these mailboxes.</Notice>
    <ul class="small" style="margin: 0; padding-left: 18px; line-height: 1.7">
      <li>Import it into {{ tool }} straight away, then delete it. Don't email it or put it in a shared drive.</li>
      <li>The export is recorded in the Activity log (who, when, how many); the passwords are not.</li>
      <li>Prefer <b>Send to tool</b>: it hands the passwords to {{ tool }} through its API without any file.</li>
      <li>Tool warm-up is set to off, as in our API push.</li>
    </ul>
    <Field :label="`Type ${CONFIRM} to continue`"><input v-model="typed" class="input mono" autocomplete="off" :placeholder="CONFIRM"></Field>
    <template #footer>
      <button class="btn" @click="emit('close')">Cancel</button>
      <button class="btn danger" :disabled="busy || typed !== CONFIRM" @click="download"><Icon name="download" />Download</button>
    </template>
  </Modal>
</template>
