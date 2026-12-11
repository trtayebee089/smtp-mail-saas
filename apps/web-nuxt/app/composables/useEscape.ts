/** Calls onClose when Escape is pressed while `open()` is true. */
export function useEscape(open: () => boolean, onClose: () => void) {
  const h = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
  watch(open, (o, _old, onCleanup) => {
    if (!o) return;
    window.addEventListener('keydown', h);
    onCleanup(() => window.removeEventListener('keydown', h));
  }, { immediate: true });
}
