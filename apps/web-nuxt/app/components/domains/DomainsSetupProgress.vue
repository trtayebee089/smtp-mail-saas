<script setup lang="ts">
/** Detection steps, revealed one after another with GSAP while the request runs. */
const STEPS = ['Reading nameservers', 'Asking the registry', 'Matching MX to your providers', 'Working out the records'];
const root = ref<HTMLDivElement | null>(null);
let tl: gsap.core.Timeline | undefined;
onMounted(() => {
  const items = root.value?.querySelectorAll('.setup-step');
  if (!items?.length) return;
  if (reducedMotion()) { gsap.set(items, { opacity: 1 }); return; }
  tl = gsap.timeline();
  tl.fromTo(items, { opacity: 0, x: -6 }, { opacity: 1, x: 0, duration: 0.3, stagger: 0.55, ease: 'power2.out' });
});
onBeforeUnmount(() => tl?.kill());
</script>

<template>
  <div ref="root" class="setup-progress">
    <div v-for="t in STEPS" :key="t" class="setup-step"><span class="spinner-dot" />{{ t }}…</div>
  </div>
</template>
