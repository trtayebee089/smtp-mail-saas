import type { Ref } from 'vue';

/** Fade/slide a page in on mount, and again when `dep` changes (e.g. when its data first arrives). */
export function usePageEnter(el: Ref<HTMLElement | null>, dep?: () => unknown) {
  let ctx: gsap.Context | undefined;
  const play = () => {
    if (!el.value || reducedMotion()) return;
    ctx?.revert();
    ctx = gsap.context(() => {
      gsap.fromTo(el.value, { autoAlpha: 0, y: 14 }, { autoAlpha: 1, y: 0, duration: 0.45, clearProps: 'transform' });
      gsap.fromTo('[data-stagger]', { autoAlpha: 0, y: 16 }, { autoAlpha: 1, y: 0, duration: 0.55, stagger: 0.05, delay: 0.05, clearProps: 'transform' });
    }, el.value);
  };
  onMounted(play);
  if (dep) watch(dep, () => nextTick(play));
  onBeforeUnmount(() => ctx?.revert());
}

/** Stagger the rows of a table body whenever `key` changes (capped so large pages stay fast). */
export function useRowsIn(el: Ref<HTMLElement | null>, key: () => unknown) {
  let tw: gsap.core.Tween | undefined;
  watch(key, () => {
    if (!el.value || reducedMotion()) return;
    const rows = Array.from(el.value.querySelectorAll(':scope > tr')).slice(0, 30);
    if (!rows.length) return;
    tw?.kill();
    tw = gsap.fromTo(rows, { autoAlpha: 0, x: -6 }, { autoAlpha: 1, x: 0, duration: 0.35, stagger: 0.015, clearProps: 'transform,opacity,visibility' });
  }, { flush: 'post' });
  onBeforeUnmount(() => tw?.kill());
}

/**
 * Like watch(source, cb, { immediate: true }), except the first call waits until the component is mounted,
 * so template refs are set (an immediate watcher runs during setup, before the element exists).
 */
export function watchMounted<T>(source: () => T, cb: (value: T) => void) {
  onMounted(() => cb(source()));
  watch(source, cb, { flush: 'post' });
}
