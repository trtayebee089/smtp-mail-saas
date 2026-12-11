<script setup lang="ts">
const props = defineProps<{ open: boolean; title?: string }>();
const emit = defineEmits<{ close: [] }>();
const slots = useSlots();
useEscape(() => props.open, () => emit('close'));

function enter(el: Element, done: () => void) {
  const panel = el.querySelector('.drawer');
  const tl = gsap.timeline({ onComplete: done });
  tl.fromTo(el.querySelector('.backdrop'), { autoAlpha: 0 }, { autoAlpha: 1, duration: 0.2 })
    .fromTo(panel, { xPercent: 100 }, { xPercent: 0, duration: 0.45, ease: 'expo.out' }, '<')
    .fromTo(panel!.querySelectorAll('.drawer-b > *'), { autoAlpha: 0, y: 10 }, { autoAlpha: 1, y: 0, stagger: 0.04, duration: 0.35 }, '-=0.25');
  if (reducedMotion()) tl.progress(1);
}
function leave(el: Element, done: () => void) {
  const tl = gsap.timeline({ onComplete: done });
  tl.to(el.querySelector('.drawer'), { xPercent: 100, duration: 0.28, ease: 'power3.in' })
    .to(el.querySelector('.backdrop'), { autoAlpha: 0, duration: 0.2 }, '<');
  if (reducedMotion()) tl.progress(1);
}
</script>

<template>
  <Teleport to="body">
    <Transition appear :css="false" @enter="enter" @leave="leave">
      <div v-if="open" style="display: contents">
        <div class="backdrop" @click="emit('close')" />
        <aside class="drawer" role="dialog" aria-modal="true">
          <div class="drawer-h">
            <div style="min-width: 0">
              <h2><slot name="title">{{ title }}</slot></h2>
              <div v-if="slots.subtitle" class="muted small" style="margin-top: 4px"><slot name="subtitle" /></div>
            </div>
            <span class="spacer" /><slot name="actions" />
            <button class="btn ghost sm" aria-label="Close" @click="emit('close')"><Icon name="x" /></button>
          </div>
          <div class="drawer-b"><slot /></div>
        </aside>
      </div>
    </Transition>
  </Teleport>
</template>
