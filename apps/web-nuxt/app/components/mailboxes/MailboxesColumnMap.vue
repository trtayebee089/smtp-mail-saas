<script setup lang="ts">
/** How the uploaded headers were understood, so a wrong export (e.g. no password column) is caught before importing. */
const FIELD_LABEL: Record<string, string> = { fullName: 'Full name', imapPassword: 'IMAP password (must match)', email: 'Email', smtpPassword: 'Password', smtpHost: 'SMTP host', smtpPort: 'SMTP port', smtpSecurity: 'Encryption',
  smtpUsername: 'SMTP username', imapHost: 'IMAP host', imapPort: 'IMAP port', firstName: 'First name', lastName: 'Last name', dailyLimit: 'Daily limit', externalId: 'External id' };
defineProps<{ c: { layout?: string | null; mapped: Record<string, string>; ignored: string[]; missingRequired: string[] }; dryRun: boolean }>();
</script>

<template>
  <div class="stack" style="gap: 8px">
    <Notice v-if="c.layout" tone="info">Recognised a <b>{{ c.layout === 'instantly' ? 'Instantly' : 'Smartlead' }}</b> file (such as the ones Maildoso provides). Its daily-limit and warm-up columns are the tool's own settings, so they're ignored: the provider's daily limit and the warm-up ramp apply here.</Notice>
    <Notice v-if="dryRun" tone="plain"><b>Preview only.</b> Every row was validated against the inventory (duplicates, domains, capacity), then rolled back. Nothing was saved and no password was stored.</Notice>
    <Notice v-if="c.missingRequired.length > 0" tone="bad">Missing column{{ c.missingRequired.length > 1 ? 's' : '' }}: <b>{{ c.missingRequired.map((f) => FIELD_LABEL[f] ?? f).join(', ') }}</b>. Without passwords the mailboxes cannot be verified or used for sending.</Notice>
    <div class="row wrap" style="gap: 6px">
      <span v-for="(h, f) in c.mapped" :key="f" class="tag" :title="`CSV column &quot;${h}&quot;`">{{ FIELD_LABEL[f] ?? f }} ← <span class="mono">{{ h }}</span></span>
      <span v-for="h in c.ignored" :key="h" class="tag" style="opacity: 0.55" title="Not used">ignored: <span class="mono">{{ h }}</span></span>
    </div>
  </div>
</template>
