<script setup lang="ts">
/**
 * What a user pastes into Instantly, Smartlead or any other tool that takes SMTP/IMAP. The password is fetched only
 * on request (admins; audited on the server) and forgotten when the drawer closes or moves to another mailbox.
 */
const props = defineProps<{ m: any }>();
const { can } = useAuth();
const { run, busy } = useAction();
const password = ref<string | null>(null);
watch(() => props.m?.id, () => { password.value = null; });
onBeforeUnmount(() => { password.value = null; });

const SEC: Record<string, string> = { ssl: 'SSL/TLS', starttls: 'STARTTLS', none: 'None' };
const imapSecurity = computed(() => (props.m.imap_port === 993 ? 'SSL/TLS' : props.m.imap_port === 143 ? 'STARTTLS' : '—'));
const rows = computed(() => [
  { label: 'Email address', value: props.m.email },
  { label: 'Username', value: props.m.smtp_username ?? props.m.email },
  { label: 'SMTP host', value: props.m.smtp_host },
  { label: 'SMTP port', value: props.m.smtp_port != null ? String(props.m.smtp_port) : null },
  { label: 'SMTP security', value: SEC[props.m.smtp_security] ?? props.m.smtp_security },
  { label: 'IMAP host', value: props.m.imap_host },
  { label: 'IMAP port', value: props.m.imap_port != null ? String(props.m.imap_port) : null },
  { label: 'IMAP security', value: props.m.imap_host ? imapSecurity.value : null },
]);
const allText = computed(() => [
  ...rows.value.filter((r) => r.value).map((r) => `${r.label}: ${r.value}`),
  `Password: ${password.value ?? '(hidden: reveal it first)'}`,
].join('\n'));

const reveal = () => run(() => api<{ password: string }>(`/api/mailboxes/${props.m.id}/reveal-password`, { method: 'POST' }))
  .then((r) => { if (r) password.value = r.password; });
</script>

<template>
  <div class="card conn">
    <div class="card-h"><Icon name="key" /><h3>Connection settings</h3><span class="spacer" /><CopyBtn :text="allText" /></div>
    <div class="card-b stack" style="gap: 10px">
      <div class="muted small">Paste these into Instantly, Smartlead or any tool that accepts SMTP/IMAP. For many mailboxes at once, use the Instantly or Smartlead file on the Mailboxes page.</div>
      <dl class="kv">
        <template v-for="r in rows" :key="r.label">
          <dt>{{ r.label }}</dt>
          <dd class="row"><span class="mono">{{ r.value ?? '—' }}</span><span class="spacer" /><CopyBtn v-if="r.value" :text="r.value" /></dd>
        </template>
        <dt>Password</dt>
        <dd class="row">
          <span v-if="password" class="mono">{{ password }}</span>
          <span v-else-if="!m.has_credential" style="color: var(--bad)">not stored</span>
          <span v-else class="mono muted">••••••••••••</span>
          <span class="spacer" />
          <CopyBtn v-if="password" :text="password" />
          <button v-else-if="m.has_credential && can('admin')" class="btn sm" :disabled="busy" @click="reveal"><Icon name="eye" />Reveal</button>
          <button v-if="password" class="btn sm ghost" @click="password = null">Hide</button>
        </dd>
      </dl>
      <div v-if="m.has_credential && !can('admin')" class="muted small">Ask an admin to reveal the password.</div>
      <div v-if="password" class="muted small">Shown to you only. Each reveal is recorded in the activity log.</div>
    </div>
  </div>
</template>
