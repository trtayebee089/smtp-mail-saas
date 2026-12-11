<script setup lang="ts">
const items = useToasts();
function enter(el: Element, done: () => void) {
  gsap.fromTo(el, { x: 40, autoAlpha: 0 }, { x: 0, autoAlpha: 1, duration: 0.35, onComplete: done });
}
function leave(el: Element, done: () => void) {
  gsap.to(el, { autoAlpha: 0, duration: 0.2, onComplete: done });
}
</script>

<template>
  <div class="toast-zone" role="status" aria-live="polite">
    <TransitionGroup :css="false" @enter="enter" @leave="leave">
      <div v-for="t in items" :key="t.id" :class="['toast', t.tone]">{{ t.text }}</div>
    </TransitionGroup>
  </div>
</template>
