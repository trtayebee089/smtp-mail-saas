<script setup lang="ts">
/** Bar segment that tweens to its width. */
const props = defineProps<{ pct: number; cls: string }>();
const el = ref<HTMLSpanElement | null>(null);
watchMounted(() => props.pct, (pct) => {
  if (!el.value) return;
  const w = `${Math.max(0, Math.min(100, pct))}%`;
  if (reducedMotion()) { el.value.style.width = w; return; }
  gsap.to(el.value, { width: w, duration: 0.9, ease: 'power2.out' });
});
</script>

<template>
  <span ref="el" :class="cls" style="width: 0" />
</template>
