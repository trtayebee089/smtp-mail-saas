<script setup lang="ts">
const props = defineProps<{ open: boolean }>();
const emit = defineEmits<{ close: []; done: [id: string] }>();
const boxes = useQuery<any[]>(() => (props.open ? '/api/v1/mailboxes/sendable' : null));
const blank = () => ({ name: '', fromName: '', replyTo: '', subject: '', text: 'Hi {{first_name}},\n\n', physicalAddress: '', consentBasis: '', consentConfirmed: false });
const v = ref(blank());
const selected = ref<Set<string>>(new Set());
const rcptText = ref('');
const validation = ref<any>(null);
const { run, busy } = useAction();
// Kept in script so the braces are shown as typed instead of being read as a template expression.
const SUBJECT_HINT = 'Variables: {{first_name}}, {{name}}, {{email}}, or any CSV column';

const list = computed<any[]>(() => boxes.data.value ?? []);
const recipients = computed(() => parseRecipients(rcptText.value));
const capacity = computed(() => list.value.filter((b) => selected.value.has(b.id)).reduce((s, b) => s + Number(b.remaining_today), 0));
const allSelected = computed(() => list.value.length > 0 && list.value.every((b) => selected.value.has(b.id)));
const ready = computed(() => !!(v.value.name && v.value.fromName && v.value.subject && v.value.text && v.value.physicalAddress.length >= 10 && v.value.consentBasis.length >= 10 && v.value.consentConfirmed && selected.value.size && recipients.value.length));
// A changed recipient list invalidates the last validation result.
watch(rcptText, () => { validation.value = null; });

function selectAll(e: Event) { selected.value = (e.target as HTMLInputElement).checked ? new Set(list.value.map((b) => b.id)) : new Set(); }
function validate() {
  run(() => api('/api/v1/recipients/validate', { method: 'POST', body: { recipients: recipients.value } })).then((r) => { if (r) validation.value = r; });
}
function submit(start: boolean) {
  run(() => api<any>('/api/v1/campaigns', { method: 'POST', body: { ...v.value, replyTo: v.value.replyTo || null, consentConfirmed: v.value.consentConfirmed || undefined, mailboxIds: [...selected.value], recipients: recipients.value, start } }),
    (r: any) => `Campaign created: ${r.validation.summary.sendable} recipients${start ? ', sending started' : ' (draft)'}`)
    .then((r) => {
      if (!r) return;
      v.value = blank(); rcptText.value = ''; selected.value = new Set();
      validation.value = null;
      emit('done', r.campaign.id);
    });
}
</script>

<template>
  <Modal :open="open" wide title="New campaign" @close="emit('close')">
    <div class="grid g-2">
      <Field label="Campaign name"><input v-model="v.name" class="input"></Field>
      <Field label="From name" hint="Shown as the sender; the address is the mailbox itself."><input v-model="v.fromName" class="input"></Field>
      <Field label="Subject" :hint="SUBJECT_HINT"><input v-model="v.subject" class="input"></Field>
      <Field label="Reply-To (optional)"><input v-model="v.replyTo" class="input" type="email"></Field>
    </div>
    <Field label="Plain-text body" hint="Plain text is recommended. The unsubscribe link and your postal address are added automatically.">
      <textarea v-model="v.text" class="textarea" rows="7" style="font-family: var(--font); font-size: 13.5px" />
    </Field>
    <div class="grid g-2">
      <Field label="Postal address (sender identification)"><input v-model="v.physicalAddress" class="input" placeholder="Street, city, postcode, country"></Field>
      <Field label="Consent basis" hint="How did these recipients agree to receive this?"><input v-model="v.consentBasis" class="input" placeholder="Opted in via … on …"></Field>
    </div>

    <div class="section-title" style="margin: 4px 0 0">Authorised sending mailboxes</div>
    <div v-if="list.length" class="card table-wrap" style="max-height: 200px; overflow-y: auto">
      <table class="t">
        <thead><tr><th class="w-check"><input type="checkbox" :checked="allSelected" @change="selectAll"></th><th>Mailbox</th><th>Sent today</th><th>Remaining today</th></tr></thead>
        <tbody>
          <tr v-for="b in list" :key="b.id" class="clickable" @click="selected = toggleIn(selected, b.id)">
            <td><input type="checkbox" readonly :checked="selected.has(b.id)"></td><td class="mono">{{ b.email }}</td><td>{{ b.mailbox_sent_today }} / {{ b.daily_limit }}</td><td>{{ b.remaining_today }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <Notice v-else-if="boxes.error.value" tone="bad">{{ boxes.error.value }}</Notice>
    <Notice v-else-if="boxes.data.value" tone="warn">No mailboxes are active for sending. Provision or verify mailboxes first; only Active mailboxes with SMTP auth OK can send.</Notice>

    <div class="section-title" style="margin: 4px 0 0">Recipients</div>
    <CsvInput v-model="rcptText" :placeholder="'email,name,first_name\nana@example.com,Ana Lee,Ana\n\n…or one address per line'" />
    <div class="row wrap">
      <span class="muted small">{{ recipients.length }} parsed · today's capacity on selected mailboxes: {{ capacity }}{{ recipients.length > capacity && selected.size ? ' (the rest wait for the next days)' : '' }}</span>
      <span class="spacer" />
      <button class="btn sm" :disabled="busy || !recipients.length" @click="validate"><Icon name="shield" />Validate &amp; check suppressions</button>
    </div>
    <div v-if="validation" class="row wrap"><span class="pill ok">{{ validation.summary.sendable }} sendable</span><span class="pill bad">{{ validation.summary.invalid }} invalid</span><span class="pill warn">{{ validation.summary.duplicates }} duplicates</span><span class="pill">{{ validation.summary.suppressed }} suppressed</span></div>
    <label class="check"><input v-model="v.consentConfirmed" type="checkbox">I confirm every recipient has consented to receive this email, and that this campaign follows applicable law and provider terms.</label>
    <template #footer>
      <button class="btn" @click="emit('close')">Cancel</button>
      <button class="btn" :disabled="busy || !ready" @click="submit(false)">Save as draft</button>
      <button class="btn primary" :disabled="busy || !ready" @click="submit(true)"><Icon name="play" />Create &amp; start</button>
    </template>
  </Modal>
</template>
