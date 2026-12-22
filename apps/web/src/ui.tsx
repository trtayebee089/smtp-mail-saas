import { createContext, useCallback, useContext, useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { gsap, reducedMotion, usePresence } from './anim';
import { api, ApiError } from './api';

// ---------------- Icons (inline, tree-shaken, no icon font) ----------------
const P = (d: string) => (props: { size?: number }) => (
  <svg viewBox="0 0 24 24" width={props.size ?? 17} height={props.size ?? 17} fill="none" stroke="currentColor" strokeWidth={1.8} strokeLinecap="round" strokeLinejoin="round"><path d={d} /></svg>
);
export const Icon = {
  dashboard: P('M3 13h8V3H3v10zm10 8h8V11h-8v10zM3 21h8v-6H3v6zM13 3v6h8V3h-8z'),
  globe: P('M12 21a9 9 0 100-18 9 9 0 000 18zM3.6 9h16.8M3.6 15h16.8M12 3a14 14 0 010 18M12 3a14 14 0 000 18'),
  mail: P('M4 6h16v12H4zM4 7l8 6 8-6'),
  rocket: P('M5 15c-1.5 1.5-2 5-2 5s3.5-.5 5-2M9 13l2 2M14 4c3 0 6 3 6 6l-7 7-6-6 7-7zM15 9h.01'),
  server: P('M4 5h16v6H4zM4 13h16v6H4zM8 8h.01M8 16h.01'),
  shield: P('M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3z'),
  ban: P('M12 21a9 9 0 100-18 9 9 0 000 18zM5.7 5.7l12.6 12.6'),
  list: P('M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01'),
  gear: P('M12 15a3 3 0 100-6 3 3 0 000 6zM19.4 15a1.7 1.7 0 00.3 1.8l.1.1a2 2 0 11-2.8 2.8l-.1-.1a1.7 1.7 0 00-1.8-.3 1.7 1.7 0 00-1 1.5V21a2 2 0 11-4 0v-.1a1.7 1.7 0 00-1.1-1.5 1.7 1.7 0 00-1.8.3l-.1.1a2 2 0 11-2.8-2.8l.1-.1a1.7 1.7 0 00.3-1.8 1.7 1.7 0 00-1.5-1H3a2 2 0 110-4h.1a1.7 1.7 0 001.5-1.1 1.7 1.7 0 00-.3-1.8l-.1-.1a2 2 0 112.8-2.8l.1.1a1.7 1.7 0 001.8.3H9a1.7 1.7 0 001-1.5V3a2 2 0 114 0v.1a1.7 1.7 0 001 1.5 1.7 1.7 0 001.8-.3l.1-.1a2 2 0 112.8 2.8l-.1.1a1.7 1.7 0 00-.3 1.8V9a1.7 1.7 0 001.5 1H21a2 2 0 110 4h-.1a1.7 1.7 0 00-1.5 1z'),
  plus: P('M12 5v14M5 12h14'),
  upload: P('M12 16V4M7 9l5-5 5 5M4 20h16'),
  download: P('M12 4v12M7 11l5 5 5-5M4 20h16'),
  refresh: P('M20 11a8 8 0 10-2.3 5.7M20 4v7h-7'),
  x: P('M6 6l12 12M18 6L6 18'),
  menu: P('M4 6h16M4 12h16M4 18h16'),
  search: P('M11 18a7 7 0 100-14 7 7 0 000 14zM21 21l-4.3-4.3'),
  play: P('M7 4l13 8-13 8V4z'),
  pause: P('M8 5v14M16 5v14'),
  zap: P('M13 2L4 14h7l-1 8 9-12h-7l1-8z'),
  info: P('M12 21a9 9 0 100-18 9 9 0 000 18zM12 8h.01M11 12h1v5h1'),
  alert: P('M12 9v4M12 17h.01M10.3 3.9L1.8 18a2 2 0 001.7 3h17a2 2 0 001.7-3L13.7 3.9a2 2 0 00-3.4 0z'),
  eye: P('M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12zM12 15a3 3 0 100-6 3 3 0 000 6z'),
  flag: P('M4 22V4M4 4h13l-2.5 4L17 12H4'),
  check: P('M5 12.5l4.5 4.5L19 7'),
  key: P('M15 7a4 4 0 11-4 4M11 11l-8 8M6 16l2 2M8 14l2 2'),
  logout: P('M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9'),
  sun: P('M12 17a5 5 0 100-10 5 5 0 000 10zM12 1v2M12 21v2M4.2 4.2l1.4 1.4M18.4 18.4l1.4 1.4M1 12h2M21 12h2M4.2 19.8l1.4-1.4M18.4 5.6l1.4-1.4'),
  gauge: P('M12 14l4-4M3.3 17a10 10 0 1117.4 0'),
  dns: P('M4 4h16v5H4zM4 15h16v5H4zM12 9v6M7 6.5h.01M7 17.5h.01'),
  send: P('M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z'),
};

// ---------------- Status pills ----------------
const TONE: Record<string, string> = {
  active: 'ok', pass: 'ok', ok: 'ok', succeeded: 'ok', complete: 'ok', enabled: 'ok', implicit_ok: 'ok', starttls_ok: 'ok',
  warning: 'warn', warn: 'warn', partial: 'warn', paused: 'warn', limited: 'warn', waiting_provider: 'info', pending: 'neutral',
  failed: 'bad', fail: 'bad', suspended: 'bad', disabled: 'neutral', cancelled: 'neutral', not_offered: 'bad',
  provisioning: 'info', testing: 'info', configuring: 'info', running: 'info', queued: 'accent', in_progress: 'info',
  unknown: 'neutral', not_started: 'neutral', not_ready: 'neutral', not_attempted: 'neutral',
};
const LIVE = new Set(['provisioning', 'testing', 'running', 'waiting_provider', 'in_progress', 'configuring']);
export function Pill({ value, label }: { value: string | null | undefined; label?: string }) {
  const v = value ?? 'unknown';
  return <span className={`pill ${TONE[v] ?? ''} ${LIVE.has(v) ? 'live' : ''}`}>{label ?? v.replace(/_/g, ' ')}</span>;
}

// ---------------- Toasts ----------------
type Toast = { id: number; tone: 'ok' | 'bad' | 'info'; text: string };
const ToastCtx = createContext<(tone: Toast['tone'], text: string) => void>(() => undefined);
export const useToast = () => useContext(ToastCtx);
export function ToastProvider({ children }: { children: ReactNode }) {
  const [items, setItems] = useState<Toast[]>([]);
  const push = useCallback((tone: Toast['tone'], text: string) => {
    const id = Date.now() + Math.random();
    setItems((x) => [...x, { id, tone, text }]);
    setTimeout(() => setItems((x) => x.filter((t) => t.id !== id)), tone === 'bad' ? 7000 : 4000);
  }, []);
  return (
    <ToastCtx.Provider value={push}>
      {children}
      <div className="toast-zone" role="status" aria-live="polite">
        {items.map((t) => <ToastItem key={t.id} t={t} />)}
      </div>
    </ToastCtx.Provider>
  );
}
function ToastItem({ t }: { t: Toast }) {
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => { gsap.fromTo(ref.current, { x: 40, autoAlpha: 0 }, { x: 0, autoAlpha: 1, duration: 0.35 }); }, []);
  return <div ref={ref} className={`toast ${t.tone}`}>{t.text}</div>;
}

