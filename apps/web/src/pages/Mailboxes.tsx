import { useRef, useState } from 'react';
import { api, qs, type Paged } from '../api';
import { useRowsIn, usePageEnter, gsap } from '../anim';
import { can, useMe } from '../App';
import { SendToToolModal } from './accountCards';
import { CsvInput, Drawer, Empty, Field, fmtAgo, fmtDate, Icon, ImportResults, Modal, Notice, Pager, Pill, useAction, useQuery, PageHero } from '../ui';

const STATUSES = ['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'];

export default function Mailboxes() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const body = useRef<HTMLTableSectionElement>(null);
  const bulkRef = useRef<HTMLDivElement>(null);
  const [f, setF] = useState({ page: 1, search: '', status: '', domainId: '', providerId: '', authStatus: '', sort: 'created_at', dir: 'desc' as 'asc' | 'desc' });
  const pageSize = 50;
  const list = useQuery<Paged<any>>(`/api/mailboxes${qs({ ...f, pageSize })}`, { poll: 10000 });
  const providers = useQuery<any[]>('/api/providers');
  const domains = useQuery<Paged<any>>('/api/domains?pageSize=200&sort=name&dir=asc');
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [openId, setOpenId] = useState<string | null>(null);
  const [adding, setAdding] = useState(false);
  const [importing, setImporting] = useState(false);
  const { run, busy } = useAction();
  usePageEnter(ref);
  useRowsIn(body, list.data?.page + ':' + list.data?.total + ':' + f.sort + f.dir);

  const items = list.data?.items ?? [];
  const toggle = (id: string) => setSelected((s) => { const n = new Set(s); n.has(id) ? n.delete(id) : n.add(id); return n; });
  const bulk = (action: string, label: string) => {
    if (action === 'disable' && !confirm(`Disable ${selected.size} mailbox(es)? This only stops them in our system; nothing is deleted at the provider.`)) return;
    run(() => api('/api/mailboxes/bulk', { method: 'POST', body: { ids: [...selected], action } }),
      (r: any) => `${label}: ${r.affected ?? r.queued ?? 0} mailbox(es)`).then(() => { setSelected(new Set()); list.reload(); });
  };
  const sortBy = (k: string) => setF((x) => ({ ...x, sort: k, dir: x.sort === k && x.dir === 'desc' ? 'asc' : 'desc' }));
  const exportUrl = `/api/mailboxes/export.csv${qs({ search: f.search, status: f.status, domainId: f.domainId, providerId: f.providerId, authStatus: f.authStatus })}`;
  // Tool layouts (same as Maildoso's files): the selection if any, otherwise the provider/status filter. Passwords empty here.
  const toolCsv = (fmt: string) => `/api/mailboxes/export/${fmt}.csv${qs(selected.size ? { ids: [...selected].join(',') } : { providerId: f.providerId, status: f.status })}`;
  const [sending, setSending] = useState(false);
  const [pwExport, setPwExport] = useState<null | 'instantly' | 'smartlead'>(null);

  return (
    <div className="page stack" ref={ref}>
      <PageHero icon={<Icon.mail size={20} />} title="Your mailboxes" text="Check each mailbox, open it for its connection settings, and send the ready ones to Instantly or Smartlead as a file or in one click." />
      <div className="card" data-stagger>
        <div className="toolbar">
          <div className="row" style={{ position: 'relative' }}>
            <span style={{ position: 'absolute', left: 10, color: 'var(--muted)', display: 'flex' }}><Icon.search size={15} /></span>
            <input className="input" style={{ paddingLeft: 32, width: 240 }} placeholder="Search email" value={f.search} onChange={(e) => setF({ ...f, search: e.target.value, page: 1 })} />
          </div>
          <select className="select" value={f.status} onChange={(e) => setF({ ...f, status: e.target.value, page: 1 })}><option value="">All statuses</option>{STATUSES.map((s) => <option key={s}>{s}</option>)}</select>
          <select className="select" value={f.authStatus} onChange={(e) => setF({ ...f, authStatus: e.target.value, page: 1 })}><option value="">Any auth</option><option value="ok">Auth OK</option><option value="failed">Auth failed</option><option value="unknown">Untested</option></select>
          <select className="select" value={f.domainId} onChange={(e) => setF({ ...f, domainId: e.target.value, page: 1 })}><option value="">All domains</option>{domains.data?.items.map((d) => <option key={d.id} value={d.id}>{d.name}</option>)}</select>
          <select className="select" value={f.providerId} onChange={(e) => setF({ ...f, providerId: e.target.value, page: 1 })}><option value="">All providers</option>{providers.data?.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <span className="spacer" />
          <details className="menu">
            <summary className="btn"><Icon.download />Export</summary>
            <div className="menu-list">
              <a href={exportUrl}><b>Inventory CSV</b><span>settings and health</span></a>
              <a href={toolCsv('instantly')}><b>Instantly file</b><span>Maildoso layout, passwords left empty</span></a>
              <a href={toolCsv('smartlead')}><b>Smartlead file</b><span>Maildoso layout, passwords left empty</span></a>
              {can(me, 'owner') && <>
                <button type="button" onClick={(e) => { (e.currentTarget.closest('details') as HTMLDetailsElement).open = false; setPwExport('instantly'); }}><b>Instantly file, ready to import</b><span>with passwords · owner only</span></button>
                <button type="button" onClick={(e) => { (e.currentTarget.closest('details') as HTMLDetailsElement).open = false; setPwExport('smartlead'); }}><b>Smartlead file, ready to import</b><span>with passwords · owner only</span></button>
              </>}
            </div>
          </details>
          {can(me, 'operator') && <button className="btn" onClick={() => setSending(true)}><Icon.send />Send to tool{selected.size ? ` (${selected.size})` : ''}</button>}
          {can(me, 'operator') && <>
            <button className="btn" onClick={() => setImporting(true)}><Icon.upload />Import CSV</button>
            <button className="btn primary" onClick={() => setAdding(true)}><Icon.plus />Register mailbox</button>
          </>}
        </div>
        {selected.size > 0 && can(me, 'operator') && (
          <div className="bulkbar" ref={(el) => { if (el && el !== bulkRef.current) { (bulkRef as any).current = el; gsap.fromTo(el, { autoAlpha: 0, y: -6 }, { autoAlpha: 1, y: 0, duration: 0.25 }); } }}>
            <b>{selected.size} selected</b>
            <span className="spacer" />
            <button className="btn sm" disabled={busy} onClick={() => bulk('test', 'Queued SMTP tests')}><Icon.zap />Test SMTP</button>
            <button className="btn sm" disabled={busy} onClick={() => bulk('verify', 'Verification queued')}><Icon.shield />Full verify</button>
            <button className="btn sm" disabled={busy} onClick={() => bulk('pause', 'Paused')}><Icon.pause />Pause</button>
            <button className="btn sm" disabled={busy} onClick={() => bulk('resume', 'Resumed')}><Icon.play />Resume</button>
            {can(me, 'admin') && <button className="btn sm danger" disabled={busy} onClick={() => bulk('disable', 'Disabled')}>Disable</button>}
            <button className="btn sm ghost" onClick={() => setSelected(new Set())}>Clear</button>
          </div>
        )}
        <div className="table-wrap">
          <table className="t">
            <thead><tr>
              <th className="w-check"><input type="checkbox" checked={items.length > 0 && items.every((m) => selected.has(m.id))} onChange={(e) => setSelected(e.target.checked ? new Set(items.map((m) => m.id)) : new Set())} /></th>
              <th className="sortable" onClick={() => sortBy('email')}>Mailbox</th>
              <th className="sortable" onClick={() => sortBy('status')}>Status</th>
              <th>Auth</th><th>Sending</th><th>SMTP</th><th>Daily use</th>
              <th className="sortable" onClick={() => sortBy('last_test_at')}>Last test</th><th>Last error</th>
            </tr></thead>
            <tbody ref={body}>
              {items.map((m) => (
                <tr key={m.id} className={`clickable ${selected.has(m.id) ? 'selected' : ''}`} onClick={() => setOpenId(m.id)}>
                  <td onClick={(e) => e.stopPropagation()}><input type="checkbox" checked={selected.has(m.id)} onChange={() => toggle(m.id)} /></td>
                  <td className="nowrap"><div className="mono" style={{ fontWeight: 600 }}>{m.email}</div><div className="muted small">{m.provider_name} {m.external_id ? `· #${m.external_id}` : ''}</div></td>
                  <td><Pill value={m.status} /></td>
                  <td><Pill value={m.auth_status} /></td>
                  <td><Pill value={m.sending_status} /></td>
                  <td className="mono small nowrap">{m.smtp_host ? `${m.smtp_host}:${m.smtp_port}` : '—'} <span className="tag">{m.smtp_security ?? '?'}</span></td>
                  <td className="nowrap">{m.sent_today} / {m.daily_limit}</td>
                  <td className="muted nowrap">{fmtAgo(m.last_test_at)}</td>
                  <td className="small" style={{ maxWidth: 280, color: m.last_error ? 'var(--bad)' : undefined }}><div style={{ overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>{m.last_error ?? ''}</div></td>
                </tr>
              ))}
            </tbody>
          </table>
          {!list.loading && !items.length && <Empty title="No mailboxes match">Provision new mailboxes, import existing ones with credentials, or sync from a provider.</Empty>}
        </div>
        {list.data && <Pager page={f.page} pageSize={pageSize} total={list.data.total} onPage={(p) => setF({ ...f, page: p })} />}
      </div>
      <Notice tone="plain">Passwords are encrypted at rest (AES-256-GCM) and never shown or logged. CSV exports leave password columns empty. The one exception is the owner-only <b>ready to import</b> Instantly and Smartlead files, which need a typed confirmation and are recorded in the Activity log. To move mailboxes into those tools without any file, use <b>Send to tool</b>: the server sends the logins straight to the tool's API.</Notice>
      {sending && <SendToToolModal open onClose={() => setSending(false)} mailboxIds={[...selected]} providerId={f.providerId} providers={providers.data ?? []} />}

      <RegisterMailbox open={adding} onClose={() => setAdding(false)} providers={providers.data ?? []} onDone={() => { setAdding(false); list.reload(); }} />
      {pwExport && <PasswordExport format={pwExport} scope={selected.size ? { ids: [...selected] } : { providerId: f.providerId || undefined, status: f.status || undefined }}
        scopeLabel={selected.size ? `${selected.size} selected mailbox(es)` : f.providerId || f.status ? 'the mailboxes matching the current filters' : 'every mailbox'} onClose={() => setPwExport(null)} />}
      <ImportMailboxes open={importing} onClose={() => setImporting(false)} providers={providers.data ?? []} onDone={list.reload} />
      <MailboxDrawer id={openId} onClose={() => setOpenId(null)} onChanged={list.reload} />
    </div>
  );
}

function RegisterMailbox({ open, onClose, providers, onDone }: { open: boolean; onClose: () => void; providers: any[]; onDone: () => void }) {
  const blank = { email: '', providerId: '', smtpHost: '', smtpPort: '', smtpSecurity: '', smtpUsername: '', smtpPassword: '', imapHost: '', imapPort: '', dailyLimit: '', firstName: '', lastName: '' };
  const [v, setV] = useState(blank);
  const { run, busy } = useAction();
  const p = providers.find((x) => x.id === v.providerId);
  const submit = () => run(() => api('/api/mailboxes', { method: 'POST', body: {
    email: v.email, providerId: v.providerId, smtpPassword: v.smtpPassword, smtpHost: v.smtpHost || null, smtpPort: v.smtpPort ? Number(v.smtpPort) : null,
    smtpSecurity: v.smtpSecurity || null, smtpUsername: v.smtpUsername || null, imapHost: v.imapHost || null, imapPort: v.imapPort ? Number(v.imapPort) : null,
    dailyLimit: v.dailyLimit ? Number(v.dailyLimit) : null, firstName: v.firstName || null, lastName: v.lastName || null, verify: true,
  } }), 'Mailbox registered; verification queued').then((r) => { if (r) { setV(blank); onDone(); } });
  return (
    <Modal open={open} onClose={onClose} wide title="Register an existing mailbox" footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn primary" disabled={busy || !v.email || !v.providerId || !v.smtpPassword} onClick={submit}>Register &amp; verify</button></>}>
      <Notice>Use this for a mailbox that already exists at a provider (for example one of our Maildoso mailboxes). It is verified by SMTP connect, TLS and AUTH plus DNS before it is marked Active. To create new mailboxes, use Provisioning.</Notice>
      <div className="grid g-2">
        <Field label="Email address"><input className="input" value={v.email} onChange={(e) => setV({ ...v, email: e.target.value })} /></Field>
        <Field label="Provider"><select className="select" value={v.providerId} onChange={(e) => setV({ ...v, providerId: e.target.value })}><option value="">Select…</option>{providers.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</select></Field>
        <Field label="SMTP host" hint={p?.smtp_host ? `Default: ${p.smtp_host}` : undefined}><input className="input" value={v.smtpHost} onChange={(e) => setV({ ...v, smtpHost: e.target.value })} /></Field>
        <div className="grid g-2">
          <Field label="Port" hint={p?.smtp_port ? `Default ${p.smtp_port}` : undefined}><input className="input" type="number" value={v.smtpPort} onChange={(e) => setV({ ...v, smtpPort: e.target.value })} /></Field>
          <Field label="Encryption"><select className="select" value={v.smtpSecurity} onChange={(e) => setV({ ...v, smtpSecurity: e.target.value })}><option value="">{p?.smtp_security ? `Default (${p.smtp_security})` : 'Select…'}</option><option value="starttls">STARTTLS</option><option value="ssl">SSL/TLS</option></select></Field>
        </div>
        <Field label="SMTP username" hint="Defaults to the email address."><input className="input" value={v.smtpUsername} onChange={(e) => setV({ ...v, smtpUsername: e.target.value })} /></Field>
        <Field label="SMTP password" hint="Encrypted immediately; never displayed again."><input className="input" type="password" autoComplete="new-password" value={v.smtpPassword} onChange={(e) => setV({ ...v, smtpPassword: e.target.value })} /></Field>
        <Field label="IMAP host"><input className="input" value={v.imapHost} onChange={(e) => setV({ ...v, imapHost: e.target.value })} /></Field>
        <Field label="Daily sending limit" hint={p ? `Provider default ${p.default_daily_limit}` : undefined}><input className="input" type="number" value={v.dailyLimit} onChange={(e) => setV({ ...v, dailyLimit: e.target.value })} /></Field>
      </div>
    </Modal>
  );
}

function ImportMailboxes({ open, onClose, providers, onDone }: { open: boolean; onClose: () => void; providers: any[]; onDone: () => void }) {
  const [csv, setCsv] = useState('');
  const [providerId, setProviderId] = useState('');
  const [createMissingDomains, setCmd] = useState(true);
  const [verify, setVerify] = useState(true);
  const [res, setRes] = useState<any>(null);
  const { run, busy } = useAction();
  const close = () => { setRes(null); setCsv(''); onClose(); };
  return (
    <Modal open={open} onClose={close} wide title="Import existing mailboxes (with credentials)" footer={<><button className="btn" onClick={close}>Close</button>
      <button className="btn" disabled={busy || !csv || !providerId} onClick={() => run(() => api('/api/mailboxes/import', { method: 'POST', body: { csv, providerId, createMissingDomains, verify, dryRun: true } }),
        (r: any) => `Preview: ${r.summary.created} would be imported, ${r.summary.duplicate} duplicate, ${r.summary.invalid} invalid. Nothing was saved.`).then((r) => { if (r) setRes(r); })}><Icon.eye />Preview</button>
      <button className="btn primary" disabled={busy || !csv || !providerId} onClick={() => run(() => api('/api/mailboxes/import', { method: 'POST', body: { csv, providerId, createMissingDomains, verify } }), (r: any) => `${r.summary.created} imported${r.verifyBatch ? `, ${r.verifyBatch.queued} queued for verification` : ''}`).then((r) => { if (r) { setRes(r); setCsv(''); onDone(); } })}>Import</button></>}>
      <Notice>Columns (header names are flexible): <span className="mono">email, password, smtp_host, smtp_port, smtp_security, smtp_username, imap_host, imap_port, daily_limit, first_name, last_name, external_id</span>. Missing SMTP fields fall back to the provider defaults. Passwords are encrypted per row; the file is not stored.</Notice>
      <div className="grid g-2">
        <Field label="Provider these mailboxes belong to"><select className="select" value={providerId} onChange={(e) => setProviderId(e.target.value)}><option value="">Select…</option>{providers.map((x) => <option key={x.id} value={x.id}>{x.name}</option>)}</select></Field>
        <div className="stack" style={{ justifyContent: 'flex-end', gap: 8 }}>
          <label className="check"><input type="checkbox" checked={createMissingDomains} onChange={(e) => setCmd(e.target.checked)} />Add missing domains to the inventory</label>
          <label className="check"><input type="checkbox" checked={verify} onChange={(e) => setVerify(e.target.checked)} />Queue verification (SMTP + DNS) after import</label>
        </div>
      </div>
      <CsvInput value={csv} onChange={setCsv} placeholder={'email,password,smtp_host,smtp_port,smtp_security\nanna@example.com,•••••,smtp.provider.net,587,starttls'} />
      {res?.columns && <ColumnMap c={res.columns} dryRun={res.dryRun} />}
      {res && <ImportResults res={res} />}
    </Modal>
  );
}

function MailboxDrawer({ id, onClose, onChanged }: { id: string | null; onClose: () => void; onChanged: () => void }) {
  const me = useMe();
  const { data: m, reload } = useQuery<any>(id ? `/api/mailboxes/${id}` : null);
  const recipients = useQuery<string[]>(id ? '/api/test-recipients' : null);
  const { run, busy } = useAction();
  const [tab, setTab] = useState<'overview' | 'tests' | 'jobs' | 'edit'>('overview');
  const [pw, setPw] = useState('');
  const [rcpt, setRcpt] = useState('');
  const [edit, setEdit] = useState<any>(null);
  const after = () => { reload(); onChanged(); };
  const test = () => run(() => api(`/api/mailboxes/${id}/test`, { method: 'POST' }), (r: any) => r.auth === 'ok' ? `SMTP auth OK (${r.durationMs} ms)` : `Test failed at ${r.stageFailed}: ${r.error}`).then(after);
  return (
    <Drawer open={!!id} onClose={() => { setTab('overview'); setEdit(null); onClose(); }} title={<span className="mono">{m?.email ?? '…'}</span>}
      subtitle={m && <span className="row"><Pill value={m.status} /><Pill value={m.auth_status} label={`auth ${m.auth_status}`} /><Pill value={m.sending_status} label={`sending ${m.sending_status.replace('_', ' ')}`} /></span>}
      actions={m && can(me, 'operator') && <button className="btn sm primary" disabled={busy} onClick={test}>{busy ? <span className="spinner" /> : <Icon.zap />}Test SMTP</button>}>
      {m && <>
        <div className="tabs">
          {(['overview', 'tests', 'jobs', ...(can(me, 'operator') ? ['edit'] : [])] as const).map((t) => <button key={t} className={tab === t ? 'on' : ''} onClick={() => { setTab(t as any); if (t === 'edit') setEdit({ dailyLimit: m.daily_limit, smtpHost: m.smtp_host, smtpPort: m.smtp_port, smtpSecurity: m.smtp_security, smtpUsername: m.smtp_username, firstName: m.first_name, lastName: m.last_name }); }}>{t[0].toUpperCase() + t.slice(1)}</button>)}
        </div>
        {tab === 'overview' && <div className="stack">
          {m.last_error && <Notice tone="bad">{m.last_error}</Notice>}
          <dl className="kv">
            <dt>Domain</dt><dd>{m.domain_name}</dd>
            <dt>Provider</dt><dd>{m.provider_name} <span className="tag">{m.provider_kind}</span></dd>
            <dt>Provider mailbox ID</dt><dd className="mono">{m.external_id ?? '—'}</dd>
            <dt>SMTP</dt><dd className="mono">{m.smtp_host}:{m.smtp_port} · {m.smtp_security}</dd>
            <dt>SMTP username</dt><dd className="mono">{m.smtp_username}</dd>
            <dt>Credential</dt><dd>{m.has_credential ? <span className="row"><Icon.key size={14} />Stored encrypted (write-only)</span> : <span style={{ color: 'var(--bad)' }}>missing</span>}</dd>
            <dt>IMAP</dt><dd className="mono">{m.imap_host ? `${m.imap_host}:${m.imap_port}` : '—'}</dd>
            <dt>Daily limit / used today</dt><dd>{m.daily_limit} / {m.sent_today}</dd>
            <dt>Last successful test</dt><dd>{fmtDate(m.last_success_test_at)}</dd>
            <dt>Created</dt><dd>{fmtDate(m.created_at)}</dd>
            {m.paused_reason && <><dt>Paused reason</dt><dd>{m.paused_reason}</dd></>}
          </dl>
          <div className="row wrap">
            {can(me, 'operator') && <button className="btn sm" onClick={() => run(() => api(`/api/mailboxes/${id}/retry`, { method: 'POST' }), 'Re-verification queued').then(after)}><Icon.refresh />Retry / re-verify</button>}
            {can(me, 'operator') && m.status !== 'paused' && m.status !== 'disabled' && <button className="btn sm" onClick={() => run(() => api('/api/mailboxes/bulk', { method: 'POST', body: { ids: [id], action: 'pause', reason: 'Paused from detail view' } }), 'Paused').then(after)}><Icon.pause />Pause</button>}
            {can(me, 'operator') && (m.status === 'paused' || m.status === 'disabled') && <button className="btn sm" onClick={() => run(() => api('/api/mailboxes/bulk', { method: 'POST', body: { ids: [id], action: 'resume' } }), 'Resumed').then(after)}><Icon.play />Resume</button>}
            {can(me, 'admin') && m.status !== 'disabled' && <button className="btn sm danger" onClick={() => confirm('Disable this mailbox? Nothing is deleted at the provider.') && run(() => api('/api/mailboxes/bulk', { method: 'POST', body: { ids: [id], action: 'disable' } }), 'Disabled').then(after)}>Disable</button>}
          </div>
          {can(me, 'admin') && <>
            <div className="section-title">Rotate credential</div>
            <div className="row"><input className="input" type="password" autoComplete="new-password" placeholder="New SMTP password" value={pw} onChange={(e) => setPw(e.target.value)} style={{ flex: 1 }} />
              <button className="btn sm" disabled={!pw || busy} onClick={() => run(() => api(`/api/mailboxes/${id}/password`, { method: 'PUT', body: { password: pw } }), 'Credential replaced. Run a test.').then(() => { setPw(''); after(); })}>Replace</button></div>
            <div className="muted small">Change the password at the provider first, then store it here. The old ciphertext is overwritten.</div>
            <div className="section-title">Safe test email</div>
            {recipients.data?.length ? <div className="row">
              <select className="select" value={rcpt} onChange={(e) => setRcpt(e.target.value)} style={{ flex: 1 }}><option value="">Authorized test recipient…</option>{recipients.data.map((r) => <option key={r}>{r}</option>)}</select>
              <button className="btn sm" disabled={!rcpt || busy} onClick={() => run(() => api(`/api/mailboxes/${id}/test-send`, { method: 'POST', body: { recipient: rcpt } }), (r: any) => r.messageAccepted ? 'Message accepted by SMTP server (not proof of delivery or inbox placement)' : `Not accepted: ${r.error}`).then(after)}>Send test</button>
            </div> : <Notice>No authorized test recipients. Set AUTHORIZED_TEST_RECIPIENTS on the server to enable safe test sends.</Notice>}
          </>}
        </div>}
        {tab === 'tests' && (m.tests.length ? <div className="stack" style={{ gap: 8 }}>
          <Notice tone="plain">Each test records connect, TLS and authentication separately. Acceptance means the SMTP server took the message; it is not delivery or inbox placement.</Notice>
          {m.tests.map((t: any) => (
            <div key={t.id} className="dns-rec">
              <div className="row wrap"><span className="tag">{t.kind}</span><Pill value={t.connected ? 'ok' : 'failed'} label={t.connected ? 'connected' : 'no connect'} /><Pill value={t.tls} label={`TLS ${t.tls.replace('_', ' ')}`} /><Pill value={t.auth} label={`auth ${t.auth.replace('_', ' ')}`} />
                {t.message_accepted !== null && <Pill value={t.message_accepted ? 'ok' : 'failed'} label={t.message_accepted ? 'accepted' : 'not accepted'} />}
                <span className="spacer" /><span className="muted small">{t.duration_ms} ms · {fmtAgo(t.created_at)}</span></div>
              {t.tls_detail && <div className="muted small" style={{ marginTop: 6 }}>{t.tls_detail}</div>}
              {t.error && <div className="small" style={{ color: 'var(--bad)', marginTop: 6 }}>{t.stage_failed}: {t.error}</div>}
              {t.smtp_response && <code className="code" style={{ marginTop: 6 }}>{t.smtp_response.split('\n').slice(-1)[0]}</code>}
            </div>
          ))}
        </div> : <Empty title="No tests yet" />)}
        {tab === 'jobs' && (m.jobs.length ? <div className="stack" style={{ gap: 8 }}>{m.jobs.map((j: any) => (
          <div key={j.id} className="dns-rec">
            <div className="row"><span className="tag">{j.mode}</span><Pill value={j.status} /><span className="muted small">step {j.step} · attempts {j.attempts}</span><span className="spacer" /><span className="muted small">{fmtAgo(j.created_at)}</span></div>
            {j.last_error && <div className="small" style={{ color: 'var(--bad)', marginTop: 6 }}>{j.last_error}</div>}
            <ol className="small" style={{ margin: '8px 0 0', paddingLeft: 18 }}>{j.steps_log.map((s: any, i: number) => <li key={i} style={{ color: s.ok ? undefined : 'var(--bad)' }}><b>{s.step}</b>{s.detail ? `: ${s.detail}` : ''}</li>)}</ol>
          </div>))}</div> : <Empty title="No provisioning jobs" />)}
        {tab === 'edit' && edit && <div className="stack">
          <div className="grid g-2">
            <Field label="Daily sending limit"><input className="input" type="number" value={edit.dailyLimit} onChange={(e) => setEdit({ ...edit, dailyLimit: Number(e.target.value) })} /></Field>
            <Field label="SMTP username"><input className="input" value={edit.smtpUsername ?? ''} onChange={(e) => setEdit({ ...edit, smtpUsername: e.target.value })} /></Field>
            <Field label="SMTP host"><input className="input" value={edit.smtpHost ?? ''} onChange={(e) => setEdit({ ...edit, smtpHost: e.target.value })} /></Field>
            <div className="grid g-2">
              <Field label="Port"><input className="input" type="number" value={edit.smtpPort ?? ''} onChange={(e) => setEdit({ ...edit, smtpPort: Number(e.target.value) })} /></Field>
              <Field label="Encryption"><select className="select" value={edit.smtpSecurity ?? ''} onChange={(e) => setEdit({ ...edit, smtpSecurity: e.target.value })}><option value="starttls">STARTTLS</option><option value="ssl">SSL/TLS</option></select></Field>
            </div>
            <Field label="First name"><input className="input" value={edit.firstName ?? ''} onChange={(e) => setEdit({ ...edit, firstName: e.target.value })} /></Field>
            <Field label="Last name"><input className="input" value={edit.lastName ?? ''} onChange={(e) => setEdit({ ...edit, lastName: e.target.value })} /></Field>
          </div>
          <Notice>Changing SMTP settings resets the auth status to unknown until the next test.</Notice>
          <div className="row"><button className="btn primary sm" disabled={busy} onClick={() => run(() => api(`/api/mailboxes/${id}`, { method: 'PATCH', body: edit }), 'Saved').then((r) => { if (r) { setTab('overview'); after(); } })}>Save</button></div>
        </div>}
      </>}
    </Drawer>
  );
}

const CONFIRM = 'INCLUDE PASSWORDS';

/**
 * Owner-only download of a ready-to-import Instantly/Smartlead file WITH passwords, like the files Maildoso provides.
 * The server re-checks the role and the typed phrase, sends it with no-store, and logs who exported how many (never the values).
 */
function PasswordExport({ format, scope, scopeLabel, onClose }: { format: 'instantly' | 'smartlead'; scope: Record<string, unknown>; scopeLabel: string; onClose: () => void }) {
  const [typed, setTyped] = useState('');
  const { run, busy } = useAction();
  const tool = format === 'instantly' ? 'Instantly' : 'Smartlead';
  const download = () => run(() => api<string>(`/api/mailboxes/export/${format}.csv`, { method: 'POST', body: { confirm: typed, ...scope } }), `${tool} file downloaded. Delete it once imported.`)
    .then((csv) => {
      if (typeof csv !== 'string') return;
      const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv' }));
      const a = document.createElement('a');
      a.href = url; a.download = `mailboxes-${format}-with-passwords-${new Date().toISOString().slice(0, 10)}.csv`;
      document.body.appendChild(a); a.click(); a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 1000);
      onClose();
    });
  return (
    <Modal open onClose={onClose} title={`${tool} file with passwords`}
      footer={<><button className="btn" onClick={onClose}>Cancel</button><button className="btn danger" disabled={busy || typed !== CONFIRM} onClick={download}><Icon.download />Download</button></>}>
      <Notice tone="warn">This file holds the <b>login password of {scopeLabel}</b> in plain text, the same as the files Maildoso provides. Anyone with the file can send as these mailboxes.</Notice>
      <ul className="small" style={{ margin: 0, paddingLeft: 18, lineHeight: 1.7 }}>
        <li>Import it into {tool} straight away, then delete it. Don't email it or put it in a shared drive.</li>
        <li>The export is recorded in the Activity log (who, when, how many); the passwords are not.</li>
        <li>Prefer <b>Send to tool</b>: it hands the passwords to {tool} through its API without any file.</li>
        <li>Tool warm-up is set to off, as in our API push.</li>
      </ul>
      <Field label={`Type ${CONFIRM} to continue`}><input className="input mono" value={typed} onChange={(e) => setTyped(e.target.value)} autoComplete="off" placeholder={CONFIRM} /></Field>
    </Modal>
  );
}

const FIELD_LABEL: Record<string, string> = { fullName: 'Full name', imapPassword: 'IMAP password (must match)', email: 'Email', smtpPassword: 'Password', smtpHost: 'SMTP host', smtpPort: 'SMTP port', smtpSecurity: 'Encryption',
  smtpUsername: 'SMTP username', imapHost: 'IMAP host', imapPort: 'IMAP port', firstName: 'First name', lastName: 'Last name', dailyLimit: 'Daily limit', externalId: 'External id' };

/** How the uploaded headers were understood, so a wrong export (e.g. no password column) is caught before importing. */
function ColumnMap({ c, dryRun }: { c: { layout?: string | null; mapped: Record<string, string>; ignored: string[]; missingRequired: string[] }; dryRun: boolean }) {
  return (
    <div className="stack" style={{ gap: 8 }}>
      {c.layout && <Notice tone="info">Recognised a <b>{c.layout === 'instantly' ? 'Instantly' : 'Smartlead'}</b> file (such as the ones Maildoso provides). Its daily-limit and warm-up columns are the tool's own settings, so they're ignored: the provider's daily limit and the warm-up ramp apply here.</Notice>}
      {dryRun && <Notice tone="plain"><b>Preview only.</b> Every row was validated against the inventory (duplicates, domains, capacity), then rolled back. Nothing was saved and no password was stored.</Notice>}
      {c.missingRequired.length > 0 && <Notice tone="bad">Missing column{c.missingRequired.length > 1 ? 's' : ''}: <b>{c.missingRequired.map((f) => FIELD_LABEL[f] ?? f).join(', ')}</b>. Without passwords the mailboxes cannot be verified or used for sending.</Notice>}
      <div className="row wrap" style={{ gap: 6 }}>
        {Object.entries(c.mapped).map(([f, h]) => <span key={f} className="tag" title={`CSV column "${h}"`}>{FIELD_LABEL[f] ?? f}{" ← "}<span className="mono">{h}</span></span>)}
        {c.ignored.map((h) => <span key={h} className="tag" style={{ opacity: 0.55 }} title="Not used">ignored:{" "}<span className="mono">{h}</span></span>)}
      </div>
    </div>
  );
}
