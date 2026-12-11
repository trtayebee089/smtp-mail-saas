import type { MaybeRefOrGetter } from 'vue';

/**
 * Fetch hook with reload and optional polling (port of useQuery in apps/web/src/ui.tsx).
 * `path` may be a getter; null means "don't fetch". Polling pauses while the tab is hidden.
 */
export function useQuery<T>(path: MaybeRefOrGetter<string | null>, opts: { poll?: MaybeRefOrGetter<number | undefined> } = {}) {
  const data = shallowRef<T | null>(null);
  const error = ref<string | null>(null);
  const loading = ref(!!toValue(path));
  const n = ref(0);
  const reload = () => { n.value++; };

  watch([() => toValue(path), n], ([p], _old, onCleanup) => {
    if (!p) return;
    const ctrl = new AbortController();
    loading.value = true;
    api<T>(p, { signal: ctrl.signal })
      .then((d) => { data.value = d; error.value = null; })
      .catch((e) => { if (e.name !== 'AbortError') error.value = e.message; })
      .finally(() => { if (!ctrl.signal.aborted) loading.value = false; });
    onCleanup(() => ctrl.abort());
  }, { immediate: true });

  watch([() => toValue(opts.poll), () => toValue(path)], ([ms, p], _old, onCleanup) => {
    if (!ms || !p) return;
    const t = setInterval(() => { if (document.visibilityState === 'visible') reload(); }, ms);
    onCleanup(() => clearInterval(t));
  }, { immediate: true });

  return { data, error, loading, reload };
}

/** Run an API mutation with toast feedback; resolves to undefined on failure. */
export function useAction() {
  const toast = useToast();
  const busy = ref(false);
  async function run<T>(fn: () => Promise<T>, ok?: string | ((r: T) => string)): Promise<T | undefined> {
    busy.value = true;
    try {
      const r = await fn();
      if (ok) toast('ok', typeof ok === 'function' ? ok(r) : ok);
      return r;
    } catch (e) {
      toast('bad', e instanceof ApiError ? e.message : (e as Error).message);
      return undefined;
    } finally { busy.value = false; }
  }
  return { run, busy };
}