/** Run an API mutation with toast feedback. */
export function useAction() {
  const toast = useToast();
  const [busy, setBusy] = useState(false);
  const run = useCallback(async <T,>(fn: () => Promise<T>, ok?: string | ((r: T) => string)): Promise<T | undefined> => {
    setBusy(true);
    try {
      const r = await fn();
      if (ok) toast('ok', typeof ok === 'function' ? ok(r) : ok);
      return r;
    } catch (e) {
      toast('bad', e instanceof ApiError ? e.message : (e as Error).message);
      return undefined;
    } finally { setBusy(false); }
  }, [toast]);
  return { run, busy };
}

/** Fetch hook with reload + optional polling. */
export function useQuery<T>(path: string | null, opts: { poll?: number } = {}) {
  const [data, setData] = useState<T | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(!!path);
  const [n, setN] = useState(0);
  const reload = useCallback(() => setN((x) => x + 1), []);
  useEffect(() => {
    if (!path) return;
    const ctrl = new AbortController();
    setLoading(true);
    api<T>(path, { signal: ctrl.signal }).then((d) => { setData(d); setError(null); }).catch((e) => { if (e.name !== 'AbortError') setError(e.message); }).finally(() => setLoading(false));
    return () => ctrl.abort();
  }, [path, n]);
  useEffect(() => {
    if (!opts.poll || !path) return;
    const t = setInterval(() => { if (document.visibilityState === 'visible') reload(); }, opts.poll);
    return () => clearInterval(t);
  }, [opts.poll, path, reload]);
  return { data, error, loading, reload, setData };
}

