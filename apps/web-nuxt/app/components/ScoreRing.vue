<script setup lang="ts">
const props = defineProps<{ score: number | null }>();
const ring = ref<SVGCircleElement | null>(null);
const r = 30, c = 2 * Math.PI * r;
const tone = computed(() => props.score == null ? 'var(--border-strong)' : props.score >= 80 ? 'var(--ok)' : props.score >= 50 ? 'var(--warn)' : 'var(--bad)');
watchMounted(() => props.score, (s) => {
  if (!ring.value) return;
  gsap.fromTo(ring.value, { strokeDashoffset: c }, { strokeDashoffset: c * (1 - (s ?? 0) / 100), duration: 1.1, ease: 'power2.out' });
});
</script>

<template>
  <div class="score-ring">
    <svg width="72" height="72">
      <circle cx="36" cy="36" :r="r" stroke="var(--surface-3)" stroke-width="7" fill="none" />
      <circle ref="ring" cx="36" cy="36" :r="r" :stroke="tone" stroke-width="7" fill="none" stroke-linecap="round" :stroke-dasharray="c" :stroke-dashoffset="c" />
    </svg>
    <b>{{ score ?? '—' }}</b>
  </div>
</template>
