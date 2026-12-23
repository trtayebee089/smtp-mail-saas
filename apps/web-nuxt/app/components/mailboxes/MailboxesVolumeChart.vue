<script setup lang="ts">
/** Messages a mailbox sent on each of the last 14 days (UTC), as plain CSS bars with the daily limit drawn as a line. */
type Volume = { available: boolean; reason: string | null; dailyLimit: number; days: Array<{ day: string; sent: number }> };
const props = defineProps<{ id: string }>();
const { data, error, loading } = useQuery<Volume>(() => `/api/mailboxes/${props.id}/volume?days=14`);

const days = computed(() => data.value?.days ?? []);
const limit = computed(() => data.value?.dailyLimit ?? 0);
const top = computed(() => Math.max(1, limit.value, ...days.value.map((d) => d.sent)));
const total = computed(() => days.value.reduce((n, d) => n + d.sent, 0));
const atLimit = (sent: number) => limit.value > 0 && sent >= limit.value;
const label = (day: string) => new Date(`${day}T00:00:00Z`).toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });
</script>

<template>
  <div v-if="data && data.available && days.length" class="stack" style="gap: 6px">
    <div class="vol-chart" role="img" :aria-label="`Messages sent per day, last ${days.length} days`">
      <div v-if="limit > 0" class="vol-limit" :style="{ bottom: `${(limit / top) * 100}%` }"><span>Daily limit {{ limit.toLocaleString() }}</span></div>
      <div v-for="d in days" :key="d.day" class="vol-col" :title="`${label(d.day)}: ${d.sent.toLocaleString()} sent${atLimit(d.sent) ? ' (daily limit reached)' : ''}`">
        <div :class="['vol-bar', atLimit(d.sent) ? 'at-limit' : '']" :style="{ height: `${(d.sent / top) * 100}%` }" />
      </div>
    </div>
    <div class="vol-axis"><span>{{ label(days[0]!.day) }}</span><span>{{ label(days[days.length - 1]!.day) }}</span></div>
    <div class="muted small">{{ total.toLocaleString() }} sent in the last {{ days.length }} days. Days are counted in UTC. A bar is highlighted when the daily limit was reached.</div>
  </div>
  <Notice v-else-if="data" tone="plain">{{ data.reason ?? 'Sending counts are not available for this mailbox.' }}</Notice>
  <Notice v-else-if="error" tone="warn">Sending counts could not be loaded. {{ error }}</Notice>
  <div v-else-if="loading" class="muted small">Loading…</div>
</template>
