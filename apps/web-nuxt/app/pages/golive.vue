<script setup lang="ts">
import type { IconName } from '~/utils/icons';

type Item = { id: string; label: string; status: 'pass' | 'warn' | 'fail'; detail: string; action?: { label: string; href: string } };
type Readiness = { ready: boolean; counts: { pass: number; warn: number; fail: number }; groups: Array<{ id: string; label: string; items: Item[] }>; checkedAt: string };

const STATUS_ICON: Record<Item['status'], IconName> = { pass: 'check', warn: 'alert', fail: 'x' };

const { can } = useAuth();
const root = ref<HTMLDivElement | null>(null);
const r = useQuery<Readiness>('/api/golive');
const showPassed = ref(false);
usePageEnter(root, () => !!r.data.value);

const d = computed(() => r.data.value);
const total = computed(() => (d.value ? d.value.counts.pass + d.value.counts.warn + d.value.counts.fail : 0));
const pct = (n: number) => (total.value ? (n / total.value) * 100 : 0);
const groups = computed(() => (d.value?.groups ?? []).map((g) => ({
  ...g,
  shown: showPassed.value ? g.items : g.items.filter((i) => i.status !== 'pass'),
  worst: g.items.some((i) => i.status === 'fail') ? 'fail' : g.items.some((i) => i.status === 'warn') ? 'warn' : 'pass',
  done: g.items.filter((i) => i.status === 'pass').length,
})));

function toWarmup() {
  document.getElementById('warmup')?.scrollIntoView({ behavior: reducedMotion() ? 'auto' : 'smooth' });
}
</script>

<template>
  <div ref="root" class="page stack" style="gap: 18px">
    <PageHero icon="flag" title="Ready for the pilot?" text="A checklist measured from live data: what still blocks the pilot, what could be better and what is already done." />

    <div class="card golive-hero" data-stagger>
      <div class="card-b">
        <Notice v-if="!d && r.error.value" tone="bad">{{ r.error.value }}</Notice>
        <div v-else-if="!d" class="stack"><Skeleton :h="28" :w="280" /><Skeleton :h="10" /></div>
        <div v-else class="golive-head">
          <div :class="['golive-badge', d.ready ? 'ok' : 'bad']"><Icon v-if="d.ready" name="check" :size="26" /><Icon v-else name="flag" :size="24" /></div>
          <div class="stack" style="gap: 6px; flex: 1; min-width: 220px">
            <div class="golive-title">{{ d.ready ? 'Ready to start the pilot' : 'Not ready for the pilot yet' }}</div>
            <div class="muted small">
              <b style="color: var(--bad)"><CountUp :value="d.counts.fail" /></b> blocking · <b style="color: var(--warn)"><CountUp :value="d.counts.warn" /></b> to improve · <b style="color: var(--ok)"><CountUp :value="d.counts.pass" /></b> done
              <span> · measured {{ fmtAgo(d.checkedAt) }}</span>
            </div>
            <div class="bar" style="height: 10px">
              <GrowBar :pct="pct(d.counts.pass)" cls="ok" /><GrowBar :pct="pct(d.counts.warn)" cls="warn" /><GrowBar :pct="pct(d.counts.fail)" cls="bad" />
            </div>
          </div>
          <div class="row">
            <label class="check small"><input v-model="showPassed" type="checkbox">Show done</label>
            <button class="btn" :disabled="r.loading.value" @click="r.reload()"><Icon name="refresh" />Re-check</button>
          </div>
        </div>
      </div>
    </div>

    <div v-if="d" class="grid g-2 golive-grid">
      <div v-for="g in groups" :key="g.id" class="card" data-stagger>
        <div class="card-h"><h3>{{ g.label }}</h3><span class="spacer" /><Pill :value="g.worst" :label="`${g.done}/${g.items.length} done`" /></div>
        <div class="card-b stack" style="gap: 0">
          <div v-if="!g.shown.length" class="muted small" style="padding: 6px 0">Everything here is done.</div>
          <div v-for="i in g.shown" :key="i.id" class="golive-row">
            <span :class="['golive-dot', i.status]"><Icon :name="STATUS_ICON[i.status]" :size="13" /></span>
            <div class="stack" style="gap: 2px; flex: 1; min-width: 0">
              <div style="font-weight: 600">{{ i.label }}</div>
              <div class="muted small">{{ i.detail }}</div>
            </div>
            <template v-if="i.action && i.status !== 'pass'">
              <a v-if="i.action.href.startsWith('/golive#')" class="btn sm nowrap" :href="i.action.href.slice(7)" @click.prevent="toWarmup">{{ i.action.label }}</a>
              <NuxtLink v-else class="btn sm nowrap" :to="i.action.href">{{ i.action.label }}</NuxtLink>
            </template>
          </div>
        </div>
      </div>
    </div>

    <GoliveWarmup :can-edit="can('operator')" @change="r.reload()" />
  </div>
</template>
