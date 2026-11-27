import { useMemo, useRef, useState } from 'react';
import { api, qs } from '../api';
import { CountUp, GrowBar, usePageEnter } from '../anim';
import { can, useMe } from '../App';
import { Drawer, Empty, Field, fmtAgo, Icon, Modal, Notice, Pill, Skeleton, useAction, useQuery } from '../ui';

const RANGES = [{ k: '7d', d: 7 }, { k: '14d', d: 14 }, { k: '30d', d: 30 }, { k: '90d', d: 90 }];
const VERDICT: Record<string, { tone: string; label: string }> = {
  go: { tone: 'ok', label: 'Go' }, no_go: { tone: 'failed', label: 'No-go' }, insufficient_data: { tone: 'pending', label: 'Insufficient data' },
};
const CHECK: Record<string, string> = { pass: 'ok', fail: 'failed', insufficient_data: 'pending' };
const PLACE_COLOR: Record<string, string> = { inbox: 'var(--ok)', spam: 'var(--bad)', missing: 'var(--warn)', send_failed: 'var(--muted)', pending: 'var(--border-strong)' };

export default function Pilot() {
  const ref = useRef<HTMLDivElement>(null);
  const [tab, setTab] = useState<'report' | 'placement' | 'seeds'>('report');
  usePageEnter(ref, [tab]);
  return (
    <div className="page stack" ref={ref} style={{ gap: 16 }}>
      <div className="tabs" data-stagger style={{ marginBottom: 0 }}>
        {([['report', 'Pilot report'], ['placement', 'Placement tests'], ['seeds', 'Seed inboxes']] as const).map(([k, l]) => <button key={k} className={tab === k ? 'on' : ''} onClick={() => setTab(k)}>{l}</button>)}
      </div>
      {tab === 'report' && <Report />}
      {tab === 'placement' && <Placement />}
      {tab === 'seeds' && <Seeds />}
    </div>
  );
}

