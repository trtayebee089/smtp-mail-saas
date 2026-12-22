<script setup lang="ts">
/**
 * Sending IPs of one of our own mail servers (owner only). Each domain is bound to a small fixed pool of IPs when
 * its first mailbox is created and keeps it; changing a pool is a manual, audited step on the domain itself.
 * A blocklisted IP is paused: its mail waits, nothing is re-routed, and only the owner resumes it.
 */
const props = defineProps<{ p: any }>();
const { data, reload } = useQuery<any>(() => `/api/providers/${props.p.id}/sending-ips`);
const { run, busy } = useAction();
const adding = ref(false);
const blank = () => ({ ip: '', transport: '', expectedPtr: '' });
const v = ref(blank());

function openAdd() {
  const used = new Set((data.value?.ips ?? []).map((i: any) => i.transport));
  let n = 1; while (used.has(`ip${n}`)) n++;
  v.value = { ...blank(), transport: `ip${n}` };
  adding.value = true;
}
const add = () => run(() => api(`/api/providers/${props.p.id}/sending-ips`, { method: 'POST', body: v.value }), 'IP added. Add it to SENDING_IPS on the mail server and restart it.')
  .then((r) => { if (r) { adding.value = false; reload(); } });
const toggle = (ip: any) => run(() => api(`/api/sending-ips/${ip.id}`, { method: 'PATCH', body: { active: !ip.active } }),
  ip.active ? 'New domains will no longer be placed on this IP; its domains stay on it' : 'IP takes new domains again').then(reload);
const setPool = (e: Event) => run(() => api(`/api/providers/${props.p.id}/sending-pool`, { method: 'PATCH', body: { size: Number((e.target as HTMLSelectElement).value) } }),
  'Pool size saved. It applies to domains that get their IPs from now on.').then(reload);
const pausing = ref<any>(null);
const pauseReason = ref('');
function openPause(ip: any) { pauseReason.value = ''; pausing.value = ip; }
const doPause = () => run(() => api(`/api/sending-ips/${pausing.value.id}/pause`, { method: 'POST', body: { reason: pauseReason.value } }),
  'IP paused. Mail of the mailboxes on it waits until you resume it.').then((r) => { if (r) { pausing.value = null; reload(); } });
const resume = (ip: any) => run(() => api(`/api/sending-ips/${ip.id}/resume`, { method: 'POST' }), 'IP resumed').then(reload);
</script>

