import { useMemo, useRef, useState, type ReactNode } from 'react';
import { Link } from 'react-router-dom';
import { qs } from '../api';
import { CountUp, GrowBar, usePageEnter } from '../anim';
import { can, isMailboxMode, useMe } from '../App';
import { Empty, fmtAgo, Icon, Notice, Pill, Skeleton, useQuery } from '../ui';

const RANGES = [{ k: '24h', d: 1, label: 'Today' }, { k: '7d', d: 7, label: '7 days' }, { k: '30d', d: 30, label: '30 days' }, { k: '90d', d: 90, label: '90 days' }];
const DNS_ROWS = [
  { k: 'mx', name: 'MX', what: 'receiving mail' },
  { k: 'spf', name: 'SPF', what: 'who may send' },
  { k: 'dkim', name: 'DKIM', what: 'signed mail' },
  { k: 'dmarc', name: 'DMARC', what: 'policy' },
] as const;
const plural = (n: number, one: string, many = `${one}s`) => `${n.toLocaleString()} ${n === 1 ? one : many}`;
const share = (n: number, total: number) => (total ? (n / total) * 100 : 0);

type Todo = { tone: 'bad' | 'warn' | 'info' | 'ok'; icon: ReactNode; title: string; text: string; to?: string; cta?: string };

/** What the user should do next, most urgent first. Every line comes from a live count. */
function buildTodos(d: any, m: any, pausedIps: any[] = []): Todo[] {
  const out: Todo[] = [];
  if (!d.total) out.push({ tone: 'info', icon: <Icon.globe size={16} />, title: 'Add your first domain', text: 'Type the domain name. The panel finds its DNS host and mail provider.', to: '/domains', cta: 'Add domain' });
  if (pausedIps.length) out.push({ tone: 'bad', icon: <Icon.alert size={16} />, title: `${plural(pausedIps.length, 'sending IP')} paused`, text: `${pausedIps.map((i) => i.ip).join(', ')}: mail of the mailboxes on ${pausedIps.length === 1 ? 'it' : 'them'} is held back. Fix the cause, then resume.`, to: '/providers', cta: 'Open mail servers' });
  if (m.failed) out.push({ tone: 'bad', icon: <Icon.alert size={16} />, title: `${plural(m.failed, 'mailbox', 'mailboxes')} failed`, text: 'Open the mailbox to see which step failed, then retry.', to: '/mailboxes', cta: 'Review' });
  if (d.unhealthy) out.push({ tone: 'bad', icon: <Icon.dns size={16} />, title: `${plural(d.unhealthy, 'domain')} with DNS problems`, text: 'A required DNS record is missing or wrong. The DNS page shows exactly what to add.', to: '/dns', cta: 'Fix DNS' });
  if (m.warning) out.push({ tone: 'warn', icon: <Icon.alert size={16} />, title: `${plural(m.warning, 'mailbox', 'mailboxes')} with a warning`, text: 'They still work, but something should be checked.', to: '/mailboxes', cta: 'Review' });
  if (d.never_checked) out.push({ tone: 'warn', icon: <Icon.dns size={16} />, title: `${plural(d.never_checked, 'domain')} not checked yet`, text: 'Run a DNS check to see whether the records are in place.', to: '/dns', cta: 'Check DNS' });
  if (d.total && !m.total) out.push({ tone: 'info', icon: <Icon.mail size={16} />, title: 'Create your first mailboxes', text: 'Pick a domain, type the names, and the panel creates and tests them.', to: '/provisioning', cta: 'Create' });
  if (m.awaiting) out.push({ tone: 'info', icon: <Icon.refresh size={16} />, title: `${plural(m.awaiting, 'mailbox', 'mailboxes')} being created`, text: 'Created and tested automatically. Nothing to do.', to: '/provisioning', cta: 'Progress' });
  if (!out.length) out.push({ tone: 'ok', icon: <Icon.check size={16} />, title: 'Everything is working', text: 'No failed mailboxes and no DNS problems. Nothing needs your attention.' });
  return out;
}

