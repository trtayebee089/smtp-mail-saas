<script setup lang="ts">
/** Animated number (count-up) with tabular digits. */
const props = withDefaults(defineProps<{ value: number | null | undefined; decimals?: number; suffix?: string }>(), { decimals: 0, suffix: '' });
const el = ref<HTMLSpanElement | null>(null);
let last = 0;
let tw: gsap.core.Tween | undefined;
watchMounted(() => [props.value, props.decimals, props.suffix] as const, ([value, decimals, suffix]) => {
  const node = el.value;
  if (!node) return;
  tw?.kill();
  if (value == null) { node.textContent = '—'; return; }
  const fmt = (n: number) => n.toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) + suffix;
  if (reducedMotion()) { node.textContent = fmt(value); last = value; return; }
  const o = { v: last };
  tw = gsap.to(o, { v: value, duration: 1.1, ease: 'power2.out', onUpdate: () => { node.textContent = fmt(o.v); } });
  last = value;
});
onBeforeUnmount(() => tw?.kill());
</script>

<template>
  <span ref="el">—</span>
</template>
