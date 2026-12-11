<script setup lang="ts">
const props = defineProps<{ open: boolean; title: string; wide?: boolean }>();
const emit = defineEmits<{ close: [] }>();
const slots = useSlots();
useEscape(() => props.open, () => emit('close'));

function enter(el: Element, done: () => void) {
  const tl = gsap.timeline({ onComplete: done });
  tl.fromTo(el.querySelector('.backdrop'), { autoAlpha: 0 }, { autoAlpha: 1, duration: 0.2 })
    .fromTo(el.querySelector('.modal'), { autoAlpha: 0, y: 18, scale: 0.97 }, { autoAlpha: 1, y: 0, scale: 1, duration: 0.35 }, '<');
  if (reducedMotion()) tl.progress(1);
}
function leave(el: Element, done: () => void) {
  const tl = gsap.timeline({ onComplete: done });
  tl.to(el.querySelector('.modal'), { autoAlpha: 0, y: 10, scale: 0.98, duration: 0.18, ease: 'power2.in' })
    .to(el.querySelector('.backdrop'), { autoAlpha: 0, duration: 0.15 }, '<');
  if (reducedMotion()) tl.progress(1);
}
</script>

<template>
  <Teleport to="body">
    <Transition appear :css="false" @enter="enter" @leave="leave">
      <div v-if="open" style="display: contents">
        <div class="backdrop" @click="emit('close')" />
        <div class="modal-wrap">
          <div :class="['modal', wide ? 'wide' : '']" role="dialog" aria-modal="true" :aria-label="title">
            <div class="modal-h"><h2>{{ title }}</h2><span class="spacer" /><button class="btn ghost sm" aria-label="Close" @click="emit('close')"><Icon name="x" /></button></div>
            <div class="modal-b"><slot /></div>
            <div v-if="slots.footer" class="modal-f"><slot name="footer" /></div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