// ---------------- Overlays ----------------
export function Modal({ open, onClose, title, children, footer, wide }: { open: boolean; onClose: () => void; title: string; children: ReactNode; footer?: ReactNode; wide?: boolean }) {
  const bd = useRef<HTMLDivElement>(null);
  const box = useRef<HTMLDivElement>(null);
  const mounted = usePresence(open,
    (tl) => tl.fromTo(bd.current, { autoAlpha: 0 }, { autoAlpha: 1, duration: 0.2 }).fromTo(box.current, { autoAlpha: 0, y: 18, scale: 0.97 }, { autoAlpha: 1, y: 0, scale: 1, duration: 0.35 }, '<'),
    (tl) => tl.to(box.current, { autoAlpha: 0, y: 10, scale: 0.98, duration: 0.18, ease: 'power2.in' }).to(bd.current, { autoAlpha: 0, duration: 0.15 }, '<'));
  useEscape(open, onClose);
  if (!mounted) return null;
  return createPortal(<>
    <div ref={bd} className="backdrop" onClick={onClose} />
    <div className="modal-wrap">
      <div ref={box} className={`modal ${wide ? 'wide' : ''}`} role="dialog" aria-modal="true" aria-label={title}>
        <div className="modal-h"><h2>{title}</h2><span className="spacer" /><button className="btn ghost sm" onClick={onClose} aria-label="Close"><Icon.x /></button></div>
        <div className="modal-b">{children}</div>
        {footer && <div className="modal-f">{footer}</div>}
      </div>
    </div>
  </>, document.body);
}

export function Drawer({ open, onClose, title, subtitle, actions, children }: { open: boolean; onClose: () => void; title: ReactNode; subtitle?: ReactNode; actions?: ReactNode; children: ReactNode }) {
  const bd = useRef<HTMLDivElement>(null);
  const panel = useRef<HTMLDivElement>(null);
  const mounted = usePresence(open,
    (tl) => tl.fromTo(bd.current, { autoAlpha: 0 }, { autoAlpha: 1, duration: 0.2 }).fromTo(panel.current, { xPercent: 100 }, { xPercent: 0, duration: 0.45, ease: 'expo.out' }, '<')
      .fromTo(panel.current!.querySelectorAll('.drawer-b > *'), { autoAlpha: 0, y: 10 }, { autoAlpha: 1, y: 0, stagger: 0.04, duration: 0.35 }, '-=0.25'),
    (tl) => tl.to(panel.current, { xPercent: 100, duration: 0.28, ease: 'power3.in' }).to(bd.current, { autoAlpha: 0, duration: 0.2 }, '<'));
  useEscape(open, onClose);
  if (!mounted) return null;
  return createPortal(<>
    <div ref={bd} className="backdrop" onClick={onClose} />
    <aside ref={panel} className="drawer" role="dialog" aria-modal="true">
      <div className="drawer-h">
        <div style={{ minWidth: 0 }}><h2>{title}</h2>{subtitle && <div className="muted small" style={{ marginTop: 4 }}>{subtitle}</div>}</div>
        <span className="spacer" />{actions}
        <button className="btn ghost sm" onClick={onClose} aria-label="Close"><Icon.x /></button>
      </div>
      <div className="drawer-b">{children}</div>
    </aside>
  </>, document.body);
}

function useEscape(open: boolean, onClose: () => void) {
  useEffect(() => {
    if (!open) return;
    const h = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose(); };
    window.addEventListener('keydown', h);
    return () => window.removeEventListener('keydown', h);
  }, [open, onClose]);
}

