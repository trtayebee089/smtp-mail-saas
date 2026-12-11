<script setup lang="ts">
/** The three routes for one domain (API, Domain Connect, copy-paste records), from GET /api/domains/:id/dns/connect. */
const props = defineProps<{ o: any }>();
const emit = defineEmits<{ reload: [] }>();
const { can } = useAuth();
const { run, busy } = useAction();
const toast = useToast();
const dc = computed(() => props.o.domainConnect);
const best = computed(() => props.o.recommended as string);
function startDc() {
  run(() => api<any>(`/api/domains/${props.o.domain.id}/dns/domain-connect`, { method: 'POST' })).then((r) => {
    if (r?.url) { toast('ok', `Opening ${r.providerName}…`); window.location.assign(r.url); }
  });
}
function linkTo(accountId: string) {
  run(() => api(`/api/domains/${props.o.domain.id}/dns-link`, { method: 'POST', body: { accountId } }), 'Zone linked (read-only until writes are enabled)').then(() => emit('reload'));
}
const canCopy = (r: any) => !r.present && !r.value.startsWith('(') && !r.value.startsWith('merge');
</script>

<template>
  <div class="stack" style="gap: 12px">
    <Notice v-if="o.upToDate" tone="info">All required records are already visible in public DNS.</Notice>
    <Notice v-else tone="plain">{{ o.manual.missing }} record{{ o.manual.missing === 1 ? '' : 's' }} still missing in public DNS. Recommended route: <b>{{ MODE_LABEL[best]?.label }}</b>.</Notice>

    <div :class="['dns-opt', best === 'api' ? 'best' : '']">
      <div class="row"><Icon name="server" /><b>Through the provider's API</b><span v-if="o.api.linked" class="pill ok">linked</span><span class="spacer" /><span v-if="best === 'api'" class="pill accent">recommended</span></div>
      <div v-if="o.api.linked" class="muted small">Linked to <b>{{ o.api.linked.name }}</b>{{ o.api.linked.allow_writes ? '' : ' (read-only: an owner must enable writes before changes are applied)' }}. Use <b>Plan &amp; history</b> for the reviewed change plan, or <b>Records</b> to manage the zone.</div>
      <div v-else-if="!o.detected.apiSupported" class="muted small">{{ o.detected.label ?? 'This DNS host' }} has no API adapter here. Use Domain Connect or the records below.</div>
      <div v-else-if="o.api.candidates.length" class="stack" style="gap: 6px">
        <div class="muted small">Pick the {{ o.detected.label }} account that holds this zone (lookup only, nothing is written):</div>
        <div class="row wrap"><button v-for="a in o.api.candidates" :key="a.id" class="btn sm" :disabled="busy || !can('admin')" @click="linkTo(a.id)">{{ a.name }}</button></div>
      </div>
      <div v-else class="muted small">Add a {{ o.detected.label }} API account under <NuxtLink to="/settings">Settings → DNS accounts</NuxtLink>, then run <b>Detect &amp; link all</b>.</div>
    </div>

    <div :class="['dns-opt', best === 'domain_connect' ? 'best' : '']">
      <div class="row"><Icon name="zap" /><b>Domain Connect</b><Pill :value="dc.status === 'available' ? 'ok' : dc.status === 'error' ? 'failed' : 'disabled'" :label="dc.status.replace('_', ' ')" /><span class="spacer" /><span v-if="best === 'domain_connect'" class="pill accent">recommended</span></div>
      <div class="muted small">{{ dc.message }}</div>
      <template v-if="dc.status === 'available'">
        <Notice v-for="s in o.skippedGroups" :key="s.group" tone="warn">{{ s.group.toUpperCase() }}: {{ s.reason }}</Notice>
        <div v-if="can('admin')"><button class="btn sm primary" :disabled="busy || !dc.groups?.length" @click="startDc"><Icon name="zap" />Connect with {{ dc.providerName }} ({{ dc.groups?.join(', ').toUpperCase() }})</button></div>
        <div class="muted small">You'll be sent to {{ dc.providerName }}, which shows the exact changes and asks the domain owner to approve. SPF is merged into the existing record; existing MX and DMARC are never replaced.</div>
      </template>
    </div>

    <div :class="['dns-opt', best === 'manual' ? 'best' : '']">
      <div class="row"><Icon name="list" /><b>Records to add by hand</b><span class="spacer" /><span v-if="best === 'manual'" class="pill accent">recommended</span></div>
      <div class="muted small">Paste these at {{ o.detected.label ?? 'your DNS host' }}. Use exactly one SPF record per domain.</div>
      <div class="table-wrap">
        <table class="t">
          <thead><tr><th>Type</th><th>Host</th><th>Value</th><th /></tr></thead>
          <tbody>
            <tr v-for="(r, i) in o.manual.records" :key="i">
              <td class="nowrap"><b>{{ r.type }}</b><div v-if="r.priority !== undefined" class="muted small">prio {{ r.priority }}</div></td>
              <td class="mono small">{{ r.host }}</td>
              <td><code class="code">{{ r.value }}</code><div v-if="r.note" class="muted small" style="margin-top: 4px">{{ r.note }}</div></td>
              <td class="nowrap"><span v-if="r.present" class="pill ok">in DNS</span><span v-else class="pill warn">missing</span> <CopyBtn v-if="canCopy(r)" :text="r.value" /></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    <div class="muted small">Nameservers: <span class="mono">{{ o.detected.nameservers.join(', ') || '—' }}</span></div>
  </div>
</template>
