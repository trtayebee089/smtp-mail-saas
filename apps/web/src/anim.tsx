import { gsap } from 'gsap';
import { useEffect, useLayoutEffect, useRef, useState, type RefObject } from 'react';

export const reducedMotion = () => typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
gsap.defaults({ ease: 'power3.out', duration: 0.5 });

/** Fade/slide a page in on mount. */
export function usePageEnter(ref: RefObject<HTMLElement>, deps: unknown[] = []) {
  useLayoutEffect(() => {
    if (!ref.current || reducedMotion()) return;
    const ctx = gsap.context(() => {
      gsap.fromTo(ref.current, { autoAlpha: 0, y: 14 }, { autoAlpha: 1, y: 0, duration: 0.45, clearProps: 'transform' });
      gsap.fromTo('[data-stagger]', { autoAlpha: 0, y: 16 }, { autoAlpha: 1, y: 0, duration: 0.55, stagger: 0.05, delay: 0.05, clearProps: 'transform' });
    }, ref);
    return () => ctx.revert();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, deps);
}

/** Stagger rows of a table body whenever the data key changes (capped so large pages stay fast). */
export function useRowsIn(ref: RefObject<HTMLElement>, key: unknown) {
  useLayoutEffect(() => {
    if (!ref.current || reducedMotion()) return;
    const rows = Array.from(ref.current.querySelectorAll(':scope > tr')).slice(0, 30);
    if (!rows.length) return;
    const tw = gsap.fromTo(rows, { autoAlpha: 0, x: -6 }, { autoAlpha: 1, x: 0, duration: 0.35, stagger: 0.015, clearProps: 'transform,opacity,visibility' });
    return () => { tw.kill(); };
  }, [key]);
}

/** Animated number (count-up) with tabular digits. */
export function CountUp({ value, decimals = 0, suffix = '' }: { value: number | null | undefined; decimals?: number; suffix?: string }) {
  const ref = useRef<HTMLSpanElement>(null);
  const last = useRef(0);
  useEffect(() => {
    const el = ref.current;
    if (!el) return;
    if (value == null) { el.textContent = '—'; return; }
    const fmt = (n: number) => n.toLocaleString(undefined, { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) + suffix;
    if (reducedMotion()) { el.textContent = fmt(value); last.current = value; return; }
    const o = { v: last.current };
    const tw = gsap.to(o, { v: value, duration: 1.1, ease: 'power2.out', onUpdate: () => { el.textContent = fmt(o.v); } });
    last.current = value;
    return () => { tw.kill(); };
  }, [value, decimals, suffix]);
  return <span ref={ref}>—</span>;
}

/** Bar segment that tweens to its width. */
export function GrowBar({ pct, className }: { pct: number; className: string }) {
  const ref = useRef<HTMLSpanElement>(null);
  useEffect(() => {
    if (!ref.current) return;
    const w = `${Math.max(0, Math.min(100, pct))}%`;
    if (reducedMotion()) { ref.current.style.width = w; return; }
    gsap.to(ref.current, { width: w, duration: 0.9, ease: 'power2.out' });
  }, [pct]);
  return <span ref={ref} className={className} style={{ width: 0 }} />;
}

/** Enter/exit animation for overlays: keeps the element mounted during the exit tween. */
export function usePresence(open: boolean, onEnter: (tl: gsap.core.Timeline) => void, onExit: (tl: gsap.core.Timeline) => void) {
  const [mounted, setMounted] = useState(open);
  useEffect(() => { if (open) setMounted(true); }, [open]);
  useLayoutEffect(() => {
    if (!mounted) return;
    const tl = gsap.timeline();
    if (open) { if (reducedMotion()) tl.duration(0); onEnter(tl); }
    else { onExit(tl); tl.eventCallback('onComplete', () => setMounted(false)); if (reducedMotion()) tl.progress(1); }
    return () => { tl.kill(); };
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [open, mounted]);
  return mounted;
}

export { gsap };
