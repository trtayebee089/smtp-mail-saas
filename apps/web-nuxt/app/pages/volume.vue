<script setup lang="ts">
/** Mailboxes x days: how many messages each mailbox sent per day (UTC), against its daily limit. */
type Row = { id: string; email: string; domain_name: string | null; daily_limit: number; available: boolean; counts: number[] | null; total: number | null };
type VolumePage = { days: string[]; items: Row[]; total: number; page: number; pageSize: number };
const RANGES = [{ id: '7', label: '7 days' }, { id: '14', label: '14 days' }, { id: '30', label: '30 days' }];
const root = ref<HTMLDivElement | null>(null);
const body = ref<HTMLTableSectionElement | null>(null);
const f = reactive({ days: '7', search: '', domainId: '', page: 1 });
const pageSize = 50;
const list = useQuery<VolumePage>(() => `/api/volume${qs({ days: f.days, search: f.search, domainId: f.domainId, page: f.page, pageSize })}`, { poll: 60000 });
const domains = useQuery<Paged<any>>('/api/domains?pageSize=200&sort=name&dir=asc');
const openId = ref<string | null>(null);
usePageEnter(root);
useRowsIn(body, () => `${list.data.value?.page}:${list.data.value?.total}:${f.days}`);
watch(() => f.days, () => { f.page = 1; });

const days = computed(() => list.data.value?.days ?? []);
const items = computed(() => list.data.value?.items ?? []);
const anyUnavailable = computed(() => items.value.some((r) => !r.available || !r.counts));
const atLimit = (r: Row, n: number) => r.daily_limit > 0 && n >= r.daily_limit;
const dayLabel = (day: string) => new Date(`${day}T00:00:00Z`).toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });
</script>

<template>
  <div ref="root" class="page stack">
    <PageHero icon="chart" title="Sending volume" text="See how many messages each mailbox sent on each day, next to its daily limit. Open a mailbox for its details." />
    <div class="card" data-stagger>
      <div class="toolbar">
        <div class="row" style="position: relative">
          <span style="position: absolute; left: 10px; color: var(--muted); display: flex"><Icon name="search" :size="15" /></span>
          <input v-model="f.search" class="input" style="padding-left: 32px; width: 240px" placeholder="Search email" @input="f.page = 1">
        </div>
        <select v-model="f.domainId" class="select" @change="f.page = 1"><option value="">All domains</option><option v-for="d in domains.data.value?.items ?? []" :key="d.id" :value="d.id">{{ d.name }}</option></select>
        <span class="spacer" />
        <Seg v-model="f.days" :options="RANGES" />
      </div>
      <Notice v-if="list.error.value && !list.data.value" tone="warn" style="margin: 14px">Sending volume could not be loaded. {{ list.error.value }}</Notice>
      <div class="table-wrap">
        <table class="t vol-t">
          <thead><tr>
            <th class="sticky-col">Mailbox</th>
            <th class="num">Daily limit</th>
            <th v-for="d in days" :key="d" class="num" :title="d">{{ dayLabel(d) }}</th>
            <th class="num">Total</th>
          </tr></thead>
          <tbody ref="body">
            <tr v-for="r in items" :key="r.id" class="clickable" @click="openId = r.id">
              <td class="nowrap sticky-col"><div class="mono" style="font-weight: 600">{{ r.email }}</div><div class="muted small">{{ r.domain_name }}</div></td>
              <td class="num">{{ r.daily_limit.toLocaleString() }}</td>
              <template v-if="r.available && r.counts">
                <td v-for="(d, i) in days" :key="d" :class="['num', atLimit(r, r.counts[i] ?? 0) ? 'at-limit' : '', !(r.counts[i] ?? 0) ? 'na' : '']" :title="atLimit(r, r.counts[i] ?? 0) ? 'Daily limit reached' : undefined">{{ (r.counts[i] ?? 0).toLocaleString() }}</td>
                <td class="num" style="font-weight: 600">{{ (r.total ?? 0).toLocaleString() }}</td>
              </template>
              <template v-else>
                <td v-for="d in days" :key="d" class="num na" title="Sending counts are not available for this mailbox">n/a</td>
                <td class="num na">n/a</td>
              </template>
            </tr>
          </tbody>
        </table>
        <Empty v-if="!list.loading.value && !list.error.value && !items.length" title="No mailboxes match">Change the search or the domain filter.</Empty>
      </div>
      <Pager v-if="list.data.value" :page="f.page" :page-size="pageSize" :total="list.data.value.total" @page="f.page = $event" />
    </div>
    <Notice tone="plain">
      Days are counted in UTC, and the last column is today. A highlighted cell means the mailbox reached its daily limit on that day.
      <template v-if="anyUnavailable"> "n/a" means sending counts are not available for that mailbox, or the mail server could not be reached.</template>
    </Notice>
    <MailboxesMailboxDrawer :id="openId" @close="openId = null" @changed="list.reload()" />
  </div>
</template>
