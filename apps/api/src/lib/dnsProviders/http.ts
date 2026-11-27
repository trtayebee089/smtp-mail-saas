import { ProviderError } from '../errors.js';

/** Small JSON-over-HTTPS helper shared by DNS adapters. Never puts credentials in error text. */
export async function jsonCall(fetchImpl: typeof fetch, label: string, url: string, init: RequestInit = {}) {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), 20000);
  let res: Response;
  try {
    res = await fetchImpl(url, { ...init, signal: ctrl.signal });
  } catch (e) {
    throw new ProviderError(`${label} request failed: ${(e as Error).name === 'AbortError' ? 'timeout' : (e as Error).message}`, false);
  } finally { clearTimeout(timer); }
  const text = await res.text();
  let data: any = null;
  try { data = text ? JSON.parse(text) : null; } catch { data = { message: text.slice(0, 300) }; }
  if (!res.ok) {
    const text = data?.message ?? data?.error?.message ?? data?.errors?.map?.((e: any) => e.message ?? e).join('; ') ?? data?.id ?? `HTTP ${res.status}`;
    const code = typeof data?.code === 'string' ? `${data.code}: ` : '';
    const msg = `${code}${text}`;
    throw new ProviderError(`${label} ${init.method ?? 'GET'} ${new URL(url).pathname} failed (${res.status}): ${String(msg).slice(0, 300)}`, res.status < 500 && res.status !== 429, res.status);
  }
  return data;
}
