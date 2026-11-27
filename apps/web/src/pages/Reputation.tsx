import { useRef, useState } from 'react';
import { api } from '../api';
import { CountUp, usePageEnter } from '../anim';
import { can, useMe } from '../App';
import { Empty, Field, fmtAgo, Icon, Modal, Notice, Pill, useAction, useQuery } from '../ui';

const STATUS: Record<string, string> = { clean: 'ok', listed: 'failed', error: 'warning' };

function Checks({ checks }: { checks: Array<{ list: string; status: string; response: string }> }) {
  if (!checks.length) return <span className="muted small">not checked</span>;
  return <div className="row wrap" style={{ gap: 6 }}>{checks.map((c) => <span key={c.list} title={c.response}><Pill value={STATUS[c.status]} label={`${c.list.split('.')[0]} ${c.status}`} /></span>)}</div>;
}

export default function Reputation() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const { data: r, reload } = useQuery<any>('/api/reputation', { poll: 20000 });
  const providers = useQuery<any[]>('/api/providers');
  const [adding, setAdding] = useState(false);
  const [ip, setIp] = useState({ ip: '', expectedPtr: '', providerId: '', notes: '' });
  const [filter, setFilter] = useState<'all' | 'listed' | 'error'>('all');
  const { run, busy } = useAction();
  usePageEnter(ref, [!!r]);
  const domains = (r?.domains ?? []).filter((d: any) => filter === 'all' || d.checks.some((c: any) => c.status === filter));

  return (
    <div className="page stack" ref={ref} style={{ gap: 16 }}>
      <div className="row wrap" data-stagger>
        <Notice tone="plain">Blocklist lookups for domains (Spamhaus DBL, SURBL) and sending IPs (Spamhaus ZEN, SpamCop, Barracuda, PSBL), plus PTR / forward-confirmed reverse DNS. A newly listed domain gets its mailboxes paused automatically; delisting never resumes them automatically.</Notice>
        {can(me, 'operator') && <button className="btn primary" style={{ flex: 'none' }} disabled={busy} onClick={() => run(() => api<any>('/api/reputation/check', { method: 'POST', body: {} }), (x: any) => x.mode === 'queued' ? `${x.queued} checks queued` : 'Checks complete').then(reload)}><Icon.refresh />Run checks now</button>}
      </div>
      {r?.note && <Notice tone="warn">{r.note}</Notice>}
      {r && <div className="grid g-4">
        {[['Listed domains', r.summary.domainsListed, 'bad'], ['Listed IPs', r.summary.ipsListed, 'bad'], ['Lookup errors', r.summary.errors, 'warn'], ['Never checked', r.summary.unchecked, '']].map(([l, n, t]) => (
          <div key={l as string} className={`card kpi ${n ? t : ''}`} data-stagger><div className="kpi-label">{l}</div><div className="kpi-value"><CountUp value={n as number} /></div></div>
        ))}
      </div>}

      <div className="card" data-stagger>
        <div className="card-h"><Icon.server /><h3>Sending IPs</h3><span className="spacer" />{can(me, 'admin') && <button className="btn sm" onClick={() => setAdding(true)}><Icon.plus />Add IP</button>}</div>
        {r?.ips.length ? <div className="table-wrap"><table className="t"><thead><tr><th>IP</th><th>Provider</th><th>PTR</th><th>FCrDNS</th><th>Blocklists</th><th>Checked</th></tr></thead>
          <tbody>{r.ips.map((i: any) => (
            <tr key={i.id}><td className="mono">{i.ip}</td><td>{i.provider ?? '—'}</td>
              <td className="mono small">{i.ptr_actual?.join(', ') || <span className="muted">none</span>}{i.expected_ptr && <div className="muted">expected {i.expected_ptr}</div>}</td>
              <td>{i.fcrdns_ok == null ? <span className="muted">—</span> : <Pill value={i.fcrdns_ok ? 'ok' : 'failed'} label={i.fcrdns_ok ? 'pass' : 'fail'} />}</td>
              <td><Checks checks={i.checks} /></td><td className="muted small nowrap">{fmtAgo(i.last_checked_at)}</td></tr>
          ))}</tbody></table></div> : <Empty title="No sending IPs registered">Add the IPs of our own MTA once the /24 is leased. Maildoso does not publish its shared IPs.</Empty>}
      </div>

      <div className="card" data-stagger>
        <div className="card-h"><Icon.globe /><h3>Domains</h3><span className="spacer" />
          {(['all', 'listed', 'error'] as const).map((f) => <button key={f} className={`btn sm ${filter === f ? 'primary' : 'ghost'}`} onClick={() => setFilter(f)}>{f}</button>)}</div>
        {domains.length ? <div className="table-wrap"><table className="t"><thead><tr><th>Domain</th><th>Status</th><th>Blocklists</th></tr></thead>
          <tbody>{domains.slice(0, 500).map((d: any) => <tr key={d.id}><td>{d.name}</td><td><Pill value={d.status} /></td><td><Checks checks={d.checks} /></td></tr>)}</tbody></table></div>
          : <Empty title={filter === 'all' ? 'No domains' : `No ${filter} domains`} />}
      </div>

      <div className="card" data-stagger>
        <div className="card-h"><Icon.list /><h3>Listing events</h3></div>
        {r?.events.length ? <div className="table-wrap"><table className="t"><thead><tr><th>When</th><th>Target</th><th>List</th><th>Event</th><th>Action</th></tr></thead>
          <tbody>{r.events.map((e: any) => <tr key={e.id}><td className="muted nowrap">{fmtAgo(e.created_at)}</td><td className="mono">{e.target}</td><td>{e.list}</td>
            <td><Pill value={e.event === 'listed' ? 'failed' : 'ok'} label={e.event} /></td><td className="small">{e.action_taken}</td></tr>)}</tbody></table></div>
          : <Empty title="No listings recorded" icon={<Icon.shield size={28} />} />}
      </div>

      <Modal open={adding} onClose={() => setAdding(false)} title="Add sending IP" footer={<><button className="btn" onClick={() => setAdding(false)}>Cancel</button>
        <button className="btn primary" disabled={busy || !ip.ip} onClick={() => run(() => api('/api/sending-ips', { method: 'POST', body: { ip: ip.ip, expectedPtr: ip.expectedPtr || null, providerId: ip.providerId || null, notes: ip.notes || null } }), 'IP added').then((x) => { if (x) { setAdding(false); setIp({ ip: '', expectedPtr: '', providerId: '', notes: '' }); reload(); } })}>Add</button></>}>
        <div className="grid g-2">
          <Field label="IPv4 address"><input className="input" value={ip.ip} onChange={(e) => setIp({ ...ip, ip: e.target.value })} /></Field>
          <Field label="Expected PTR hostname"><input className="input" value={ip.expectedPtr} onChange={(e) => setIp({ ...ip, expectedPtr: e.target.value })} placeholder="mta1.mail.example" /></Field>
          <Field label="Provider"><select className="select" value={ip.providerId} onChange={(e) => setIp({ ...ip, providerId: e.target.value })}><option value="">—</option>{providers.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select></Field>
          <Field label="Notes"><input className="input" value={ip.notes} onChange={(e) => setIp({ ...ip, notes: e.target.value })} /></Field>
        </div>
      </Modal>
    </div>
  );
}