<template>
  <div class="stack" style="gap: 10px">
    <div class="row"><div class="section-title" style="margin: 0">Sending IPs</div><span class="spacer" /><button class="btn sm" @click="openAdd"><Icon name="plus" />Add IP</button></div>
    <div class="muted small">Each domain gets a small fixed set of IPs, chosen by load when its first mailbox is created, and keeps it. Inside that set a mailbox always sends from the same IP. Nothing changes a domain's IPs automatically; you can change them from its domain page, with a reason.</div>
    <div v-if="data" class="row wrap">
      <span class="small">IPs per new domain</span>
      <select class="select" style="width: auto" :value="data.poolSize" :disabled="busy" @change="setPool">
        <option v-for="n in data.maxPoolSize" :key="n" :value="n">{{ n }}</option>
      </select>
      <span class="muted small">Domains that already have their IPs keep them.</span>
    </div>
    <Notice v-if="data?.ips?.some((i: any) => i.paused_at)" tone="bad">A sending IP is paused. Mail of the mailboxes on it is held back with a temporary error and is not sent from another IP. Fix the cause, get the IP delisted, then resume it.</Notice>
    <div v-if="data?.ips?.length" class="stack" style="gap: 8px">
      <div v-for="ip in data.ips" :key="ip.id" class="dns-rec">
        <div class="row wrap">
          <span class="mono" style="font-weight: 600">{{ ip.ip }}</span><span class="tag">{{ ip.transport ?? 'no name' }}</span>
          <Pill v-if="ip.last_checked_at" :value="ip.fcrdns_ok ? 'ok' : 'failed'" :label="ip.fcrdns_ok ? 'PTR ok' : 'PTR wrong'" />
          <Pill v-for="l in ip.listed_on" :key="l" value="failed" :label="`listed: ${l}`" />
          <Pill v-if="ip.paused_at" value="failed" label="paused" />
          <Pill v-if="!ip.active" value="paused" label="no new domains" />
          <span class="spacer" /><span class="muted small">{{ ip.domain_count }} domain(s)</span>
        </div>
        <div class="row wrap" style="margin-top: 6px">
          <span class="muted small">PTR / HELO</span><span class="mono small">{{ ip.expected_ptr ?? '—' }}</span>
          <span v-if="!ip.last_checked_at" class="muted small">· not checked yet</span>
          <span class="spacer" />
          <button v-if="ip.transport && !ip.paused_at" class="btn sm ghost" :disabled="busy" @click="openPause(ip)">Pause</button>
          <button v-if="ip.paused_at" class="btn sm" :disabled="busy" @click="resume(ip)">Resume</button>
          <button class="btn sm ghost" :disabled="busy" @click="toggle(ip)">{{ ip.active ? 'Stop new domains' : 'Take new domains' }}</button>
        </div>
        <div v-if="ip.paused_at" class="small" style="margin-top: 6px; color: var(--bad)">Paused {{ fmtDate(ip.paused_at) }}: {{ ip.paused_reason }}</div>
      </div>
    </div>
    <Notice v-else tone="plain">No named IPs: every domain sends from the server's main IP. Add IPs when one is not enough, each with its own reverse DNS.</Notice>
    <Notice v-if="data?.unboundDomains" tone="plain">{{ data.unboundDomains }} domain(s) have no IP yet; they get one when their first mailbox is created.</Notice>
    <template v-if="data?.env">
      <div class="muted small">On the mail server, set this in its environment, then restart it:</div>
      <div class="row"><code class="code" style="flex: 1">{{ data.env }}</code><CopyBtn :text="data.env" /></div>
    </template>
    <template v-if="data?.spf">
      <div class="muted small">SPF for all IPs: publish this TXT record at <b class="mono">{{ data.spf.name ?? 'the SPF include name set on this server' }}</b>, so every domain's <span class="mono">include:</span> covers each IP.</div>
      <div class="row"><code class="code" style="flex: 1">{{ data.spf.value }}</code><CopyBtn :text="data.spf.value" /></div>
    </template>

    <Modal :open="!!pausing" :title="`Pause ${pausing?.ip ?? ''}`" @close="pausing = null">
      <Notice tone="plain">While an IP is paused, the mailboxes that send through it get a temporary error and their mail is not sent from any other IP. {{ pausing?.domain_count }} domain(s) use this IP.</Notice>
      <Field label="Reason"><input v-model="pauseReason" class="input" placeholder="e.g. listed on a blocklist, investigating"></Field>
      <template #footer>
        <button class="btn" @click="pausing = null">Cancel</button>
        <button class="btn primary" :disabled="busy || pauseReason.trim().length < 5" @click="doPause">Pause IP</button>
      </template>
    </Modal>

    <Modal :open="adding" title="Add sending IP" @close="adding = false">
      <Notice tone="plain">The IP must be assigned to the mail server's host, with outbound port 25 open and reverse DNS (PTR) set to the hostname below. That hostname must also resolve back to the IP.</Notice>
      <div class="grid g-2">
        <Field label="IPv4 address"><input v-model="v.ip" class="input" placeholder="203.0.113.11"></Field>
        <Field label="Name on the mail server" hint="Letters, digits, - and _ (for example ip2)."><input v-model="v.transport" class="input"></Field>
        <Field label="Reverse DNS hostname (HELO)" hint="The PTR of this IP, for example mail2.example.com."><input v-model="v.expectedPtr" class="input" placeholder="mail2.example.com"></Field>
      </div>
      <template #footer>
        <button class="btn" @click="adding = false">Cancel</button>
        <button class="btn primary" :disabled="busy || !v.ip || !v.transport || !v.expectedPtr" @click="add">Add IP</button>
      </template>
    </Modal>
  </div>
</template>