function Report() {
  const [range, setRange] = useState('30d');
  const from = useMemo(() => new Date(Date.now() - RANGES.find((r) => r.k === range)!.d * 86400_000).toISOString(), [range]);
  const { data: r } = useQuery<any>(`/api/pilot/report${qs({ from })}`, { poll: 30000 });
  const q = qs({ from });
  return (
    <div className="stack" style={{ gap: 16 }}>
      <div className="row wrap" data-stagger>
        <div className="row" style={{ gap: 4, background: 'var(--surface)', border: '1px solid var(--border)', borderRadius: 9, padding: 3 }}>
          {RANGES.map((x) => <button key={x.k} className={`btn sm ${range === x.k ? 'primary' : 'ghost'}`} onClick={() => setRange(x.k)}>{x.k}</button>)}
        </div>
        <span className="spacer" />
        <a className="btn sm" href={`/api/pilot/report.md${q}`}><Icon.download />Report (.md)</a>
        <a className="btn sm" href={`/api/pilot/report.csv${qs({ from, level: 'mailbox' })}`}><Icon.download />Mailboxes CSV</a>
        <a className="btn sm" href={`/api/pilot/report.csv${qs({ from, level: 'domain' })}`}><Icon.download />Domains CSV</a>
      </div>
      <Notice tone="plain">Cohorts are providers, e.g. Maildoso compared with our own MTA. Each check shows its target, the measured value and the sample it rests on. Below the minimum sample the verdict is "insufficient data", never a guess. Inbox placement comes only from our own seed inboxes.</Notice>
      {!r ? <Skeleton h={180} /> : !r.cohorts.length ? <div className="card"><Empty title="No providers yet">Add a provider and mailboxes to start the pilot.</Empty></div> : <>
        <div className="grid" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 560px), 1fr))' }}>
          {r.cohorts.map((c: any) => (
            <div key={c.id} className="card" data-stagger>
              <div className="card-h"><Icon.server /><h3>{c.name}</h3><span className="tag">{c.kind}</span><span className="spacer" /><Pill value={VERDICT[c.verdict].tone} label={VERDICT[c.verdict].label} /></div>
              <div className="card-b stack">
                <div className="grid g-4" style={{ gap: 10 }}>
                  <Mini label="Active mailboxes" v={c.active} sub={`of ${c.mailboxes}`} />
                  <Mini label="Accepted" v={c.sending.accepted} sub={`${c.sending.deferred} deferrals`} />
                  <Mini label="Seed inbox" v={c.placement.inboxRate == null ? null : c.placement.inboxRate * 100} suffix="%" decimals={1} sub={`${c.placement.resolved} probes`} />
                  <Mini label="DNS readiness" v={c.readiness} suffix="/100" sub={`${c.domains} domains`} />
                </div>
                <div className="table-wrap"><table className="t"><thead><tr><th>Check</th><th>Target</th><th>Measured</th><th>Sample</th><th>Result</th></tr></thead>
                  <tbody>{c.checks.map((k: any) => (
                    <tr key={k.key}><td>{k.label}</td><td className="muted nowrap">{k.threshold}</td><td className="nowrap" style={{ fontWeight: 600 }}>{k.display}</td>
                      <td className="muted nowrap">{k.sample} / {k.minSample}</td><td><Pill value={CHECK[k.status]} label={k.status.replace('_', ' ')} /></td></tr>
                  ))}</tbody></table></div>
              </div>
            </div>
          ))}
        </div>

        <div className="grid g-2">
          <div className="card" data-stagger>
            <div className="card-h"><h3>Placement by seed provider</h3></div>
            {r.placementByLabel.length ? <div className="card-b stack">
              {r.placementByLabel.map((p: any, i: number) => {
                const t = p.inbox + p.spam + p.missing || 1;
                return (<div key={i}>
                  <div className="row small" style={{ marginBottom: 6 }}><b>{p.provider}</b><span className="muted">→ {p.seed}</span><span className="spacer" /><span className="muted">{p.inbox} inbox · {p.spam} spam · {p.missing} missing</span></div>
                  <div className="bar"><GrowBar pct={(p.inbox / t) * 100} className="ok" /><GrowBar pct={(p.spam / t) * 100} className="bad" /><GrowBar pct={(p.missing / t) * 100} className="warn" /></div>
                </div>);
              })}
            </div> : <Empty title="No placement data in this range">Add seed inboxes and run a placement test.</Empty>}
          </div>
          <div className="card" data-stagger>
            <div className="card-h"><h3>Cohort comparison</h3><span className="spacer" /><Pill value={r.comparison.status === 'ok' ? 'ok' : 'pending'} label={r.comparison.status === 'ok' ? 'comparable' : 'insufficient data'} /></div>
            <div className="card-b stack">
              <div className="muted small">{r.comparison.note}</div>
              {r.comparison.cohorts.map((c: any) => <div key={c.name} className="row"><b>{c.name}</b><span>{(c.inboxRate * 100).toFixed(1)}% inbox</span><span className="muted">gap {c.gapPoints} pts</span><span className="spacer" /><Pill value={c.parity ? 'ok' : 'warning'} label={c.parity ? 'parity' : 'behind'} /></div>)}
            </div>
          </div>
        </div>

        <div className="card" data-stagger>
          <div className="card-h"><Icon.gauge /><h3>Scaling recommendation</h3><span className="spacer" /><span className="muted small">derived from measured data</span></div>
          <div className="card-b stack">
            {r.scaling.recommendations.map((x: string, i: number) => <Notice key={i} tone={/^Do not scale/.test(x) ? 'bad' : /not enough data|not yet measured/.test(x) ? 'warn' : 'plain'}>{x}</Notice>)}
            <div className="table-wrap"><table className="t"><thead><tr><th>Target mailboxes</th><th>Additional mailboxes</th><th>Additional domains</th><th>Provisioning time at measured rate</th></tr></thead>
              <tbody>{r.scaling.targets.map((t: any) => <tr key={t.target}><td><b>{t.target.toLocaleString()}</b></td><td>{t.additionalMailboxes}</td><td>{t.additionalDomains}</td><td>{t.provisioningHours == null ? <span className="muted">not measured yet</span> : `${t.provisioningHours} h`}</td></tr>)}</tbody></table></div>
            <div className="muted small">Measured: provisioning peak {r.scaling.provisioning.peak_per_hour ?? '—'}/h (avg job {r.scaling.provisioning.avg_job_seconds ?? '—'}s) · sending peak {r.scaling.sending.peak_per_hour}/h · {r.scaling.sending.avgPerDay}/day average · configured capacity {r.scaling.inventory.daily_capacity}/day</div>
          </div>
        </div>
      </>}
    </div>
  );
}