// ---------------- Small building blocks ----------------
export function Field({ label, hint, children }: { label: string; hint?: ReactNode; children: ReactNode }) {
  return <div className="field"><label>{label}</label>{children}{hint && <div className="hint">{hint}</div>}</div>;
}

export function Pager({ page, pageSize, total, onPage }: { page: number; pageSize: number; total: number; onPage: (p: number) => void }) {
  const pages = Math.max(1, Math.ceil(total / pageSize));
  const from = total ? (page - 1) * pageSize + 1 : 0;
  return (
    <div className="pager">
      <span>{from.toLocaleString()}–{Math.min(total, page * pageSize).toLocaleString()} of {total.toLocaleString()}</span>
      <span className="spacer" />
      <button className="btn sm" disabled={page <= 1} onClick={() => onPage(page - 1)}>Previous</button>
      <span>Page {page} / {pages}</span>
      <button className="btn sm" disabled={page >= pages} onClick={() => onPage(page + 1)}>Next</button>
    </div>
  );
}

/** MailVolt mark: a filled envelope with a bolt at its lower right, after the ChatGPT logo in docs/brand/mailvolt-logo-chatgpt.png. The same drawing is in public/favicon.svg and docs/brand/. */
export function BrandMark({ size = 32 }: { size?: number }) {
  return (
    <svg className="brand-logo" viewBox="0 0 48 48" width={size} height={size} role="img" aria-label="MailVolt">
      <defs>
        <linearGradient id="mvg" x1="0" y1="0" x2="1" y2="0.35"><stop offset="0" stopColor="#4763ff"/><stop offset="1" stopColor="#8d55f6"/></linearGradient>
        <clipPath id="mvc"><rect x="3" y="9" width="42" height="30" rx="6.5"/></clipPath>
      </defs>
      <rect x="3" y="9" width="42" height="30" rx="6.5" fill="url(#mvg)"/>
      <g clipPath="url(#mvc)" fill="none" stroke="#fff" strokeWidth="2.3" strokeLinecap="round" strokeLinejoin="round">
        <path d="M2 10.6 21.6 24.6a3.6 3.6 0 0 0 4.3 0L46 10.6"/>
        <path d="M3 36.2 16.6 24.2M31.2 24.2 33.4 26.2"/>
      </g>
      <path d="M39.9 18.3 28.1 32.3h5.6l-4.5 11.6 14.1-16.8h-6.2z" fill="#ffc60a" stroke="#ffc60a" strokeWidth="0.8" strokeLinejoin="round"/>
    </svg>
  );
}

/** Intro card at the top of a page, in the same style as the Dashboard greeting. Children are the page's main actions. */
export function PageHero({ icon, title, text, children }: { icon: ReactNode; title: string; text: string; children?: ReactNode }) {
  return (
    <div className="card dash-hero page-hero" data-stagger>
      <span className="hero-icon">{icon}</span>
      <div style={{ minWidth: 0, flex: '1 1 320px' }}><h2>{title}</h2><div className="dash-hero-sub">{text}</div></div>
      {children && <div className="row wrap">{children}</div>}
    </div>
  );
}

export function Empty({ title, children, icon }: { title: string; children?: ReactNode; icon?: ReactNode }) {
  return <div className="empty">{icon ?? <Icon.info size={28} />}<h4>{title}</h4><div>{children}</div></div>;
}

export function Notice({ tone = 'info', children }: { tone?: 'info' | 'warn' | 'bad' | 'plain'; children: ReactNode }) {
  const I = tone === 'warn' || tone === 'bad' ? Icon.alert : Icon.info;
  return <div className={`notice ${tone === 'plain' ? '' : tone}`}><I />{<div>{children}</div>}</div>;
}

export function Skeleton({ h = 14, w = '100%' }: { h?: number; w?: number | string }) {
  return <div className="skeleton" style={{ height: h, width: w }} />;
}

export const fmtDate = (d: string | null | undefined) => (d ? new Date(d).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) : '—');
export const fmtAgo = (d: string | null | undefined) => {
  if (!d) return 'never';
  const s = (Date.now() - new Date(d).getTime()) / 1000;
  if (s < 60) return 'just now';
  if (s < 3600) return `${Math.floor(s / 60)}m ago`;
  if (s < 86400) return `${Math.floor(s / 3600)}h ago`;
  return `${Math.floor(s / 86400)}d ago`;
};

