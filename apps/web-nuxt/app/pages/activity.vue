<script setup lang="ts">
const root = ref<HTMLDivElement | null>(null);
const body = ref<HTMLTableSectionElement | null>(null);
const f = reactive({ page: 1, action: '', actor: '' });
const list = useQuery<Paged<any>>(() => `/api/audit-logs${qs({ ...f, pageSize: 50 })}`, { poll: 15000 });
usePageEnter(root);
useRowsIn(body, () => `${list.data.value?.page}:${f.action}${f.actor}`);
const ACTIONS = ['auth', 'domain', 'mailbox', 'provisioning', 'provider', 'suppression', 'user', 'api_token'];
</script>

<template>
  <div ref="root" class="page stack">
    <PageHero icon="list" title="Who did what, and when" text="Every sensitive action is recorded here. Passwords and keys are never written to the log." />
    <div class="card" data-stagger>
      <div class="toolbar">
        <select v-model="f.action" class="select" @change="f.page = 1">
          <option value="">All actions</option>
          <option v-for="a in ACTIONS" :key="a" :value="a">{{ a }}.*</option>
        </select>
        <input v-model="f.actor" class="input" placeholder="Actor" @input="f.page = 1">
        <span class="spacer" /><span class="muted small">Secrets are redacted before audit entries are written.</span>
      </div>
      <div class="table-wrap">
        <table class="t">
          <thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Target</th><th>Details</th><th>IP</th></tr></thead>
          <tbody ref="body">
            <tr v-for="l in list.data.value?.items ?? []" :key="l.id">
              <td class="nowrap muted">{{ fmtDate(l.created_at) }}</td><td>{{ l.actor_label }}</td><td><span class="tag mono">{{ l.action }}</span></td>
              <td class="small muted">{{ l.target_type ? `${l.target_type}${l.target_id ? ` · ${String(l.target_id).slice(0, 8)}` : ''}` : '—' }}</td>
              <td class="mono small" style="max-width: 460px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap" :title="JSON.stringify(l.metadata)">{{ Object.keys(l.metadata).length ? JSON.stringify(l.metadata) : '' }}</td>
              <td class="muted small">{{ l.ip ?? '' }}</td>
            </tr>
          </tbody>
        </table>
        <Empty v-if="list.data.value && !list.data.value.items.length" title="No activity yet" />
      </div>
      <Pager v-if="list.data.value" :page="f.page" :page-size="50" :total="list.data.value.total" @page="f.page = $event" />
    </div>
  </div>
</template>
