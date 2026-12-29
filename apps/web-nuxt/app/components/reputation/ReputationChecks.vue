<script setup lang="ts">
/** Blocklist results for one domain or IP: one pill per list, the list's raw answer as its tooltip. */
type Check = { list: string; status: string; response: string; logOnly?: boolean; alertOnly?: boolean };
defineProps<{ checks: Check[] }>();
const STATUS: Record<string, string> = { clean: 'ok', listed: 'failed', error: 'warning' };
/** A log-only list (UCEPROTECT levels 2 and 3) never pauses an IP, so a listing there is a warning, not a failure. */
const pill = (c: Check) => (c.logOnly && c.status === 'listed' ? 'warning' : STATUS[c.status]);
const name = (c: Check) => { const m = c.list.match(/^dnsbl-(\d)\.uceprotect/); return m ? `uceprotect-${m[1]}` : c.list.split('.')[0]; };
/** An alert-only list (SpamCop, PSBL) is a real listing that sends an alert but does not pause the IP. */
const note = (c: Check) => (c.status !== 'listed' ? '' : c.logOnly ? ' (log only)' : c.alertOnly ? ' (alert only)' : '');
const label = (c: Check) => `${name(c)} ${c.status}${note(c)}`;
</script>

<template>
  <span v-if="!checks.length" class="muted small">not checked</span>
  <div v-else class="row wrap" style="gap: 6px">
    <span v-for="c in checks" :key="c.list" :title="c.response"><Pill :value="pill(c)" :label="label(c)" /></span>
  </div>
</template>
