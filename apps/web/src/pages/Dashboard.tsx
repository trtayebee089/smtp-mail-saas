import { useMemo, useRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { qs } from '../api';
import { CountUp, GrowBar, usePageEnter } from '../anim';
import { isMailboxMode, useMe } from '../App';
import { Empty, fmtAgo, Icon, Notice, Pill, Skeleton, useQuery } from '../ui';

const RANGES = [{ k: '24h', d: 1 }, { k: '7d', d: 7 }, { k: '30d', d: 30 }, { k: '90d', d: 90 }];

export default function Dashboard() {
  const simple = isMailboxMode(useMe());
  const ref = useRef<HTMLDivElement>(null);
  const [range, setRange] = useState('30d');
  const [domainId, setDomainId] = useState('');
  const [providerId, setProviderId] = useState('');
  const [mailboxStatus, setMailboxStatus] = useState('');
  const from = useMemo(() => new Date(Date.now() - RANGES.find((r) => r.k === range)!.d * 86400_000).toISOString(), [range]);
  const { data, loading } = useQuery<any>(`/api/dashboard${qs({ from, domainId, providerId, mailboxStatus })}`, { poll: 15000 });
  const cap = useQuery<any>('/api/capacity', { poll: 15000 });
  const providers = useQuery<any[]>('/api/providers');
  const domains = useQuery<any>('/api/domains?pageSize=200&sort=name&dir=asc');
  usePageEnter(ref, [!!data]);

  const inv = data?.inventory;
  const mb = inv?.mailboxes;
  return (
    <div className="page stack" ref={ref} style={{ gap: 18 }}>
      <div className="row wrap" data-stagger>
        <div className="row" style={{ gap: 4, background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 9, padding: 3 }}>
          {RANGES.map((r) => <button key={r.k} className={`btn sm ${range === r.k ? 'primary' : 'ghost'}`} onClick={() => setRange(r.k)}>{r.k}</button>)}
        </div>
        <select className="select" value={domainId} onChange={(e) => setDomainId(e.target.value)}>
          <option value="">All domains</option>
          {domains.data?.items.map((d: any) => <option key={d.id} value={d.id}>{d.name}</option>)}
        </select>
        <select className="select" value={providerId} onChange={(e) => setProviderId(e.target.value)}>
          <option value="">All providers</option>
          {providers.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </select>
        <select className="select" value={mailboxStatus} onChange={(e) => setMailboxStatus(e.target.value)}>
          <option value="">Any mailbox status</option>
          {['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'].map((s) => <option key={s}>{s}</option>)}
        </select>
        <span className="spacer" />
        {loading && <span className="spinner" />}
        <span className="muted small">Auto-refresh 15s · all figures from live records</span>
      </div>

      {!data ? <div className="grid g-4">{Array.from({ length: 8 }, (_, i) => <div key={i} className="card kpi"><Skeleton w={90} /><div style={{ height: 12 }} /><Skeleton h={26} w={70} /></div>)}</div> : <>
        {simple ? <>
          <div className="grid g-4">
            <Kpi label="Domains" value={inv.domains.total} sub={`${inv.domains.active} fully set up`} icon={<Icon.globe size={14} />} />
            <Kpi label="Mailboxes ready" value={mb.active} tone="ok" sub={mb.total ? `of ${mb.total} mailboxes` : 'No mailboxes yet'} icon={<Icon.mail size={14} />} />
            <Kpi label="Being created" value={mb.awaiting} tone={mb.awaiting ? 'warn' : undefined} sub="created and tested automatically" />
            <Kpi label="Need attention" value={mb.failed + mb.warning} tone={mb.failed + mb.warning ? 'bad' : undefined} sub={`${mb.failed} failed · ${mb.warning} warning`} />
          </div>
          <div className="card" data-stagger>
            <div className="card-h"><Icon.rocket /><h3>How it works</h3></div>
            <div className="card-b steps-row">
              {[['1', 'Add your domain', 'Just type its name. The panel finds the rest.', '/domains'],
                ['2', 'Add the DNS records', 'The panel shows exactly what to add, and checks it.', '/dns'],
                ['3', 'Create mailboxes', 'As many as you need, on your own domain.', '/provisioning'],
                ['4', 'Send them to your tool', 'Instantly or Smartlead: a file, or one click.', '/mailboxes']].map(([n, t, d, to]) => (
                <Link key={n} to={to} className="step-card"><span className="step-n">{n}</span><b>{t}</b><span className="muted small">{d}</span></Link>
              ))}
            </div>
          </div>
        </> : <div className="grid g-4">
          <Kpi label="Domains" value={inv.domains.total} sub={`${inv.domains.active} active · ${inv.domains.unhealthy} need attention`} icon={<Icon.globe size={14} />} />
          <Kpi label="Mailboxes" value={mb.total} sub={`${mb.paused} paused · ${mb.disabled} disabled`} icon={<Icon.mail size={14} />} />
          <Kpi label="Active mailboxes" value={mb.active} tone="ok" sub={mb.total ? `${Math.round((mb.active / mb.total) * 100)}% of inventory` : 'No mailboxes yet'} />
          <Kpi label="Failed / warning" value={mb.failed + mb.warning} tone={mb.failed + mb.warning ? 'bad' : undefined} sub={`${mb.failed} failed · ${mb.warning} warning`} />
          <Kpi label="Awaiting provisioning" value={mb.awaiting} tone={mb.awaiting ? 'warn' : undefined} sub="pending · provisioning · testing" />
          <Kpi label="SMTP auth success" value={data.smtp.authSuccessRate} decimals={1} suffix="%" tone="ok" sub={`${data.smtp.auth_ok} of ${data.smtp.auth_attempted} attempts in range`} />
          <Kpi label="Provisioning success" value={data.provisioning.successRate} decimals={1} suffix="%" sub={`${data.provisioning.succeeded} ok · ${data.provisioning.failed} failed · ${data.provisioning.in_flight} in flight`} />
          <Kpi label="Avg DNS readiness" value={inv.domains.avg_readiness} suffix="/100" sub={`${inv.domains.never_checked} never checked`} />
        </div>}

        <div className="grid g-3">
          <div className="card" data-stagger style={{ gridColumn: 'span 2' }}>
            <div className="card-h"><h3>{simple ? 'Mailbox login checks' : 'SMTP authentication tests'}</h3><span className="spacer" />
              <div className="legend"><span><i style={{ background: 'var(--ok)' }} />Auth OK</span><span><i style={{ background: 'var(--bad)' }} />Failed</span></div></div>
            <div className="card-b">
              {data.smtp.byDay.length ? <DayBars rows={data.smtp.byDay} from={data.range.from} to={data.range.to} /> : simple ? <Empty title="No login checks yet">They run automatically each time a mailbox is created.</Empty>
                : <Empty title="No SMTP tests in this range">Run tests from the Mailboxes page or provision a batch.</Empty>}
              <div className="row wrap small muted" style={{ marginTop: 12 }}>
                <span>Connect {data.smtp.connectRate ?? '—'}%</span>·<span>TLS {data.smtp.tlsRate ?? '—'}%</span>·<span>Auth {data.smtp.authSuccessRate ?? '—'}%</span>·<span>Avg {data.smtp.avg_ms ?? '—'} ms</span>
              </div>
              <div className="muted small" style={{ marginTop: 6 }}>{data.smtp.note}</div>
            </div>
          </div>
          <div className="card" data-stagger>
            <div className="card-h"><h3>{simple ? 'DNS setup' : 'Domain authentication'}</h3><span className="spacer" /><Link to="/domains" className="small">Details →</Link></div>
            <div className="card-b stack">
              {(['mx', 'spf', 'dkim', 'dmarc'] as const).map((k) => {
                const a = inv.domains.auth[k]; const t = inv.domains.total || 1;
                return (
                  <div key={k}>
                    <div className="row small" style={{ marginBottom: 6 }}><b style={{ width: 52 }}>{k.toUpperCase()}</b><span className="muted">{a.pass} pass · {a.warn} warn · {a.fail} fail · {a.other} unchecked</span></div>
                    <div className="bar"><GrowBar pct={(a.pass / t) * 100} className="ok" /><GrowBar pct={(a.warn / t) * 100} className="warn" /><GrowBar pct={(a.fail / t) * 100} className="bad" /><GrowBar pct={(a.other / t) * 100} className="neutral" /></div>
                  </div>
                );
              })}
            </div>
          </div>
        </div>

        <div className="grid g-3">
          {!simple && <div className="card" data-stagger style={{ gridColumn: 'span 2' }}>
            <div className="card-h"><h3>Sending &amp; reputation signals</h3><span className="spacer" /><Pill value={data.sending.hasData ? 'active' : 'not_started'} label={data.sending.hasData ? 'live' : 'no sending data yet'} /></div>
            <div className="card-b">
              {data.sending.hasData ? (
                <div className="grid g-4">
                  <Mini label="Messages sent" v={data.sending.sent} /><Mini label="Accepted" v={data.sending.accepted} />
                  <Mini label="Hard bounce rate" v={data.sending.hardBounceRate} suffix="%" /><Mini label="Complaint rate" v={data.sending.complaintRate} suffix="%" decimals={2} />
                </div>
              ) : <Notice tone="plain">No sending events in this range. No placeholder numbers are shown. {data.sending.note}</Notice>}
            </div>
          </div>}
          <div className="card" data-stagger style={simple ? { gridColumn: 'span 3' } : undefined}>
            <div className="card-h"><h3>Capacity</h3><span className="spacer" /><Icon.gauge /></div>
            <div className="card-b stack">
              {cap.data ? <>
                <div className="row"><b style={{ fontSize: 22 }}><CountUp value={cap.data.totals.mailboxes} /></b><span className="muted">of {cap.data.totals.capacity.toLocaleString()} slots used</span></div>
                <div className="bar"><GrowBar pct={cap.data.totals.capacity ? (cap.data.totals.mailboxes / cap.data.totals.capacity) * 100 : 0} className="accent" /></div>
                <div className="small muted">Queue backlog {cap.data.throughput.backlog} · {cap.data.throughput.finished_1h} jobs/h · avg job {cap.data.throughput.avg_job_seconds ?? '—'}s</div>
                {cap.data.recommendations.map((r: string, i: number) => <Notice key={i} tone="plain">{r}</Notice>)}
              </> : <Skeleton h={60} />}
            </div>
          </div>
        </div>

        <div className="card" data-stagger>
          <div className="card-h"><h3>{simple ? 'Recent problems' : 'Recent infrastructure errors'}</h3><span className="spacer" /><span className="muted small">{data.errors.length} in range</span></div>
          {data.errors.length ? (
            <div className="table-wrap"><table className="t"><thead><tr><th>Source</th><th>Mailbox</th><th>Stage</th><th>Error</th><th>When</th></tr></thead>
              <tbody>{data.errors.map((e: any, i: number) => (
                <tr key={i}><td><span className="tag">{e.source}</span></td><td className="mono">{e.subject}</td><td>{e.detail}</td><td className="small" style={{ maxWidth: 520 }}>{e.message}</td><td className="nowrap muted">{fmtAgo(e.at)}</td></tr>
              ))}</tbody></table></div>
          ) : <Empty title="No errors recorded in this range" icon={<Icon.shield size={28} />} />}
        </div>
      </>}
    </div>
  );
}

function Kpi({ label, value, sub, tone, icon, decimals, suffix }: { label: string; value: number | null; sub?: string; tone?: 'ok' | 'bad' | 'warn'; icon?: React.ReactNode; decimals?: number; suffix?: string }) {
  return (
    <div className={`card kpi ${tone ?? ''}`} data-stagger>
      <div className="kpi-label">{icon}{label}</div>
      <div className="kpi-value"><CountUp value={value} decimals={decimals} suffix={suffix} /></div>
      {sub && <div className="kpi-sub">{sub}</div>}
    </div>
  );
}

function Mini({ label, v, suffix, decimals }: { label: string; v: number | null; suffix?: string; decimals?: number }) {
  return <div><div className="muted small">{label}</div><div style={{ fontSize: 20, fontWeight: 650 }}><CountUp value={v} suffix={suffix} decimals={decimals} /></div></div>;
}

function DayBars({ rows: raw, from, to }: { rows: Array<{ day: string; ok: number; failed: number }>; from: string; to: string }) {
  // Fill every day of the range (empty days render as gaps, so one busy day is not a full-width block).
  const byDay = new Map(raw.map((r) => [r.day, r]));
  const rows: Array<{ day: string; ok: number; failed: number }> = [];
  for (let d = new Date(from.slice(0, 10)); d.toISOString().slice(0, 10) <= to.slice(0, 10) && rows.length < 92; d.setUTCDate(d.getUTCDate() + 1)) {
    const k = d.toISOString().slice(0, 10);
    rows.push(byDay.get(k) ?? { day: k, ok: 0, failed: 0 });
  }
  const max = Math.max(1, ...rows.map((r) => r.ok + r.failed));
  return (
    <div className="chart-bars" role="img" aria-label="SMTP test results per day">
      {rows.map((r) => (
        <div key={r.day} title={`${r.day}: ${r.ok} ok, ${r.failed} failed`} style={{ height: `${((r.ok + r.failed) / max) * 100}%` }}>
          <span style={{ background: 'var(--ok)', height: `${(r.ok / (r.ok + r.failed || 1)) * 100}%` }} />
          <span style={{ background: 'var(--bad)', height: `${(r.failed / (r.ok + r.failed || 1)) * 100}%` }} />
        </div>
      ))}
    </div>
  );
}
