<script setup lang="ts">
/**
 * Add a domain by name only. The server detects the DNS host (nameservers), the registrar (RDAP) and the mail provider
 * (current MX, or the only provider), then this dialog shows the records still to add. Nothing writes DNS.
 */
type Setup = {
  error?: string;
  dnsHost: { detected: string | null; link: string; account: string | null; message: string | null } | null;
  registrar: { status: string; value?: string; message?: string };
  provider: { status: string; id?: string; name?: string; message: string; candidates?: Array<{ id: string; name: string }> };
  connect: any;
};
const LINK_TEXT: Record<string, string> = {
  linked: 'linked to your API account (read-only)', already_linked: 'already linked', no_account: 'no API account for it yet',
  no_api: 'records are added by hand or Domain Connect', not_found: 'zone not found in your API accounts', error: 'lookup failed',
};

defineProps<{ open: boolean; providers: any[] }>();
const { can } = useAuth();
const emit = defineEmits<{ close: []; done: [] }>();
const blank = () => ({ name: '', providerId: '', mailboxCapacity: '', notes: '' });
const v = reactive(blank());
const more = ref(false);
const res = ref<{ id: string; name: string; setup: Setup } | null>(null);
const { run, busy } = useAction();

function close() {
  if (res.value) emit('done');
  res.value = null; Object.assign(v, blank()); more.value = false;
  emit('close');
}
function submit() {
  run(() => api<any>('/api/domains', { method: 'POST', body: {
    name: v.name.trim(), providerId: v.providerId || null, mailboxCapacity: v.mailboxCapacity ? Number(v.mailboxCapacity) : undefined, notes: v.notes || null,
  } })).then((r) => { if (r) res.value = { id: r.id, name: r.name, setup: r.setup }; });
}
function rerun() {
  const cur = res.value; if (!cur) return;
  run(() => api<Setup>(`/api/domains/${cur.id}/auto-setup`, { method: 'POST' })).then((s) => { if (s) res.value = { ...cur, setup: s }; });
}
function recheck() {
  const cur = res.value; if (!cur) return;
  run(() => api<any>(`/api/domains/${cur.id}/dns/connect?refresh=true`)).then((c) => { if (c) res.value = { ...cur, setup: { ...cur.setup, connect: c } }; });
}
function choose(providerId: string) {
  const cur = res.value; if (!cur) return;
  run(() => api(`/api/domains/${cur.id}`, { method: 'PATCH', body: { providerId } })).then((ok) => { if (ok) rerun(); });
}
function next() {
  const id = res.value!.id;
  close();
  navigateTo(`/provisioning?domain=${id}`);
}
function onEnter() { if (v.name.trim() && !busy.value) submit(); }

const s = computed(() => res.value?.setup);
const registrarDetail = computed(() => {
  const r = s.value?.registrar; if (!r) return '';
  return r.status === 'found' ? 'From the registry (RDAP)' : r.status === 'kept' ? 'As entered' : r.message ?? '';
});
const dnsDetail = computed(() => s.value?.connect?.detected?.error ?? (s.value?.dnsHost ? `From the nameservers · ${LINK_TEXT[s.value.dnsHost.link] ?? s.value.dnsHost.link}` : ''));
</script>

<template>
  <Modal v-if="res && s" :open="open" wide :title="`${res.name} added`" @close="close">
    <Notice v-if="s.error" tone="warn">The domain was added, but automatic detection failed: {{ s.error }}. <button class="link" @click="rerun">Try again</button></Notice>
    <template v-else>
      <div class="setup-grid">
        <DomainsSetupRow icon="dns" label="DNS host" :ok="!!s.connect?.detected?.kind && !s.connect?.detected?.error" :value="s.dnsHost?.detected ?? 'Not detected'" :detail="dnsDetail" />
        <DomainsSetupRow icon="globe" label="Registrar" :ok="s.registrar.status === 'found' || s.registrar.status === 'kept'" :value="s.registrar.value ?? 'Unknown'" :detail="registrarDetail" />
        <DomainsSetupRow icon="server" label="Mail server" :ok="!!s.provider.id" :value="s.provider.name ?? (s.provider.status === 'choose' && can('owner') ? 'Choose one' : 'Not set up yet')"
          :detail="s.provider.id || can('owner') ? s.provider.message : 'The platform owner needs to set a default mail server before mailboxes can be created.'">
          <div v-if="s.provider.status === 'choose' && can('owner')" class="row wrap" style="margin-top: 6px">
            <button v-for="c in s.provider.candidates" :key="c.id" class="btn sm" :disabled="busy" @click="choose(c.id)">{{ c.name }}</button>
          </div>
        </DomainsSetupRow>
      </div>
      <template v-if="s.connect">
        <div class="section-title" style="margin: 6px 0 0">Add these DNS records</div>
        <DnsConnectPanel :o="s.connect" @reload="recheck" />
      </template>
    </template>
    <template #footer>
      <button class="btn" :disabled="busy" @click="recheck"><Icon name="refresh" />Check DNS again</button>
      <button class="btn" @click="close">Done</button>
      <button class="btn primary" :disabled="!s.provider?.id" :title="s.provider?.id ? undefined : 'No mail server is assigned yet'" @click="next">Next: create mailboxes →</button>
    </template>
  </Modal>

  <Modal v-else :open="open" title="Add domain" @close="close">
    <Field label="Domain name" hint="e.g. example.com. The DNS host and registrar are detected automatically.">
      <input v-model="v.name" class="input" autofocus placeholder="example.com" @keydown.enter="onEnter">
    </Field>
    <DomainsSetupProgress v-if="busy" />
    <div><button type="button" class="link small" @click="more = !more">{{ more ? 'Hide options' : 'More options' }}</button></div>
    <div v-if="more" class="grid g-2">
      <Field v-if="can('owner')" label="Mail server" hint="Leave on automatic (the default server) unless you know better.">
        <select v-model="v.providerId" class="select"><option value="">Automatic</option><option v-for="p in providers" :key="p.id" :value="p.id">{{ p.name }}</option></select>
      </Field>
      <Field label="Mailbox capacity" hint="Defaults to the mail server's per-domain maximum."><input v-model="v.mailboxCapacity" class="input" type="number" min="0"></Field>
      <Field label="Notes"><textarea v-model="v.notes" class="textarea" rows="2" style="font-family: inherit" /></Field>
    </div>
    <Notice tone="plain">Adding a domain never changes its DNS. Next you'll see the exact records to add.</Notice>
    <template #footer>
      <button class="btn" @click="close">Cancel</button>
      <button class="btn primary" :disabled="busy || !v.name.trim()" @click="submit">{{ busy ? 'Detecting…' : 'Add domain' }}</button>
    </template>
  </Modal>
</template>
