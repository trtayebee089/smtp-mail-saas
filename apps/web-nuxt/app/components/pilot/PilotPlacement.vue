<script setup lang="ts">
/** Pilot → placement tests: the list, with the dialog to start one and the drawer with its results. */
const { can } = useAuth();
const list = useQuery<any[]>('/api/pilot/placement-tests', { poll: 5000 });
const creating = ref(false);
const openId = ref<string | null>(null);
const statusPill = (s: string) => (s === 'running' ? 'running' : s === 'completed' ? 'complete' : 'cancelled');
function created(id: string) { creating.value = false; list.reload(); openId.value = id; }
</script>

<template>
  <div class="stack" style="gap: 16px">
    <div class="row" data-stagger>
      <Notice tone="plain">Each test sends one probe from every chosen mailbox to every seed inbox through the normal sending engine, so limits and spacing apply. It then reads the seed inboxes over IMAP (read-only). Gmail tabs such as Promotions can't be seen over IMAP and count as inbox.</Notice>
      <button v-if="can('operator')" class="btn primary" style="flex: none" @click="creating = true"><Icon name="plus" />New placement test</button>
    </div>
    <div class="card" data-stagger>
      <Notice v-if="!list.data.value && list.error.value" tone="bad">{{ list.error.value }}</Notice>
      <div v-else-if="list.data.value?.length" class="table-wrap">
        <table class="t">
          <thead><tr><th>Test</th><th>Status</th><th style="width: 34%">Placement</th><th>Inbox</th><th>Spam</th><th>Missing</th><th>Pending</th><th>Created</th></tr></thead>
          <tbody>
            <tr v-for="t in list.data.value" :key="t.id" class="clickable" @click="openId = t.id">
              <td><b>{{ t.name }}</b><div class="muted small">{{ t.created_by_label }}</div></td>
              <td><Pill :value="statusPill(t.status)" :label="t.status" /></td>
              <td><div class="bar" style="height: 10px"><GrowBar :pct="(t.inbox / (t.total || 1)) * 100" cls="ok" /><GrowBar :pct="(t.spam / (t.total || 1)) * 100" cls="bad" /><GrowBar :pct="(t.missing / (t.total || 1)) * 100" cls="warn" /><GrowBar :pct="(t.send_failed / (t.total || 1)) * 100" cls="neutral" /></div></td>
              <td style="color: var(--ok); font-weight: 600">{{ t.inbox }}</td><td :style="t.spam ? 'color: var(--bad)' : undefined">{{ t.spam }}</td><td>{{ t.missing }}</td><td>{{ t.pending }}</td>
              <td class="muted nowrap">{{ fmtAgo(t.created_at) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <Empty v-else-if="list.data.value" title="No placement tests yet">Add seed inboxes first, then run a test from your pilot mailboxes.</Empty>
    </div>
    <PilotNewPlacement :open="creating" @close="creating = false" @done="created" />
    <PilotPlacementDrawer :id="openId" @close="openId = null" />
  </div>
</template>
