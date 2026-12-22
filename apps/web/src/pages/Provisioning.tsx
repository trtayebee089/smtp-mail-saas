import { useMemo, useRef, useState } from 'react';
import { api, type Paged } from '../api';
import { GrowBar, usePageEnter, CountUp } from '../anim';
import { Link, useSearchParams } from 'react-router-dom';
import { can, isMailboxMode, useMe } from '../App';
import { BulkAllocationCard } from './scaleCards';
import { ADDRESS_FORMATS, LOCAL_PART_RE, formatLocalPart, rowsFromText, tidyCustomAddress, type MailboxRow } from '../addressFormat';
import { Drawer, Empty, Field, fmtAgo, Icon, Notice, Pill, useAction, useQuery, PageHero } from '../ui';

/** One-click role addresses (transparent, not invented personas). */
const ROLE_ADDRESSES = ['hello', 'info', 'contact', 'sales', 'support'];

let rowSeq = 0;
const newRow = (custom: string | null = null): MailboxRow => ({ id: ++rowSeq, first: '', last: '', custom });
const isBlank = (r: MailboxRow) => !r.first.trim() && !r.last.trim() && !r.custom;

export default function Provisioning() {
  const me = useMe();
  const simple = isMailboxMode(me);
  const ref = useRef<HTMLDivElement>(null);
  const batches = useQuery<any[]>('/api/provisioning/batches', { poll: 2500 });
  const domains = useQuery<Paged<any>>('/api/domains?pageSize=200&sort=name&dir=asc');
  const sys = useQuery<any>('/api/system');
  const [openBatch, setOpenBatch] = useState<string | null>(null);
  const [params] = useSearchParams();
  const [domainId, setDomainId] = useState(params.get('domain') ?? ''); // preselected from "Next: create mailboxes"
  const [rows, setRows] = useState<MailboxRow[]>(() => [newRow()]);
  const [format, setFormat] = useState('first.last');
  const [dailyLimit, setDailyLimit] = useState('');
  const { run, busy } = useAction();
  const [lastResult, setLastResult] = useState<any>(null);
  usePageEnter(ref);

  const domain = domains.data?.items.find((d) => d.id === domainId);
  /** The address a row will get: the user's own text if they typed one, otherwise built from the name and the format. */
  const addressOf = (r: MailboxRow) => r.custom ?? formatLocalPart(r.first, r.last, format);
  const { specs, rowError } = useMemo(() => {
    const rowError: Record<number, string> = {}; const seen = new Set<string>();
    const filled = rows.filter((r) => addressOf(r));
    for (const r of filled) {
      const a = addressOf(r);
      if (!LOCAL_PART_RE.test(a)) rowError[r.id] = 'Use a-z, 0-9 and . _ + - only, starting and ending with a letter or digit';
      else if (seen.has(a)) rowError[r.id] = 'Same address as a row above';
      seen.add(a);
    }
    return { rowError, specs: filled.map((r) => ({ localPart: addressOf(r), firstName: r.first.trim() || undefined, lastName: r.last.trim() || undefined })) };
  }, [rows, format]); // eslint-disable-line react-hooks/exhaustive-deps
  const hasErrors = Object.keys(rowError).length > 0;
  const patchRow = (id: number, patch: Partial<MailboxRow>) => setRows((rs) => rs.map((r) => (r.id === id ? { ...r, ...patch } : r)));
  const addRows = (extra: MailboxRow[]) => setRows((rs) => [...rs.filter((r) => !isBlank(r)), ...extra]);
  const removeRow = (id: number) => setRows((rs) => { const left = rs.filter((r) => r.id !== id); return left.length ? left : [newRow()]; });
  /** Pasting several lines (a name list from a sheet) fills one row per line. */
  const onPaste = (e: React.ClipboardEvent) => {
    const text = e.clipboardData.getData('text');
    if (!/\r?\n/.test(text.trim())) return;
    e.preventDefault();
    addRows(rowsFromText(text, () => ++rowSeq));
  };
  const free = domain ? domain.mailbox_capacity - domain.mailbox_count : 0;
  const submit = () => run(() => api('/api/provisioning/batches', { method: 'POST', body: { domainId, mailboxes: specs, dailyLimit: dailyLimit ? Number(dailyLimit) : undefined } }),
    (r: any) => `${r.queued} mailbox(es) queued${r.rejected.length ? `, ${r.rejected.length} rejected` : ''}`).then((r) => { if (r) { setLastResult(r); setRows([newRow()]); batches.reload(); domains.reload(); } });

  return (
    <div className="page stack" ref={ref} style={{ gap: 18 }}>
      <PageHero icon={<Icon.rocket size={20} />} title="New mailboxes in three steps" text="Pick a domain, enter the names and press Create. Each mailbox is created, tested and marked Active automatically." />
      <div className="grid g-3">
        {can(me, 'operator') && <div className="card" data-stagger style={{ gridColumn: 'span 2' }}>
          <div className="card-h"><Icon.rocket /><h3>{simple ? 'Create mailboxes on a domain' : 'New provisioning batch'}</h3></div>
          <div className="card-b stack">
            <div className="grid g-2">
              <Field label="Domain" hint={domain ? `${domain.mailbox_count}/${domain.mailbox_capacity} used · provider ${domain.provider_name ?? 'unassigned'} · DNS ${domain.status}` : 'Mailboxes are created through the domain\'s provider adapter.'}>
                <select className="select" value={domainId} onChange={(e) => setDomainId(e.target.value)}>
                  <option value="">Select domain…</option>
                  {domains.data?.items.map((d) => <option key={d.id} value={d.id} disabled={!d.provider_id}>{d.name} ({d.mailbox_count}/{d.mailbox_capacity}){!d.provider_id ? ': no provider' : ''}</option>)}
                </select>
              </Field>
              <div className="grid g-2">
                <Field label="Address format" hint="How a name becomes the address"><select className="select" value={format} onChange={(e) => setFormat(e.target.value)}>
                  {ADDRESS_FORMATS.map((f) => <option key={f.value} value={f.value}>{f.value} ({f.example})</option>)}</select></Field>
                <Field label="Daily limit" hint="Provider default if blank"><input className="input" type="number" min={0} value={dailyLimit} onChange={(e) => setDailyLimit(e.target.value)} /></Field>
              </div>
            </div>
            <div className="stack" style={{ gap: 8 }}>
              <div className="mbx-row small" style={{ color: 'var(--text-2)', fontWeight: 550 }}><span>First name</span><span>Last name</span><span>Email address</span><span /></div>
              {rows.map((r, i) => (
                <div key={r.id}>
                  <div className="mbx-row">
                    <input className="input" placeholder="Anna" aria-label={`First name, row ${i + 1}`} value={r.first} onChange={(e) => patchRow(r.id, { first: e.target.value })} onPaste={onPaste} />
                    <input className="input" placeholder="Lee" aria-label={`Last name, row ${i + 1}`} value={r.last} onChange={(e) => patchRow(r.id, { last: e.target.value })} onPaste={onPaste} />
                    <div className="row" style={{ gap: 6, minWidth: 0 }}>
                      <input className="input mono" style={{ minWidth: 0, flex: 1, borderColor: rowError[r.id] ? 'var(--bad)' : undefined }} placeholder="anna.lee" aria-label={`Email address, row ${i + 1}`}
                        value={addressOf(r)} onChange={(e) => patchRow(r.id, { custom: tidyCustomAddress(e.target.value) || null })} onPaste={onPaste} />
                      <span className="muted mono small nowrap">@{domain?.name ?? 'domain'}</span>
                    </div>
                    <button type="button" className="btn sm ghost" title="Remove this row" aria-label={`Remove row ${i + 1}`} onClick={() => removeRow(r.id)}><Icon.x /></button>
                  </div>
                  {rowError[r.id] ? <div className="small" style={{ color: 'var(--bad)', marginTop: 4 }}>{rowError[r.id]}</div>
                    : r.custom && (r.first || r.last) ? <div className="small muted" style={{ marginTop: 4 }}>Your own address. <a href="#" onClick={(e) => { e.preventDefault(); patchRow(r.id, { custom: null }); }}>Use the format instead</a></div> : null}
                </div>
              ))}
              <div className="small muted">The address fills in from the name and the format above. Type in the address box to write it your own way. Real, identifiable sender names only. Pasting a list of names adds one row per line.</div>
            </div>
            <div className="row wrap small">
              <button type="button" className="btn sm" onClick={() => setRows((rs) => [...rs, newRow()])}><Icon.plus />Add another</button>
              <span className="muted" style={{ marginLeft: 8 }}>Quick add:</span>
              {ROLE_ADDRESSES.map((r) => <button key={r} type="button" className="btn sm ghost" onClick={() => addRows([newRow(r)])}>+ {r}</button>)}
            </div>
            {specs.length > 0 && domain && (
              <div className="row wrap small">
                <span className="muted">Preview:</span>
                {specs.slice(0, 8).map((s, i) => <span key={i} className="tag mono">{s.localPart}@{domain.name}</span>)}
                {specs.length > 8 && <span className="muted">+{specs.length - 8} more</span>}
              </div>
            )}
            {domain && specs.length > free && <Notice tone="bad">This batch needs {specs.length} slots but the domain has {free} free. Raise its capacity or split the batch.</Notice>}
            <div className="row">
              <span className="muted small">Queue: concurrency {sys.data?.provisioning.concurrency ?? '…'} · max {sys.data?.provisioning.ratePerMinute ?? '…'}/min · {sys.data?.provisioning.maxAttempts ?? '…'} attempts with backoff</span>
              <span className="spacer" />
              <button className="btn primary" disabled={busy || !domainId || !specs.length || hasErrors || specs.length > free} onClick={submit}><Icon.rocket />{simple ? 'Create' : 'Provision'} {specs.length || ''} mailbox{specs.length === 1 ? '' : 'es'}</button>
            </div>
            {simple && lastResult?.queued > 0 && <Notice tone="info">{lastResult.queued} mailbox(es) are being created and tested; progress is shown below. When they show <b>Active</b>, go to <Link to="/mailboxes">Mailboxes</Link> to download the Instantly or Smartlead file, or send them straight to the tool.</Notice>}
            {lastResult?.rejected?.length > 0 && <Notice tone="warn"><b>Rejected:</b> {lastResult.rejected.map((r: any) => `${r.value} (${r.reason})`).join('; ')}</Notice>}
          </div>
        </div>}
        <div className="card" data-stagger>
          <div className="card-h"><Icon.shield /><h3>How a mailbox becomes Active</h3></div>
          <div className="card-b">
            {simple ? <ol className="small" style={{ margin: 0, paddingLeft: 18, lineHeight: 1.9 }}>
              <li>The panel checks the domain has room and the address is valid</li><li>It creates the mailbox at the mail provider</li>
              <li>It saves the password, encrypted</li><li>It logs in once to prove the mailbox works</li><li>It checks the domain's DNS records</li><li>If everything passes, the mailbox is <b>Active</b></li>
            </ol> : <ol className="small" style={{ margin: 0, paddingLeft: 18, lineHeight: 1.9 }}>
              <li>Validate domain, capacity and address</li><li>Create (or adopt) at provider, idempotently</li><li>Store credential encrypted</li>
              <li>Validate SMTP host, port and encryption</li><li>Connect → TLS → AUTH test</li><li>Required DNS checks ({sys.data?.requiredDnsChecks?.join(', ').toUpperCase() ?? '…'})</li><li>Mark <b>Active</b> only if all pass</li>
            </ol>}
            <Notice tone="plain">If the provider cannot create mailboxes (manual, or creation disabled), the batch is refused with the reason. Nothing is ever simulated.</Notice>
          </div>
        </div>
      </div>

      <BulkAllocationCard onApplied={() => { batches.reload(); domains.reload(); }} />

      <div className="card" data-stagger>
        <div className="card-h"><h3>Batches</h3><span className="spacer" /><span className="muted small">Live progress · refreshes every 2.5s</span></div>
        {batches.data?.length ? (
          <div className="table-wrap"><table className="t">
            <thead><tr><th>Batch</th><th>Mode</th><th style={{ width: '32%' }}>Progress</th><th>Succeeded</th><th>Failed</th><th>In flight</th><th>Created</th></tr></thead>
            <tbody>{batches.data.map((b) => {
              const done = b.succeeded + b.failed + b.cancelled; const inflight = b.queued + b.running + b.waiting;
              return (
                <tr key={b.id} className="clickable" onClick={() => setOpenBatch(b.id)}>
                  <td><div style={{ fontWeight: 600 }}>{b.label}</div><div className="muted small">{b.created_by_email ?? 'system'}</div></td>
                  <td><span className="tag">{b.mode}</span></td>
                  <td><div className="bar" style={{ height: 10 }}><GrowBar pct={b.total ? (b.succeeded / b.total) * 100 : 0} className="ok" /><GrowBar pct={b.total ? (b.failed / b.total) * 100 : 0} className="bad" /><GrowBar pct={b.total ? (b.waiting / b.total) * 100 : 0} className="warn" /></div>
                    <div className="muted small" style={{ marginTop: 4 }}>{done} / {b.total} done {inflight > 0 && <Pill value="running" label={`${b.running} running · ${b.queued} queued${b.waiting ? ` · ${b.waiting} waiting on provider` : ''}`} />}</div></td>
                  <td style={{ color: 'var(--ok)', fontWeight: 600 }}><CountUp value={b.succeeded} /></td>
                  <td style={{ color: b.failed ? 'var(--bad)' : undefined, fontWeight: 600 }}><CountUp value={b.failed} /></td>
                  <td><CountUp value={inflight} /></td>
                  <td className="muted nowrap">{fmtAgo(b.created_at)}</td>
                </tr>
              );
            })}</tbody></table></div>
        ) : <Empty title="No batches yet">Create a batch above, or import or sync existing mailboxes and verify them.</Empty>}
      </div>
      <BatchDrawer id={openBatch} onClose={() => setOpenBatch(null)} />
    </div>
  );
}

