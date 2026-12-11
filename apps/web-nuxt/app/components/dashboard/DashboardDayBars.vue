<script setup lang="ts">
type Day = { day: string; ok: number; failed: number };
const props = defineProps<{ rows: Day[]; from: string; to: string }>();
// Fill every day of the range (empty days render as gaps, so one busy day is not a full-width block).
const days = computed(() => {
  const byDay = new Map(props.rows.map((r) => [r.day, r]));
  const out: Day[] = [];
  for (let d = new Date(props.from.slice(0, 10)); d.toISOString().slice(0, 10) <= props.to.slice(0, 10) && out.length < 92; d.setUTCDate(d.getUTCDate() + 1)) {
    const k = d.toISOString().slice(0, 10);
    out.push(byDay.get(k) ?? { day: k, ok: 0, failed: 0 });
  }
  return out;
});
const max = computed(() => Math.max(1, ...days.value.map((r) => r.ok + r.failed)));
</script>

<template>
  <div class="chart-bars" role="img" aria-label="SMTP test results per day">
    <div v-for="r in days" :key="r.day" :title="`${r.day}: ${r.ok} ok, ${r.failed} failed`" :style="{ height: `${((r.ok + r.failed) / max) * 100}%` }">
      <span :style="{ background: 'var(--ok)', height: `${(r.ok / (r.ok + r.failed || 1)) * 100}%` }" />
      <span :style="{ background: 'var(--bad)', height: `${(r.failed / (r.ok + r.failed || 1)) * 100}%` }" />
    </div>
  </div>
</template>