function Mini({ label, v, sub, suffix, decimals }: { label: string; v: number | null; sub?: string; suffix?: string; decimals?: number }) {
  return <div><div className="muted small">{label}</div><div style={{ fontSize: 20, fontWeight: 650 }}><CountUp value={v} suffix={suffix} decimals={decimals} /></div>{sub && <div className="muted small">{sub}</div>}</div>;
}

function Placement() {
  const me = useMe();
  const list = useQuery<any[]>('/api/pilot/placement-tests', { poll: 5000 });
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState<string | null>(null);
  return (
    <div className="stack" style={{ gap: 16 }}>
      <div className="row" data-stagger>
        <Notice tone="plain">Each test sends one probe from every chosen mailbox to every seed inbox through the normal sending engine, so limits and spacing apply. It then reads the seed inboxes over IMAP (read-only). Gmail tabs such as Promotions can't be seen over IMAP and count as inbox.</Notice>
        {can(me, 'operator') && <button className="btn primary" style={{ flex: 'none' }} onClick={() => setCreating(true)}><Icon.plus />New placement test</button>}
      </div>
      <div className="card" data-stagger>
        {list.data?.length ? <div className="table-wrap"><table className="t">
          <thead><tr><th>Test</th><th>Status</th><th style={{ width: '34%' }}>Placement</th><th>Inbox</th><th>Spam</th><th>Missing</th><th>Pending</th><th>Created</th></tr></thead>
          <tbody>{list.data.map((t) => {
            const n = t.total || 1;
            return (<tr key={t.id} className="clickable" onClick={() => setOpenId(t.id)}>
              <td><b>{t.name}</b><div className="muted small">{t.created_by_label}</div></td>
              <td><Pill value={t.status === 'running' ? 'running' : t.status === 'completed' ? 'complete' : 'cancelled'} label={t.status} /></td>
              <td><div className="bar" style={{ height: 10 }}><GrowBar pct={(t.inbox / n) * 100} className="ok" /><GrowBar pct={(t.spam / n) * 100} className="bad" /><GrowBar pct={(t.missing / n) * 100} className="warn" /><GrowBar pct={(t.send_failed / n) * 100} className="neutral" /></div></td>
              <td style={{ color: 'var(--ok)', fontWeight: 600 }}>{t.inbox}</td><td style={{ color: t.spam ? 'var(--bad)' : undefined }}>{t.spam}</td><td>{t.missing}</td><td>{t.pending}</td>
              <td className="muted nowrap">{fmtAgo(t.created_at)}</td></tr>);
          })}</tbody></table></div> : <Empty title="No placement tests yet">Add seed inboxes first, then run a test from your pilot mailboxes.</Empty>}
      </div>
      <NewPlacement open={creating} onClose={() => setCreating(false)} onDone={(id) => { setCreating(false); list.reload(); setOpenId(id); }} />
      <PlacementDrawer id={openId} onClose={() => setOpenId(null)} />
    </div>
  );
}

