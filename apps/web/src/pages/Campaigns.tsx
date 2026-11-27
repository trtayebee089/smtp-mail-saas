import { useMemo, useRef, useState } from 'react';
import { api, qs, type Paged } from '../api';
import { CountUp, GrowBar, usePageEnter, useRowsIn } from '../anim';
import { can, useMe } from '../App';
import { CsvInput, Drawer, Empty, Field, fmtAgo, fmtDate, Icon, Modal, Notice, Pager, Pill, useAction, useQuery } from '../ui';

type Rcpt = { email: string; name?: string; vars?: Record<string, string> };

/** Accepts "email" per line, "Name <email>", or a CSV with a header row (email, name, any other column → {{variable}}). */
function parseRecipients(text: string): Rcpt[] {
  const lines = text.split(/\r?\n/).map((l) => l.trim()).filter(Boolean);
  if (!lines.length) return [];
  const split = (l: string) => (l.match(/("([^"]|"")*"|[^,]*)(,|$)/g) ?? []).map((c) => c.replace(/,$/, '').replace(/^"|"$/g, '').replace(/""/g, '"').trim()).slice(0, -1);
  const header = split(lines[0]).map((h) => h.toLowerCase().replace(/\s+/g, '_'));
  if (header.includes('email')) {
    return lines.slice(1).map((l) => {
      const cols = split(l);
      const rec: Record<string, string> = Object.fromEntries(header.map((h, i) => [h, cols[i] ?? '']));
      const { email, name, ...vars } = rec;
      return { email, name: name || undefined, vars };
    });
  }
  return lines.map((l) => {
    const m = /^(.*)<([^>]+)>$/.exec(l);
    if (m) return { email: m[2].trim(), name: m[1].replace(/"/g, '').trim() || undefined };
    const [email, name] = l.split(/[,;\t]/).map((s) => s.trim());
    return { email, name: name || undefined };
  });
}

export default function Campaigns() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const list = useQuery<any[]>('/api/v1/campaigns', { poll: 3000 });
  const reports = useQuery<any[]>('/api/v1/inbound/reports', { poll: 15000 });
  const [creating, setCreating] = useState(false);
  const [openId, setOpenId] = useState<string | null>(null);
  const [pasting, setPasting] = useState(false);
  usePageEnter(ref, [!!list.data]);

  return (
    <div className="page stack" ref={ref} style={{ gap: 18 }}>
      <div className="row" data-stagger>
        <Notice tone="plain">Permission-based campaigns only. Every message carries one-click unsubscribe and your postal address. Suppression is checked before each send, and daily limits per mailbox and domain are enforced. When a mailbox hits its limit, its messages wait; they are never moved to another mailbox.</Notice>
        {can(me, 'operator') && <button className="btn primary" style={{ flex: 'none' }} onClick={() => setCreating(true)}><Icon.plus />New campaign</button>}
      </div>

      <div className="card" data-stagger>
        <div className="card-h"><Icon.mail /><h3>Campaigns</h3><span className="spacer" /><span className="muted small">Live · refreshes every 3s</span></div>
        {list.data?.length ? (
          <div className="table-wrap"><table className="t">
            <thead><tr><th>Campaign</th><th>Status</th><th style={{ width: '30%' }}>Progress</th><th>Accepted</th><th>Pending</th><th>Failed</th><th>Suppressed</th><th>Created</th></tr></thead>
            <tbody>{list.data.map((c) => {
              const t = c.total_recipients || 1;
              return (
                <tr key={c.id} className="clickable" onClick={() => setOpenId(c.id)}>
                  <td><div style={{ fontWeight: 600 }}>{c.name}</div><div className="muted small">{c.created_by_label}</div></td>
                  <td><Pill value={c.status === 'sending' ? 'running' : c.status === 'completed' ? 'complete' : c.status} label={c.status} />{c.paused_reason && <div className="small" style={{ color: 'var(--warn)', maxWidth: 260 }}>{c.paused_reason}</div>}</td>
                  <td><div className="bar" style={{ height: 10 }}><GrowBar pct={(c.accepted / t) * 100} className="ok" /><GrowBar pct={(c.failed / t) * 100} className="bad" /><GrowBar pct={(c.suppressed / t) * 100} className="neutral" /></div>
                    <div className="muted small" style={{ marginTop: 4 }}>{c.accepted + c.failed + c.suppressed} / {c.total_recipients} processed</div></td>
                  <td style={{ color: 'var(--ok)', fontWeight: 600 }}><CountUp value={c.accepted} /></td>
                  <td><CountUp value={c.pending} /></td>
                  <td style={{ color: c.failed ? 'var(--bad)' : undefined }}><CountUp value={c.failed} /></td>
                  <td><CountUp value={c.suppressed} /></td>
                  <td className="muted nowrap">{fmtAgo(c.created_at)}</td>
                </tr>
              );
            })}</tbody></table></div>
        ) : <Empty title="No campaigns yet">Create one here, or submit one from your campaign tool via <span className="mono">POST /api/v1/campaigns</span>.</Empty>}
      </div>

      <div className="card" data-stagger>
        <div className="card-h"><Icon.alert /><h3>Bounce &amp; complaint reports</h3><span className="spacer" />
          {can(me, 'operator') && <button className="btn sm" onClick={() => setPasting(true)}><Icon.upload />Ingest raw report</button>}</div>
        {reports.data?.length ? (
          <div className="table-wrap"><table className="t"><thead><tr><th>When</th><th>Kind</th><th>Source</th><th>Mailbox</th><th>Applied</th></tr></thead>
            <tbody>{reports.data.map((r) => (
              <tr key={r.id}><td className="muted nowrap">{fmtAgo(r.created_at)}</td><td><span className="tag">{r.kind}</span></td><td>{r.source}</td><td className="mono small">{r.mailbox ?? '—'}</td>
                <td className="small">{r.applied?.length ? r.applied.join('; ') : <span className="muted">nothing to apply</span>}</td></tr>
            ))}</tbody></table></div>
        ) : <Empty title="No reports ingested yet">Async bounces (DSN) and complaints (ARF) appear here, from IMAP polling (BOUNCE_POLLING_ENABLED) or the inbound API.</Empty>}
      </div>

      <NewCampaign open={creating} onClose={() => setCreating(false)} onDone={(id) => { setCreating(false); list.reload(); setOpenId(id); }} />
      <CampaignDrawer id={openId} onClose={() => setOpenId(null)} onChanged={list.reload} />
      <IngestReport open={pasting} onClose={() => setPasting(false)} onDone={reports.reload} />
    </div>
  );
}

function NewCampaign({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: (id: string) => void }) {
  const boxes = useQuery<any[]>(open ? '/api/v1/mailboxes/sendable' : null);
  const blank = { name: '', fromName: '', replyTo: '', subject: '', text: 'Hi {{first_name}},\n\n', physicalAddress: '', consentBasis: '', consentConfirmed: false };
  const [v, setV] = useState(blank);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [rcptText, setRcptText] = useState('');
  const [validation, setValidation] = useState<any>(null);
  const { run, busy } = useAction();
  const recipients = useMemo(() => parseRecipients(rcptText), [rcptText]);
  const capacity = (boxes.data ?? []).filter((b) => selected.has(b.id)).reduce((s, b) => s + Number(b.remaining_today), 0);
  const validate = () => run(() => api('/api/v1/recipients/validate', { method: 'POST', body: { recipients } })).then((r) => r && setValidation(r));
  const submit = (start: boolean) => run(() => api<any>('/api/v1/campaigns', { method: 'POST', body: {
    ...v, replyTo: v.replyTo || null, consentConfirmed: v.consentConfirmed || undefined, mailboxIds: [...selected], recipients, start } }),
    (r: any) => `Campaign created: ${r.validation.summary.sendable} recipients${start ? ', sending started' : ' (draft)'}`).then((r: any) => { if (r) { setV(blank); setRcptText(''); setSelected(new Set()); setValidation(null); onDone(r.campaign.id); } });
  const ready = v.name && v.fromName && v.subject && v.text && v.physicalAddress.length >= 10 && v.consentBasis.length >= 10 && v.consentConfirmed && selected.size && recipients.length;
  return (
    <Modal open={open} onClose={onClose} wide title="New campaign" footer={<>
      <button className="btn" onClick={onClose}>Cancel</button>
      <button className="btn" disabled={busy || !ready} onClick={() => submit(false)}>Save as draft</button>
      <button className="btn primary" disabled={busy || !ready} onClick={() => submit(true)}><Icon.play />Create &amp; start</button></>}>
      <div className="grid g-2">
        <Field label="Campaign name"><input className="input" value={v.name} onChange={(e) => setV({ ...v, name: e.target.value })} /></Field>
        <Field label="From name" hint="Shown as the sender; the address is the mailbox itself."><input className="input" value={v.fromName} onChange={(e) => setV({ ...v, fromName: e.target.value })} /></Field>
        <Field label="Subject" hint="Variables: {{first_name}}, {{name}}, {{email}}, or any CSV column"><input className="input" value={v.subject} onChange={(e) => setV({ ...v, subject: e.target.value })} /></Field>
        <Field label="Reply-To (optional)"><input className="input" type="email" value={v.replyTo} onChange={(e) => setV({ ...v, replyTo: e.target.value })} /></Field>
      </div>
      <Field label="Plain-text body" hint="Plain text is recommended. The unsubscribe link and your postal address are added automatically.">
        <textarea className="textarea" rows={7} value={v.text} onChange={(e) => setV({ ...v, text: e.target.value })} style={{ fontFamily: 'var(--font)', fontSize: 13.5 }} />
      </Field>
      <div className="grid g-2">
        <Field label="Postal address (sender identification)"><input className="input" value={v.physicalAddress} onChange={(e) => setV({ ...v, physicalAddress: e.target.value })} placeholder="Street, city, postcode, country" /></Field>
        <Field label="Consent basis" hint="How did these recipients agree to receive this?"><input className="input" value={v.consentBasis} onChange={(e) => setV({ ...v, consentBasis: e.target.value })} placeholder="Opted in via … on …" /></Field>
      </div>

      <div className="section-title" style={{ margin: '4px 0 0' }}>Authorised sending mailboxes</div>
      {boxes.data?.length ? (
        <div className="card table-wrap" style={{ maxHeight: 200, overflowY: 'auto' }}><table className="t"><thead><tr><th className="w-check"><input type="checkbox" checked={boxes.data.length > 0 && boxes.data.every((b) => selected.has(b.id))} onChange={(e) => setSelected(e.target.checked ? new Set(boxes.data!.map((b) => b.id)) : new Set())} /></th><th>Mailbox</th><th>Sent today</th><th>Remaining today</th></tr></thead>
          <tbody>{boxes.data.map((b) => (
            <tr key={b.id} className="clickable" onClick={() => setSelected((s) => { const n = new Set(s); n.has(b.id) ? n.delete(b.id) : n.add(b.id); return n; })}>
              <td><input type="checkbox" readOnly checked={selected.has(b.id)} /></td><td className="mono">{b.email}</td><td>{b.mailbox_sent_today} / {b.daily_limit}</td><td>{b.remaining_today}</td></tr>
          ))}</tbody></table></div>
      ) : <Notice tone="warn">No mailboxes are active for sending. Provision or verify mailboxes first; only Active mailboxes with SMTP auth OK can send.</Notice>}

      <div className="section-title" style={{ margin: '4px 0 0' }}>Recipients</div>
      <CsvInput value={rcptText} onChange={(t) => { setRcptText(t); setValidation(null); }} placeholder={'email,name,first_name\nana@example.com,Ana Lee,Ana\n\n…or one address per line'} />
      <div className="row wrap">
        <span className="muted small">{recipients.length} parsed · today's capacity on selected mailboxes: {capacity}{recipients.length > capacity && selected.size ? ' (the rest wait for the next days)' : ''}</span>
        <span className="spacer" />
        <button className="btn sm" disabled={busy || !recipients.length} onClick={validate}><Icon.shield />Validate &amp; check suppressions</button>
      </div>
      {validation && <div className="row wrap"><span className="pill ok">{validation.summary.sendable} sendable</span><span className="pill bad">{validation.summary.invalid} invalid</span><span className="pill warn">{validation.summary.duplicates} duplicates</span><span className="pill">{validation.summary.suppressed} suppressed</span></div>}
      <label className="check"><input type="checkbox" checked={v.consentConfirmed} onChange={(e) => setV({ ...v, consentConfirmed: e.target.checked })} />I confirm every recipient has consented to receive this email, and that this campaign follows applicable law and provider terms.</label>
    </Modal>
  );
}

function CampaignDrawer({ id, onClose, onChanged }: { id: string | null; onClose: () => void; onChanged: () => void }) {
  const me = useMe();
  const { data: c, reload } = useQuery<any>(id ? `/api/v1/campaigns/${id}` : null, { poll: 3000 });
  const [f, setF] = useState({ page: 1, status: '' });
  const msgs = useQuery<Paged<any>>(id ? `/api/v1/campaigns/${id}/messages${qs({ ...f, pageSize: 50 })}` : null, { poll: 5000 });
  const body = useRef<HTMLTableSectionElement>(null);
  useRowsIn(body, f.page + f.status);
  const { run, busy } = useAction();
  const act = (a: string) => run(() => api(`/api/v1/campaigns/${id}/${a}`, { method: 'POST', body: {} }), `Campaign ${a === 'start' ? 'started' : a + 'd'}`).then(() => { reload(); onChanged(); });
  const k = c?.counts ?? {};
  return (
    <Drawer open={!!id} onClose={onClose} title={c?.name ?? '…'} subtitle={c && <span className="row"><Pill value={c.status === 'sending' ? 'running' : c.status === 'completed' ? 'complete' : c.status} label={c.status} /><span>{c.total_recipients} recipients · from {c.from_name}</span></span>}
      actions={c && can(me, 'operator') && <div className="row">
        {c.status === 'draft' && <button className="btn sm primary" disabled={busy} onClick={() => act('start')}><Icon.play />Start</button>}
        {['queued', 'sending'].includes(c.status) && <button className="btn sm" disabled={busy} onClick={() => act('pause')}><Icon.pause />Pause</button>}
        {c.status === 'paused' && <button className="btn sm primary" disabled={busy} onClick={() => act('resume')}><Icon.play />Resume</button>}
        {!['completed', 'cancelled'].includes(c.status) && <button className="btn sm danger" disabled={busy} onClick={() => confirm('Cancel this campaign? Messages not yet sent will be cancelled.') && act('cancel')}>Cancel</button>}
      </div>}>
      {c && <>
        {c.paused_reason && <Notice tone="warn"><b>Paused:</b> {c.paused_reason}</Notice>}
        <div className="grid g-4" style={{ marginTop: 12 }}>
          {[['Accepted', k.accepted, 'ok'], ['Waiting', (k.queued ?? 0) + (k.deferred ?? 0) + (k.sending ?? 0), ''], ['Bounced / rejected / failed', (k.bounced ?? 0) + (k.rejected ?? 0) + (k.failed ?? 0), 'bad'], ['Suppressed', k.suppressed ?? 0, '']].map(([l, n, tone]) => (
            <div key={l as string} className={`card kpi ${tone}`}><div className="kpi-label">{l}</div><div className="kpi-value" style={{ fontSize: 22 }}><CountUp value={(n as number) ?? 0} /></div></div>
          ))}
        </div>
        <div className="row wrap small" style={{ marginTop: 10 }}>
          <span>Hard bounces {c.events.hard_bounce ?? 0} ({c.rates.hardBounce ?? 0}%)</span>·<span>Complaints {c.events.complaint ?? 0} ({c.rates.complaint ?? 0}%)</span>·<span>Unsubscribes {c.events.unsubscribe ?? 0} ({c.rates.unsubscribe ?? 0}%)</span>·<span>Deferrals {c.events.deferred ?? 0}</span>
        </div>
        <div className="muted small" style={{ marginTop: 4 }}>{c.note}</div>

        <div className="section-title">Sending mailboxes</div>
        <div className="card table-wrap"><table className="t"><thead><tr><th>Mailbox</th><th>Status</th><th>Sent today</th><th>Accepted</th><th>Waiting</th></tr></thead>
          <tbody>{c.mailboxes.map((m: any) => <tr key={m.id}><td className="mono">{m.email}</td><td><Pill value={m.sending_status} /></td><td>{m.sent_today} / {m.daily_limit}</td><td>{m.accepted}</td><td>{m.pending}</td></tr>)}</tbody></table></div>

        <div className="section-title">Messages</div>
        <div className="row wrap" style={{ marginBottom: 10 }}>
          {['', 'queued', 'deferred', 'accepted', 'bounced', 'rejected', 'failed', 'suppressed', 'cancelled'].map((s) => <button key={s} className={`btn sm ${f.status === s ? 'primary' : 'ghost'}`} onClick={() => setF({ page: 1, status: s })}>{s || 'all'}{s && k[s] ? ` (${k[s]})` : ''}</button>)}
        </div>
        <div className="card table-wrap"><table className="t"><thead><tr><th>Recipient</th><th>Status</th><th>Mailbox</th><th>Detail</th><th>When</th></tr></thead>
          <tbody ref={body}>{msgs.data?.items.map((m) => (
            <tr key={m.id}><td className="mono small">{m.recipient}</td><td><Pill value={m.status === 'accepted' ? 'ok' : m.status === 'deferred' ? 'waiting_provider' : ['bounced', 'rejected', 'failed'].includes(m.status) ? 'failed' : m.status} label={m.status} /></td>
              <td className="mono small">{m.mailbox}</td>
              <td className="small" style={{ maxWidth: 260 }}>{m.hold_reason ?? (m.last_response ? `${m.last_smtp_code ?? ''} ${m.last_response}`.slice(0, 140) : '')}{m.status === 'deferred' && <div className="muted">next try {fmtDate(m.next_attempt_at)}</div>}</td>
              <td className="muted nowrap small">{m.sent_at ? fmtAgo(m.sent_at) : '—'}</td></tr>
          ))}</tbody></table>
          {msgs.data && <Pager page={f.page} pageSize={50} total={msgs.data.total} onPage={(p) => setF({ ...f, page: p })} />}
        </div>

        <div className="section-title">Content</div>
        <dl className="kv"><dt>Subject</dt><dd>{c.subject}</dd><dt>Reply-To</dt><dd>{c.reply_to ?? '—'}</dd><dt>Postal address</dt><dd>{c.physical_address}</dd><dt>Consent basis</dt><dd>{c.consent_basis}</dd></dl>
        <code className="code" style={{ whiteSpace: 'pre-wrap', marginTop: 10 }}>{c.text_body}</code>
      </>}
    </Drawer>
  );
}

function IngestReport({ open, onClose, onDone }: { open: boolean; onClose: () => void; onDone: () => void }) {
  const [raw, setRaw] = useState('');
  const { run, busy } = useAction();
  return (
    <Modal open={open} onClose={onClose} wide title="Ingest a raw bounce or complaint report" footer={<><button className="btn" onClick={onClose}>Close</button>
      <button className="btn primary" disabled={busy || raw.length < 20} onClick={() => run(() => api<any>('/api/v1/inbound/raw', { method: 'POST', body: { raw } }), (r: any) => r.duplicate ? 'Already ingested' : `${r.kind}: ${r.applied.join('; ') || 'nothing to apply'}`).then((r) => { if (r) { setRaw(''); onDone(); } })}>Ingest</button></>}>
      <Notice>Paste the full source of a DSN (bounce) or ARF (complaint) email, headers included. Hard bounces and complaints suppress the recipient. Ingesting the same report twice is ignored.</Notice>
      <textarea className="textarea" rows={14} value={raw} onChange={(e) => setRaw(e.target.value)} spellCheck={false} />
    </Modal>
  );
}