function BatchDrawer({ id, onClose }: { id: string | null; onClose: () => void }) {
  const me = useMe();
  const { data: b, reload } = useQuery<any>(id ? `/api/provisioning/batches/${id}` : null, { poll: 2500 });
  const { run, busy } = useAction();
  const [filter, setFilter] = useState('');
  const jobs = (b?.jobs ?? []).filter((j: any) => !filter || j.status === filter);
  const failed = (b?.jobs ?? []).filter((j: any) => j.status === 'failed');
  return (
    <Drawer open={!!id} onClose={onClose} title={b?.label ?? '…'} subtitle={b && `${b.mode} · ${b.total} jobs · ${b.succeeded} succeeded · ${b.failed} failed · ${b.in_flight} in flight`}
      actions={b && can(me, 'operator') && failed.length > 0 && <button className="btn sm" disabled={busy} onClick={async () => { for (const j of failed) await run(() => api(`/api/provisioning/jobs/${j.id}/retry`, { method: 'POST' })); reload(); }}><Icon.refresh />Retry {failed.length} failed</button>}>
      {b && <>
        <div className="row" style={{ marginBottom: 12 }}>
          {['', 'queued', 'running', 'waiting_provider', 'succeeded', 'failed', 'cancelled'].map((s) => <button key={s} className={`btn sm ${filter === s ? 'primary' : 'ghost'}`} onClick={() => setFilter(s)}>{s ? s.replace('_', ' ') : 'all'}</button>)}
        </div>
        <div className="table-wrap card"><table className="t"><thead><tr><th>Mailbox</th><th>Status</th><th>Step</th><th>Tries</th><th></th></tr></thead>
          <tbody>{jobs.map((j: any) => (
            <tr key={j.id}><td className="mono">{j.email}{j.last_error && <div className="small" style={{ color: 'var(--bad)', fontFamily: 'var(--font)' }}>{j.last_error}</div>}</td>
              <td><Pill value={j.status} /></td><td className="small">{j.step}</td><td>{j.attempts}</td>
              <td className="nowrap">{can(me, 'operator') && j.status === 'failed' && <button className="btn sm" onClick={() => run(() => api(`/api/provisioning/jobs/${j.id}/retry`, { method: 'POST' }), 'Retry queued').then(reload)}>Retry</button>}
                {can(me, 'operator') && ['queued', 'waiting_provider'].includes(j.status) && <button className="btn sm ghost" onClick={() => run(() => api(`/api/provisioning/jobs/${j.id}/cancel`, { method: 'POST' }), 'Cancelled').then(reload)}>Cancel</button>}</td></tr>
          ))}</tbody></table>
          {!jobs.length && <Empty title="No jobs with this status" />}
        </div>
      </>}
    </Drawer>
  );
}