function NewPlacement({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: (id: string) => void }) {
  const boxes = useQuery<any[]>(open ? '/api/v1/mailboxes/sendable' : null);
  const seeds = useQuery<any[]>(open ? '/api/pilot/seeds' : null);
  const [v, setV] = useState({ name: 'Seed placement check', fromName: '', subject: '', text: 'Hi,\n\n', physicalAddress: '', includeUnsubscribe: true, waitMinutes: 5, timeoutMinutes: 60 });
  const [mbx, setMbx] = useState<Set<string>>(new Set());
  const [sds, setSds] = useState<Set<string>>(new Set());
  const { run, busy } = useAction();
  const toggle = (set: Set<string>, setter: (s: Set<string>) => void, id: string) => { const n = new Set(set); n.has(id) ? n.delete(id) : n.add(id); setter(n); };
  const enabledSeeds = (seeds.data ?? []).filter((s) => s.enabled);
  return (
    <Modal open={open} onClose={onClose} wide title="New placement test" footer={<><button className="btn" onClick={onClose}>Cancel</button>
      <button className="btn primary" disabled={busy || !mbx.size || !sds.size || !v.subject || !v.fromName} onClick={() => run(() => api<any>('/api/pilot/placement-tests', { method: 'POST', body: { ...v, mailboxIds: [...mbx], seedIds: [...sds] } }), (r: any) => `${r.results.length} probes queued`).then((r: any) => r && onDone(r.id))}>
        <Icon.play />Send {mbx.size * sds.size || ''} probes</button></>}>
      <div className="grid g-2">
        <Field label="Test name"><input className="input" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} /></Field>
        <Field label="From name"><input className="input" value={v.fromName} onChange={(e) => setV({ ...v, fromName: e.target.value })} /></Field>
        <Field label="Subject" hint="Use the subject of the campaign you want to measure."><input className="input" value={v.subject} onChange={(e) => setV({ ...v, subject: e.target.value })} /></Field>
        <Field label="Postal address" hint="Required when mirroring campaign mail."><input className="input" value={v.physicalAddress} onChange={(e) => setV({ ...v, physicalAddress: e.target.value })} /></Field>
      </div>
      <Field label="Body (plain text)" hint="Use real campaign content for a meaningful result."><textarea className="textarea" rows={5} value={v.text} onChange={(e) => setV({ ...v, text: e.target.value })} style={{ fontFamily: 'var(--font)' }} /></Field>
      <div className="row wrap">
        <label className="check"><input type="checkbox" checked={v.includeUnsubscribe} onChange={(e) => setV({ ...v, includeUnsubscribe: e.target.checked })} />Mirror campaign mail (List-Unsubscribe + footer)</label>
        <span className="spacer" />
        <Field label="First check after (min)"><input className="input" type="number" style={{ width: 90 }} value={v.waitMinutes} onChange={(e) => setV({ ...v, waitMinutes: Number(e.target.value) })} /></Field>
        <Field label="Give up after (min)"><input className="input" type="number" style={{ width: 90 }} value={v.timeoutMinutes} onChange={(e) => setV({ ...v, timeoutMinutes: Number(e.target.value) })} /></Field>
      </div>
      <div className="grid g-2">
        <div><div className="section-title" style={{ marginTop: 0 }}>Pilot mailboxes ({mbx.size})</div>
          <div className="card" style={{ maxHeight: 220, overflowY: 'auto', padding: 8 }}>{boxes.data?.length ? boxes.data.map((b) => <label key={b.id} className="check" style={{ display: 'flex', padding: '4px 6px' }}><input type="checkbox" checked={mbx.has(b.id)} onChange={() => toggle(mbx, setMbx, b.id)} /><span className="mono small">{b.email}</span><span className="spacer" /><span className="muted small">{b.remaining_today} left today</span></label>) : <div className="muted small" style={{ padding: 8 }}>No active sending mailboxes.</div>}</div></div>
        <div><div className="section-title" style={{ marginTop: 0 }}>Seed inboxes ({sds.size})</div>
          <div className="card" style={{ maxHeight: 220, overflowY: 'auto', padding: 8 }}>{enabledSeeds.length ? enabledSeeds.map((s) => <label key={s.id} className="check" style={{ display: 'flex', padding: '4px 6px' }}><input type="checkbox" checked={sds.has(s.id)} onChange={() => toggle(sds, setSds, s.id)} /><span className="tag">{s.provider_label}</span><span className="mono small">{s.email}</span></label>) : <div className="muted small" style={{ padding: 8 }}>No seed inboxes. Add them in the Seed inboxes tab.</div>}</div></div>
      </div>
    </Modal>
  );
}

