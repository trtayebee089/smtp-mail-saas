import { useLayoutEffect, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { api } from '../api';
import { CountUp, GrowBar, gsap, reducedMotion, usePageEnter } from '../anim';
import { can, useMe } from '../App';
import { Empty, Field, fmtAgo, Icon, Notice, Pill, Skeleton, useAction, useQuery } from '../ui';

type Item = { id: string; label: string; status: 'pass' | 'warn' | 'fail'; detail: string; action?: { label: string; href: string } };
type Readiness = { ready: boolean; counts: { pass: number; warn: number; fail: number }; groups: Array<{ id: string; label: string; items: Item[] }>; checkedAt: string };

const STATUS_ICON = { pass: Icon.check, warn: Icon.alert, fail: Icon.x } as const;

export default function GoLive() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const r = useQuery<Readiness>('/api/golive');
  const [showPassed, setShowPassed] = useState(false);
  usePageEnter(ref, [!!r.data]);
  const d = r.data;
  const total = d ? d.counts.pass + d.counts.warn + d.counts.fail : 0;

  return (
    <div className="page stack" ref={ref} style={{ gap: 18 }}>
      <div className="card golive-hero" data-stagger>
        <div className="card-b">
          {!d ? <div className="stack"><Skeleton h={28} w={280} /><Skeleton h={10} /></div> : (
            <div className="golive-head">
              <div className={`golive-badge ${d.ready ? 'ok' : 'bad'}`}>{d.ready ? <Icon.check size={26} /> : <Icon.flag size={24} />}</div>
              <div className="stack" style={{ gap: 6, flex: 1, minWidth: 220 }}>
                <div className="golive-title">{d.ready ? 'Ready to start the pilot' : 'Not ready for the pilot yet'}</div>
                <div className="muted small">
                  <b style={{ color: 'var(--bad)' }}><CountUp value={d.counts.fail} /></b> blocking · <b style={{ color: 'var(--warn)' }}><CountUp value={d.counts.warn} /></b> to improve · <b style={{ color: 'var(--ok)' }}><CountUp value={d.counts.pass} /></b> done
                  <span> · measured {fmtAgo(d.checkedAt)}</span>
                </div>
                <div className="bar" style={{ height: 10 }}>
                  <GrowBar pct={(d.counts.pass / total) * 100} className="ok" /><GrowBar pct={(d.counts.warn / total) * 100} className="warn" /><GrowBar pct={(d.counts.fail / total) * 100} className="bad" />
                </div>
              </div>
              <div className="row">
                <label className="check small"><input type="checkbox" checked={showPassed} onChange={(e) => setShowPassed(e.target.checked)} />Show done</label>
                <button className="btn" disabled={r.loading} onClick={r.reload}><Icon.refresh />Re-check</button>
              </div>
            </div>
          )}
        </div>
      </div>

      {d && <div className="grid g-2 golive-grid">
        {d.groups.map((g) => {
          const items = showPassed ? g.items : g.items.filter((i) => i.status !== 'pass');
          const worst = g.items.some((i) => i.status === 'fail') ? 'fail' : g.items.some((i) => i.status === 'warn') ? 'warn' : 'pass';
          return (
            <div className="card" key={g.id} data-stagger>
              <div className="card-h"><h3>{g.label}</h3><span className="spacer" /><Pill value={worst} label={`${g.items.filter((i) => i.status === 'pass').length}/${g.items.length} done`} /></div>
              <div className="card-b stack" style={{ gap: 0 }}>
                {!items.length && <div className="muted small" style={{ padding: '6px 0' }}>Everything here is done.</div>}
                {items.map((i) => <CheckRow key={i.id} i={i} />)}
              </div>
            </div>
          );
        })}
      </div>}

      <Warmup canEdit={can(me, 'operator')} onChange={r.reload} />
    </div>
  );
}

function CheckRow({ i }: { i: Item }) {
  const I = STATUS_ICON[i.status];
  return (
    <div className="golive-row">
      <span className={`golive-dot ${i.status}`}><I size={13} /></span>
      <div className="stack" style={{ gap: 2, flex: 1, minWidth: 0 }}>
        <div style={{ fontWeight: 600 }}>{i.label}</div>
        <div className="muted small">{i.detail}</div>
      </div>
      {i.action && i.status !== 'pass' && (i.action.href.startsWith('/golive#')
        ? <a className="btn sm nowrap" href={i.action.href.slice(7)} onClick={(e) => { e.preventDefault(); document.getElementById('warmup')?.scrollIntoView({ behavior: reducedMotion() ? 'auto' : 'smooth' }); }}>{i.action.label}</a>
        : <Link className="btn sm nowrap" to={i.action.href}>{i.action.label}</Link>)}
    </div>
  );
}