export function ScoreRing({ score }: { score: number | null }) {
  const ref = useRef<SVGCircleElement>(null);
  const r = 30, c = 2 * Math.PI * r;
  const tone = score == null ? 'var(--border-strong)' : score >= 80 ? 'var(--ok)' : score >= 50 ? 'var(--warn)' : 'var(--bad)';
  useEffect(() => {
    if (!ref.current) return;
    gsap.fromTo(ref.current, { strokeDashoffset: c }, { strokeDashoffset: c * (1 - (score ?? 0) / 100), duration: 1.1, ease: 'power2.out' });
  }, [score, c]);
  return (
    <div className="score-ring">
      <svg width="72" height="72"><circle cx="36" cy="36" r={r} stroke="var(--surface-3)" strokeWidth="7" fill="none" />
        <circle ref={ref} cx="36" cy="36" r={r} stroke={tone} strokeWidth="7" fill="none" strokeLinecap="round" strokeDasharray={c} strokeDashoffset={c} /></svg>
      <b>{score ?? '—'}</b>
    </div>
  );
}

/** Reads a CSV file chosen by the user into text (never uploaded until submit). */
export function CsvInput({ value, onChange, placeholder }: { value: string; onChange: (v: string) => void; placeholder: string }) {
  return (
    <div className="stack" style={{ gap: 8 }}>
      <input type="file" accept=".csv,text/csv" className="input" style={{ paddingTop: 5 }} onChange={async (e) => { const f = e.target.files?.[0]; if (f) onChange(await f.text()); }} />
      <textarea className="textarea" rows={8} value={value} onChange={(e) => onChange(e.target.value)} placeholder={placeholder} spellCheck={false} />
    </div>
  );
}

export function ImportResults({ res }: { res: { summary: { total: number; created: number; duplicate: number; invalid: number }; results: Array<{ row: number; value: string; result: string; message?: string }> } }) {
  const problems = res.results.filter((r) => r.result !== 'created');
  return (
    <div className="stack">
      <div className="row wrap">
        <span className="pill ok">{res.summary.created} created</span>
        <span className="pill warn">{res.summary.duplicate} duplicate</span>
        <span className="pill bad">{res.summary.invalid} invalid</span>
        <span className="muted small">of {res.summary.total} rows</span>
      </div>
      {problems.length > 0 && (
        <div className="card table-wrap" style={{ maxHeight: 220, overflowY: 'auto' }}>
          <table className="t"><thead><tr><th>Row</th><th>Value</th><th>Result</th><th>Reason</th></tr></thead>
            <tbody>{problems.slice(0, 200).map((p) => <tr key={p.row}><td>{p.row}</td><td className="mono">{p.value}</td><td><Pill value={p.result === 'invalid' ? 'failed' : 'warning'} label={p.result} /></td><td className="small">{p.message}</td></tr>)}</tbody></table>
        </div>
      )}
    </div>
  );
}

/** Segmented control with a GSAP-animated indicator. */
export function Seg({ value, onChange, options }: { value: string; onChange: (v: string) => void; options: Array<{ id: string; label: string; disabled?: boolean }> }) {
  const ref = useRef<HTMLDivElement>(null);
  const ind = useRef<HTMLSpanElement>(null);
  useLayoutEffect(() => {
    const btn = ref.current?.querySelector<HTMLButtonElement>(`[data-id="${value}"]`);
    if (!btn || !ind.current) return;
    const to = { x: btn.offsetLeft, width: btn.offsetWidth };
    if (reducedMotion()) gsap.set(ind.current, to); else gsap.to(ind.current, { ...to, duration: 0.35, ease: 'power3.out' });
  }, [value]);
  return (
    <div className="seg" ref={ref} role="tablist">
      <span className="seg-ind" ref={ind} />
      {options.map((o) => <button key={o.id} data-id={o.id} role="tab" aria-selected={value === o.id} disabled={o.disabled} className={value === o.id ? 'on' : ''} onClick={() => onChange(o.id)}>{o.label}</button>)}
    </div>
  );
}