function PlacementDrawer({ id, onClose }: { id: string | null; onClose: () => void }) {
  const me = useMe();
  const { data: t, reload } = useQuery<any>(id ? `/api/pilot/placement-tests/${id}` : null, { poll: 5000 });
  const { run, busy } = useAction();
  const seeds = useMemo(() => [...new Map((t?.results ?? []).map((r: any) => [r.seed, r.provider_label])).entries()] as Array<[string, string]>, [t]);
  const mailboxes = useMemo(() => [...new Set((t?.results ?? []).map((r: any) => r.mailbox))] as string[], [t]);
  const cell = (m: string, s: string) => t.results.find((r: any) => r.mailbox === m && r.seed === s);
  return (
    <Drawer open={!!id} onClose={onClose} title={t?.name ?? '…'} subtitle={t && `${t.results.length} probes · created ${fmtAgo(t.created_at)} · ${t.status}`}
      actions={t && t.status === 'running' && can(me, 'operator') && <div className="row">
        <button className="btn sm" disabled={busy} onClick={() => run(() => api<any>(`/api/pilot/placement-tests/${id}/check`, { method: 'POST' }), (r: any) => `Checked: ${r.pending} still pending`).then(reload)}><Icon.refresh />Check now</button>
        <button className="btn sm danger" disabled={busy} onClick={() => run(() => api(`/api/pilot/placement-tests/${id}/cancel`, { method: 'POST' }), 'Cancelled').then(reload)}>Cancel</button></div>}>
      {t && <>
        <div className="row wrap">{Object.entries(t.bySeedLabel).map(([label, c]: any) => <span key={label} className="tag">{label}: {c.inbox} inbox · {c.spam} spam · {c.missing} missing{c.pending ? ` · ${c.pending} pending` : ''}</span>)}</div>
        <div className="legend" style={{ margin: '12px 0' }}>{Object.entries(PLACE_COLOR).map(([k, c]) => <span key={k}><i style={{ background: c }} />{k.replace('_', ' ')}</span>)}</div>
        <div className="card table-wrap"><table className="t">
          <thead><tr><th>Mailbox</th>{seeds.map(([s, l]) => <th key={s} title={s}>{l}<div className="mono" style={{ textTransform: 'none', fontWeight: 400 }}>{s.split('@')[0]}</div></th>)}</tr></thead>
          <tbody>{mailboxes.map((m) => <tr key={m}><td className="mono small">{m}</td>{seeds.map(([s]) => {
            const r = cell(m, s);
            return <td key={s} title={r?.note ?? r?.folder ?? ''}>
              <span className="pill" style={{ background: 'var(--surface-3)', color: PLACE_COLOR[r?.placement ?? 'pending'] }}>{(r?.placement ?? 'pending').replace('_', ' ')}</span>
              {r?.auth_dmarc && <div className="small muted" style={{ marginTop: 4 }}>SPF {r.auth_spf ?? '?'} · DKIM {r.auth_dkim ?? '?'} · DMARC {r.auth_dmarc}</div>}
            </td>;
          })}</tr>)}</tbody></table></div>
        <div className="muted small" style={{ marginTop: 10 }}>Authentication verdicts are read from the receiving provider's Authentication-Results header on the delivered probe.</div>
      </>}
    </Drawer>
  );
}

