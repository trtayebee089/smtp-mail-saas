<script setup lang="ts">
const props = defineProps<{ open: boolean; providers: any[] }>();
const emit = defineEmits<{ close: []; done: [] }>();
const blank = () => ({ email: '', providerId: '', smtpHost: '', smtpPort: '', smtpSecurity: '', smtpUsername: '', smtpPassword: '', imapHost: '', imapPort: '', dailyLimit: '', firstName: '', lastName: '' });
const v = reactive(blank());
const { run, busy } = useAction();
const p = computed(() => props.providers.find((x) => x.id === v.providerId));
function submit() {
  run(() => api('/api/mailboxes', { method: 'POST', body: {
    email: v.email, providerId: v.providerId, smtpPassword: v.smtpPassword, smtpHost: v.smtpHost || null, smtpPort: v.smtpPort ? Number(v.smtpPort) : null,
    smtpSecurity: v.smtpSecurity || null, smtpUsername: v.smtpUsername || null, imapHost: v.imapHost || null, imapPort: v.imapPort ? Number(v.imapPort) : null,
    dailyLimit: v.dailyLimit ? Number(v.dailyLimit) : null, firstName: v.firstName || null, lastName: v.lastName || null, verify: true,
  } }), 'Mailbox registered; verification queued').then((r) => { if (r) { Object.assign(v, blank()); emit('done'); } });
}
</script>

<template>
  <Modal :open="open" wide title="Register an existing mailbox" @close="emit('close')">
    <Notice>Use this for a mailbox that already exists at a provider (for example one of our Maildoso mailboxes). It is verified by SMTP connect, TLS and AUTH plus DNS before it is marked Active. To create new mailboxes, use Provisioning.</Notice>
    <div class="grid g-2">
      <Field label="Email address"><input v-model="v.email" class="input"></Field>
      <Field label="Provider"><select v-model="v.providerId" class="select"><option value="">Select…</option><option v-for="x in providers" :key="x.id" :value="x.id">{{ x.name }}</option></select></Field>
      <Field label="SMTP host" :hint="p?.smtp_host ? `Default: ${p.smtp_host}` : undefined"><input v-model="v.smtpHost" class="input"></Field>
      <div class="grid g-2">
        <Field label="Port" :hint="p?.smtp_port ? `Default ${p.smtp_port}` : undefined"><input v-model="v.smtpPort" class="input" type="number"></Field>
        <Field label="Encryption">
          <select v-model="v.smtpSecurity" class="select"><option value="">{{ p?.smtp_security ? `Default (${p.smtp_security})` : 'Select…' }}</option><option value="starttls">STARTTLS</option><option value="ssl">SSL/TLS</option></select>
        </Field>
      </div>
      <Field label="SMTP username" hint="Defaults to the email address."><input v-model="v.smtpUsername" class="input"></Field>
      <Field label="SMTP password" hint="Encrypted immediately; never displayed again."><input v-model="v.smtpPassword" class="input" type="password" autocomplete="new-password"></Field>
      <Field label="IMAP host"><input v-model="v.imapHost" class="input"></Field>
      <Field label="Daily sending limit" :hint="p ? `Provider default ${p.default_daily_limit}` : undefined"><input v-model="v.dailyLimit" class="input" type="number"></Field>
    </div>
    <template #footer>
      <button class="btn" @click="emit('close')">Cancel</button>
      <button class="btn primary" :disabled="busy || !v.email || !v.providerId || !v.smtpPassword" @click="submit">Register &amp; verify</button>
    </template>
  </Modal>
</template>
