<script setup lang="ts">
/** Deployment check for our own mail server: open relay, TLS, AUTH, PTR. Read-only; never sends a message. */
const CHECK_LABEL: Record<string, string> = { pass: 'pass', warn: 'warning', fail: 'fail', skip: 'skipped' };
const props = defineProps<{ p: any; canRun: boolean; busy: boolean }>();
const emit = defineEmits<{ run: [] }>();
const r = computed(() => props.p.server_check);
</script>

<template>
  <div class="stack" style="gap: 8px">
    <div class="section-title" style="margin: 0">Mail server check</div>
    <div class="row wrap">
      <Pill v-if="r" :value="r.ready ? 'ok' : 'failed'" :label="r.ready ? 'ready' : 'not ready'" />
      <span v-if="r" class="muted small">{{ fmtAgo(p.server_checked_at) }}{{ r.ip ? ` · IP ${r.ip}` : ' · no sending IP linked' }}</span>
      <span class="spacer" />
      <button v-if="canRun" class="btn sm nowrap" :disabled="busy || !p.smtp_host" @click="emit('run')"><Icon name="shield" />{{ r ? 'Re-run check' : 'Run check' }}</button>
    </div>
    <div v-if="!r" class="muted small">Checks the banner, STARTTLS and certificate, that the server is <b>not an open relay</b>, that AUTH needs TLS, that unauthenticated submission is refused, IMAP TLS, and reverse DNS of the linked sending IP. It never sends a message.</div>
    <div v-else class="table-wrap">
      <table class="t"><tbody>
        <tr v-for="c in r.checks" :key="c.id">
          <td style="width: 92px"><Pill :value="c.status === 'skip' ? 'not_attempted' : c.status" :label="CHECK_LABEL[c.status]" /></td>
          <td><div style="font-weight: 600">{{ c.label }}</div><div class="muted small">{{ c.detail }}</div></td>
        </tr>
      </tbody></table>
    </div>
  </div>
</template>
