<script setup lang="ts">
/** Segmented control with a GSAP-animated indicator. */
defineProps<{ options: Array<{ id: string; label: string; disabled?: boolean }> }>();
const model = defineModel<string>({ required: true });
const root = ref<HTMLDivElement | null>(null);
const ind = ref<HTMLSpanElement | null>(null);
watchMounted(() => model.value, (value) => {
  const btn = root.value?.querySelector<HTMLButtonElement>(`[data-id="${value}"]`);
  if (!btn || !ind.value) return;
  const to = { x: btn.offsetLeft, width: btn.offsetWidth };
  if (reducedMotion()) gsap.set(ind.value, to); else gsap.to(ind.value, { ...to, duration: 0.35, ease: 'power3.out' });
});
</script>

<template>
  <div ref="root" class="seg" role="tablist">
    <span ref="ind" class="seg-ind" />
    <button v-for="o in options" :key="o.id" :data-id="o.id" role="tab" :aria-selected="model === o.id" :disabled="o.disabled" :class="model === o.id ? 'on' : ''" @click="model = o.id">{{ o.label }}</button>
  </div>
</template>