function Warmup({ canEdit, onChange }: { canEdit: boolean; onChange: () => void }) {
  const w = useQuery<any>('/api/warmup');
  const providers = useQuery<any[]>('/api/providers');
  const [form, setForm] = useState({ providerId: '', startLimit: '5', increment: '5', target: '40', everyDays: '1' });
  const { run, busy } = useAction();
  const tbody = useRef<HTMLTableSectionElement>(null);
  useLayoutEffect(() => {
    if (!tbody.current || reducedMotion()) return;
    const rows = Array.from(tbody.current.children).slice(0, 25);
    const tw = gsap.fromTo(rows, { autoAlpha: 0, x: -6 }, { autoAlpha: 1, x: 0, stagger: 0.015, duration: 0.3, clearProps: 'all' });
    return () => { tw.kill(); };
  }, [w.data]);
  const c = w.data?.counts ?? {};
  const start = () => run(() => api('/api/warmup/start', { method: 'POST', body: { providerId: form.providerId, startLimit: +form.startLimit, increment: +form.increment, target: +form.target, everyDays: +form.everyDays } }),
    (x: any) => `Ramp started for ${x.updated} mailbox(es)`).then((x) => { if (x) { w.reload(); onChange(); } });
  const stop = (id: string) => run(() => api('/api/warmup/stop', { method: 'POST', body: { mailboxIds: [id] } }), 'Ramp stopped; limit kept').then(() => { w.reload(); onChange(); });
  const days = Math.max(0, Math.ceil((+form.target - +form.startLimit) / Math.max(1, +form.increment))) * Math.max(1, +form.everyDays);

  return (
    <div className="card" id="warmup" data-stagger>
      <div className="card-h"><Icon.gauge /><h3>Warm-up ramp</h3><span className="spacer" />
        {(['ramping', 'held', 'complete'] as const).map((s) => <Pill key={s} value={s === 'ramping' ? 'running' : s === 'held' ? 'paused' : 'complete'} label={`${c[s] ?? 0} ${s}`} />)}
      </div>
      <div className="card-b stack">
        <Notice tone="plain">New mailboxes and new IPs start at a low daily limit that rises step by step, <b>only</b> while the mailbox's measured hard-bounce and complaint rates stay within the pilot thresholds and it actually used at least half of its current limit. Otherwise it is held, with the reason shown. The ramp sends nothing itself and fakes no engagement.</Notice>
        {canEdit && <div className="grid g-3" style={{ alignItems: 'end' }}>
          <Field label="Provider (active mailboxes without a ramp)"><select className="select" value={form.providerId} onChange={(e) => setForm({ ...form, providerId: e.target.value })}><option value="">Select…</option>{providers.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></Field>
          <div className="grid g-2">
            <Field label="Start / day"><input className="input" type="number" min={1} value={form.startLimit} onChange={(e) => setForm({ ...form, startLimit: e.target.value })} /></Field>
            <Field label="Step +"><input className="input" type="number" min={1} value={form.increment} onChange={(e) => setForm({ ...form, increment: e.target.value })} /></Field>
          </div>
          <div className="grid g-2">
            <Field label="Target / day"><input className="input" type="number" min={1} value={form.target} onChange={(e) => setForm({ ...form, target: e.target.value })} /></Field>
            <Field label="Every N days"><input className="input" type="number" min={1} max={30} value={form.everyDays} onChange={(e) => setForm({ ...form, everyDays: e.target.value })} /></Field>
          </div>
        </div>}
        {canEdit && <div className="row wrap">
          <span className="muted small">Reaches {form.target}/day in about {days} healthy day{days === 1 ? '' : 's'}, longer if any step is held.</span>
          <span className="spacer" />
          <button className="btn primary" disabled={busy || !form.providerId || +form.target < +form.startLimit} onClick={start}><Icon.play />Start ramp</button>
        </div>}
        {w.data && !w.data.mailboxes.length && <Empty title="No ramps yet">Start one for the own-infrastructure cohort before its first campaign.</Empty>}
        {!!w.data?.mailboxes.length && <div className="table-wrap"><table className="t">
          <thead><tr><th>Mailbox</th><th>Provider</th><th>Limit</th><th>Status</th><th>Last decision</th><th /></tr></thead>
          <tbody ref={tbody}>{w.data.mailboxes.map((m: any) => (
            <tr key={m.id}>
              <td className="mono small">{m.email}</td><td className="small">{m.provider}</td>
              <td className="nowrap"><b>{m.daily_limit}</b><span className="muted"> → {m.warmup_target}/day</span>
                <div className="bar" style={{ height: 4, marginTop: 4, width: 90 }}><GrowBar pct={(m.daily_limit / m.warmup_target) * 100} className={m.warmup_status === 'held' ? 'warn' : 'ok'} /></div></td>
              <td><Pill value={m.warmup_status === 'ramping' ? 'running' : m.warmup_status === 'held' ? 'paused' : 'complete'} label={m.warmup_status} /></td>
              <td className="small muted" style={{ maxWidth: 360 }}>{m.warmup_note}</td>
              <td>{canEdit && m.warmup_status !== 'complete' && <button className="btn sm" disabled={busy} onClick={() => stop(m.id)}>Stop</button>}</td>
            </tr>
          ))}</tbody></table></div>}
      </div>
    </div>
  );
}