function Seeds() {
  const me = useMe();
  const list = useQuery<any[]>('/api/pilot/seeds');
  const [adding, setAdding] = useState(false);
  const blank = { email: '', providerLabel: 'gmail', imapHost: 'imap.gmail.com', imapPort: 993, imapUsername: '', password: '', spamFolders: '' };
  const [v, setV] = useState(blank);
  const [checks, setChecks] = useState<Record<string, any>>({});
  const { run, busy } = useAction();
  const preset = (label: string) => ({ gmail: 'imap.gmail.com', outlook: 'outlook.office365.com', yahoo: 'imap.mail.yahoo.com', other: '' } as Record<string, string>)[label];
  return (
    <div className="stack" style={{ gap: 16 }}>
      <div className="row" data-stagger>
        <Notice tone="plain">Seed inboxes are mailboxes we own at the big receiving providers. Use app passwords where the provider requires them. They are read over IMAP only (BODY.PEEK); nothing is moved, deleted or marked as read. Credentials are encrypted and write-only.</Notice>
        {can(me, 'admin') && <button className="btn primary" style={{ flex: 'none' }} onClick={() => setAdding(true)}><Icon.plus />Add seed inbox</button>}
      </div>
      <div className="card" data-stagger>
        {list.data?.length ? <div className="table-wrap"><table className="t"><thead><tr><th>Seed</th><th>Provider</th><th>IMAP</th><th>Spam folders</th><th>Last check</th><th /></tr></thead>
          <tbody>{list.data.map((s) => (
            <tr key={s.id}><td className="mono">{s.email}{!s.enabled && <> <Pill value="disabled" /></>}</td><td><span className="tag">{s.provider_label}</span></td><td className="mono small">{s.imap_host}:{s.imap_port}</td>
              <td className="small">{checks[s.id]?.ok ? checks[s.id].spamFolders.join(', ') || <span style={{ color: 'var(--warn)' }}>none detected</span> : s.spam_folders.join(', ') || <span className="muted">auto (\Junk)</span>}</td>
              <td className="small">{s.last_error ? <span style={{ color: 'var(--bad)' }}>{s.last_error}</span> : <span className="muted">{fmtAgo(s.last_checked_at)}</span>}</td>
              <td className="nowrap">{can(me, 'operator') && <button className="btn sm" disabled={busy} onClick={() => run(() => api<any>(`/api/pilot/seeds/${s.id}/check`, { method: 'POST' }), (r: any) => r.ok ? `Connected · spam folders: ${r.spamFolders.join(', ') || 'none'}` : `Failed: ${r.error}`).then((r) => { if (r) setChecks((c) => ({ ...c, [s.id]: r })); list.reload(); })}><Icon.zap />Test</button>}
                {can(me, 'admin') && <button className="btn sm ghost" onClick={() => run(() => api(`/api/pilot/seeds/${s.id}`, { method: 'PATCH', body: { enabled: !s.enabled } }), s.enabled ? 'Disabled' : 'Enabled').then(list.reload)}>{s.enabled ? 'Disable' : 'Enable'}</button>}</td></tr>
          ))}</tbody></table></div> : <Empty title="No seed inboxes yet">Add at least one each at Gmail, Outlook and Yahoo to measure placement at the providers that matter (the audit's mix: 51% Microsoft, 22% Google).</Empty>}
      </div>
      <Modal open={adding} onClose={() => setAdding(false)} title="Add seed inbox" footer={<><button className="btn" onClick={() => setAdding(false)}>Cancel</button>
        <button className="btn primary" disabled={busy || !v.email || !v.password || !v.imapHost} onClick={() => run(() => api('/api/pilot/seeds', { method: 'POST', body: { ...v, imapUsername: v.imapUsername || null, spamFolders: v.spamFolders.split(',').map((x) => x.trim()).filter(Boolean) } }), 'Seed inbox added').then((r) => { if (r) { setV(blank); setAdding(false); list.reload(); } })}>Add</button></>}>
        <div className="grid g-2">
          <Field label="Email"><input className="input" value={v.email} onChange={(e) => setV({ ...v, email: e.target.value })} /></Field>
          <Field label="Provider"><select className="select" value={v.providerLabel} onChange={(e) => setV({ ...v, providerLabel: e.target.value, imapHost: preset(e.target.value) || v.imapHost })}>{['gmail', 'outlook', 'yahoo', 'other'].map((x) => <option key={x}>{x}</option>)}</select></Field>
          <Field label="IMAP host"><input className="input" value={v.imapHost} onChange={(e) => setV({ ...v, imapHost: e.target.value })} /></Field>
          <Field label="IMAP port"><input className="input" type="number" value={v.imapPort} onChange={(e) => setV({ ...v, imapPort: Number(e.target.value) })} /></Field>
          <Field label="Username" hint="Defaults to the email"><input className="input" value={v.imapUsername} onChange={(e) => setV({ ...v, imapUsername: e.target.value })} /></Field>
          <Field label="Password / app password" hint="Encrypted; never shown again"><input className="input" type="password" autoComplete="new-password" value={v.password} onChange={(e) => setV({ ...v, password: e.target.value })} /></Field>
        </div>
        <Field label="Extra spam folder names (optional)" hint="Comma separated. The \Junk special-use folder and common names like [Gmail]/Spam, Junk and Bulk are detected automatically."><input className="input" value={v.spamFolders} onChange={(e) => setV({ ...v, spamFolders: e.target.value })} /></Field>
      </Modal>
    </div>
  );
}