export default function Dashboard() {
  const me = useMe();
  const simple = isMailboxMode(me);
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
  const dom = inv?.domains;
  const filtered = !!(domainId || providerId || mailboxStatus);
  const hour = new Date().getHours();
  const greeting = hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening';
  const firstName = me.name?.split(' ')[0] ?? '';
  /** One sentence that says where things stand, from live counts only. */
  const summary = !dom ? '' : !dom.total ? 'Nothing is set up yet. Start by adding your first domain.'
    : !mb.total ? `${plural(dom.total, 'domain')} connected. Next, create your first mailboxes.`
      : `${mb.active.toLocaleString()} of ${plural(mb.total, 'mailbox', 'mailboxes')} ready to use on ${plural(dom.total, 'domain')}.`;
  const todos = dom ? buildTodos(dom, mb, data?.pausedSendingIps ?? []) : [];
  const steps = [
    { n: 1, t: 'Add your domain', d: 'Just type its name. The panel finds the rest.', to: '/domains', done: !!dom?.total },
    { n: 2, t: 'Add the DNS records', d: 'The panel shows exactly what to add, and checks it.', to: '/dns', done: !!dom?.active },
    { n: 3, t: 'Create mailboxes', d: 'As many as you need, on your own domain.', to: '/provisioning', done: !!mb?.total },
    { n: 4, t: 'Send them to your tool', d: 'Instantly or Smartlead: a file, or one click.', to: '/mailboxes', done: false },
  ];
  const mailboxParts = !mb ? [] : [
    { label: 'Ready', n: mb.active, cls: 'ok', color: 'var(--ok)' },
    { label: 'Being created', n: mb.awaiting, cls: 'warn', color: 'var(--warn)' },
    { label: 'Need attention', n: mb.failed + mb.warning, cls: 'bad', color: 'var(--bad)' },
    { label: 'Paused or disabled', n: mb.paused + mb.disabled, cls: 'neutral', color: 'var(--border-strong)' },
  ];

  return (
    <div className="page stack" ref={ref} style={{ gap: 18 }}>
      <div className="card dash-hero" data-stagger>
        <div style={{ minWidth: 0, flex: '1 1 320px' }}>
          <h2>{greeting}{firstName ? `, ${firstName}` : ''}</h2>
          <div className="dash-hero-sub">{data ? summary : <Skeleton w={260} />}</div>
        </div>
        {can(me, 'operator') && <div className="row wrap">
          <Link to="/domains" className="btn"><Icon.globe />Add a domain</Link>
          <Link to="/provisioning" className="btn primary"><Icon.plus />Create mailboxes</Link>
        </div>}
      </div>

      <div className="dash-toolbar" data-stagger>
        <span className="muted small">Showing</span>
        <div className="dash-seg">
          {RANGES.map((r) => <button key={r.k} className={`btn sm ${range === r.k ? 'primary' : 'ghost'}`} onClick={() => setRange(r.k)}>{r.label}</button>)}
        </div>
        <select className="select" aria-label="Domain" value={domainId} onChange={(e) => setDomainId(e.target.value)}>
          <option value="">All domains</option>
          {domains.data?.items.map((d: any) => <option key={d.id} value={d.id}>{d.name}</option>)}
        </select>
        <select className="select" aria-label="Mail server" value={providerId} onChange={(e) => setProviderId(e.target.value)}>
          <option value="">All mail servers</option>
          {providers.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
        </select>
        <select className="select" aria-label="Mailbox status" value={mailboxStatus} onChange={(e) => setMailboxStatus(e.target.value)}>
          <option value="">Any mailbox status</option>
          {['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'].map((s) => <option key={s}>{s}</option>)}
        </select>
        {filtered && <button className="btn sm ghost" onClick={() => { setDomainId(''); setProviderId(''); setMailboxStatus(''); }}><Icon.x size={14} />Clear filters</button>}
        <span className="spacer" />
        {loading && <span className="spinner" />}
        <span className="muted small">Live figures · updates every 15 seconds</span>
      </div>

      {!data ? <div className="grid g-4">{Array.from({ length: 4 }, (_, i) => <div key={i} className="card kpi"><Skeleton w={90} /><div style={{ height: 12 }} /><Skeleton h={26} w={70} /></div>)}</div> : <>
        {simple ? <div className="grid g-4">
          <Kpi label="Domains" value={dom.total} sub={`${dom.active} fully set up`} icon={<Icon.globe />} to="/domains" />
          <Kpi label="Mailboxes ready" value={mb.active} tone="ok" sub={mb.total ? `of ${mb.total.toLocaleString()} mailboxes` : 'No mailboxes yet'} icon={<Icon.mail />} to="/mailboxes" />
          <Kpi label="Being created" value={mb.awaiting} tone={mb.awaiting ? 'warn' : undefined} sub="created and tested automatically" icon={<Icon.refresh />} to="/provisioning" />
          <Kpi label="Need attention" value={mb.failed + mb.warning} tone={mb.failed + mb.warning ? 'bad' : undefined} sub={`${mb.failed} failed · ${mb.warning} warning`} icon={<Icon.alert />} to="/mailboxes" />
        </div> : <div className="grid g-4">
          <Kpi label="Domains" value={dom.total} sub={`${dom.active} active · ${dom.unhealthy} need attention`} icon={<Icon.globe />} to="/domains" />
          <Kpi label="Mailboxes" value={mb.total} sub={`${mb.paused} paused · ${mb.disabled} disabled`} icon={<Icon.mail />} to="/mailboxes" />
          <Kpi label="Active mailboxes" value={mb.active} tone="ok" sub={mb.total ? `${Math.round((mb.active / mb.total) * 100)}% of inventory` : 'No mailboxes yet'} icon={<Icon.check />} to="/mailboxes" />
          <Kpi label="Failed / warning" value={mb.failed + mb.warning} tone={mb.failed + mb.warning ? 'bad' : undefined} sub={`${mb.failed} failed · ${mb.warning} warning`} icon={<Icon.alert />} to="/mailboxes" />
          <Kpi label="Awaiting provisioning" value={mb.awaiting} tone={mb.awaiting ? 'warn' : undefined} sub="pending · provisioning · testing" icon={<Icon.refresh />} to="/provisioning" />
          <Kpi label="SMTP auth success" value={data.smtp.authSuccessRate} decimals={1} suffix="%" tone="ok" sub={`${data.smtp.auth_ok} of ${data.smtp.auth_attempted} attempts in range`} icon={<Icon.key />} />
          <Kpi label="Provisioning success" value={data.provisioning.successRate} decimals={1} suffix="%" sub={`${data.provisioning.succeeded} ok · ${data.provisioning.failed} failed · ${data.provisioning.in_flight} in flight`} icon={<Icon.rocket />} />
          <Kpi label="Avg DNS readiness" value={dom.avg_readiness} suffix="/100" sub={`${dom.never_checked} never checked`} icon={<Icon.dns />} to="/dns" />
        </div>}

        <div className="grid g-3">
          <div className="card" data-stagger style={{ gridColumn: 'span 2' }}>
            <div className="card-h"><Icon.flag /><h3>What to do next</h3><span className="spacer" />{filtered && <span className="muted small">for the current filters</span>}</div>
            <div className="card-b stack" style={{ gap: 8 }}>
              {todos.map((t, i) => {
                const body = <>
                  <span className="todo-icon">{t.icon}</span>
                  <span style={{ minWidth: 0, flex: 1 }}><b>{t.title}</b><span className="muted small" style={{ display: 'block' }}>{t.text}</span></span>
                  {t.cta && <span className="todo-cta">{t.cta} →</span>}
                </>;
                return t.to ? <Link key={i} to={t.to} className={`todo link ${t.tone}`}>{body}</Link> : <div key={i} className={`todo ${t.tone}`}>{body}</div>;
              })}
            </div>
          </div>
          <div className="card" data-stagger>
            <div className="card-h"><Icon.mail /><h3>Your mailboxes</h3><span className="spacer" /><Link to="/mailboxes" className="small">Open →</Link></div>
            <div className="card-b stack">
              {mb.total ? <>
                <div className="row" style={{ alignItems: 'baseline' }}><b style={{ fontSize: 24, letterSpacing: '-.02em' }}><CountUp value={mb.total} /></b><span className="muted">in total</span></div>
                <div className="bar" style={{ height: 10 }}>{mailboxParts.map((p) => <GrowBar key={p.label} pct={share(p.n, mb.total)} className={p.cls} />)}</div>
                <div className="stack" style={{ gap: 6 }}>
                  {mailboxParts.map((p) => <div key={p.label} className="statline"><i style={{ background: p.color }} /><span>{p.label}</span><span className="spacer" /><b>{p.n.toLocaleString()}</b></div>)}
                </div>
              </> : <Empty title="No mailboxes yet" icon={<Icon.mail size={28} />}>Create them on one of your domains.</Empty>}
            </div>
          </div>
        </div>

        {simple && <div className="card" data-stagger>
          <div className="card-h"><Icon.rocket /><h3>Getting set up</h3><span className="spacer" /><span className="muted small">{steps.filter((x) => x.done).length} of 4 steps done</span></div>
          <div className="card-b steps-row">
            {steps.map((st) => (
              <Link key={st.n} to={st.to} className={`step-card ${st.done ? 'done' : ''}`}><span className="step-n">{st.done ? <Icon.check size={15} /> : st.n}</span><b>{st.t}</b><span className="muted small">{st.d}</span></Link>
            ))}
          </div>
        </div>}

        <div className="grid g-3">
          <div className="card" data-stagger>
            <div className="card-h"><Icon.dns /><h3>{simple ? 'DNS setup' : 'Domain authentication'}</h3><span className="spacer" /><Link to="/dns" className="small">Details →</Link></div>
            <div className="card-b stack">
              {dom.total ? <>
                {DNS_ROWS.map((r) => {
                  const a = dom.auth[r.k];
                  return (
                    <div key={r.k}>
                      <div className="row small" style={{ marginBottom: 6 }}><b>{r.name}</b><span className="muted">{r.what}</span><span className="spacer" /><span style={{ color: a.fail ? 'var(--bad)' : undefined }}>{a.pass} of {dom.total} pass</span></div>
                      <div className="bar" title={`${a.pass} pass · ${a.warn} warning · ${a.fail} fail · ${a.other} not checked`}>
                        <GrowBar pct={share(a.pass, dom.total)} className="ok" /><GrowBar pct={share(a.warn, dom.total)} className="warn" /><GrowBar pct={share(a.fail, dom.total)} className="bad" /><GrowBar pct={share(a.other, dom.total)} className="neutral" />
                      </div>
                    </div>
                  );
                })}
                <div className="legend" style={{ flexWrap: 'wrap' }}><span><i style={{ background: 'var(--ok)' }} />Pass</span><span><i style={{ background: 'var(--warn)' }} />Warning</span><span><i style={{ background: 'var(--bad)' }} />Fail</span><span><i style={{ background: 'var(--border-strong)' }} />Not checked</span></div>
              </> : <Empty title="No domains yet" icon={<Icon.globe size={28} />}>DNS results appear once a domain is added.</Empty>}
            </div>
          </div>
          <div className="card" data-stagger>
            <div className="card-h"><Icon.gauge /><h3>Room for more mailboxes</h3></div>
            <div className="card-b stack">
              {cap.data ? <>
                <div className="row" style={{ alignItems: 'baseline' }}><b style={{ fontSize: 24, letterSpacing: '-.02em' }}><CountUp value={Math.max(0, cap.data.totals.capacity - cap.data.totals.mailboxes)} /></b><span className="muted">free slots</span></div>
                <div className="bar" style={{ height: 10 }}><GrowBar pct={share(cap.data.totals.mailboxes, cap.data.totals.capacity)} className="accent" /></div>
                <div className="small muted">{cap.data.totals.mailboxes.toLocaleString()} of {cap.data.totals.capacity.toLocaleString()} slots used</div>
                {!simple && <div className="small muted">Queue backlog {cap.data.throughput.backlog} · {cap.data.throughput.finished_1h} jobs/h · avg job {cap.data.throughput.avg_job_seconds ?? '—'}s</div>}
                {cap.data.recommendations.map((r: string, i: number) => <Notice key={i} tone="plain">{r}</Notice>)}
              </> : <Skeleton h={60} />}
            </div>
          </div>
          <div className="card" data-stagger>
            <div className="card-h"><Icon.key /><h3>{simple ? 'Mailbox login checks' : 'SMTP authentication tests'}</h3><span className="spacer" />
              <div className="legend"><span><i style={{ background: 'var(--ok)' }} />OK</span><span><i style={{ background: 'var(--bad)' }} />Failed</span></div></div>
            <div className="card-b">
              {data.smtp.byDay.length ? <DayBars rows={data.smtp.byDay} from={data.range.from} to={data.range.to} /> : simple ? <Empty title="No login checks yet">They run automatically each time a mailbox is created.</Empty>
                : <Empty title="No SMTP tests in this range">Run tests from the Mailboxes page or provision a batch.</Empty>}
              {data.smtp.byDay.length > 0 && <div className="row wrap small muted" style={{ marginTop: 12 }}>
                <span>Connect {data.smtp.connectRate ?? '—'}%</span>·<span>TLS {data.smtp.tlsRate ?? '—'}%</span>·<span>Auth {data.smtp.authSuccessRate ?? '—'}%</span>·<span>Avg {data.smtp.avg_ms ?? '—'} ms</span>
              </div>}
              {!simple && <div className="muted small" style={{ marginTop: 6 }}>{data.smtp.note}</div>}
            </div>
          </div>
        </div>

        {!simple && <div className="card" data-stagger>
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

        <div className="card" data-stagger>
          <div className="card-h"><Icon.alert /><h3>{simple ? 'Recent problems' : 'Recent infrastructure errors'}</h3><span className="spacer" /><span className="muted small">{data.errors.length} in this period</span></div>
          {data.errors.length ? (
            <div className="table-wrap"><table className="t"><thead><tr><th>Source</th><th>Mailbox</th><th>Stage</th><th>Error</th><th>When</th></tr></thead>
              <tbody>{data.errors.map((e: any, i: number) => (
                <tr key={i}><td><span className="tag">{e.source}</span></td><td className="mono">{e.subject}</td><td>{e.detail}</td><td className="small" style={{ maxWidth: 520 }}>{e.message}</td><td className="nowrap muted">{fmtAgo(e.at)}</td></tr>
              ))}</tbody></table></div>
          ) : <Empty title="No problems in this period" icon={<Icon.shield size={28} />}>Failed logins and creation errors would be listed here.</Empty>}
        </div>
      </>}
    </div>
  );
}

function Kpi({ label, value, sub, tone, icon, decimals, suffix, to }: { label: string; value: number | null; sub?: string; tone?: 'ok' | 'bad' | 'warn'; icon?: ReactNode; decimals?: number; suffix?: string; to?: string }) {
  const body = <>
    {icon && <span className="kpi-icon">{icon}</span>}
    <div className="kpi-label">{label}</div>
    <div className="kpi-value"><CountUp value={value} decimals={decimals} suffix={suffix} /></div>
    {sub && <div className="kpi-sub">{sub}</div>}
  </>;
  return to ? <Link to={to} className={`card kpi kpi-link ${tone ?? ''}`} data-stagger>{body}</Link> : <div className={`card kpi ${tone ?? ''}`} data-stagger>{body}</div>;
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
