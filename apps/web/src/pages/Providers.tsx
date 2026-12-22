import { useEffect, useRef, useState } from 'react';
import { api } from '../api';
import { usePageEnter } from '../anim';
import { can, useMe } from '../App';
import { Empty, Field, fmtAgo, Icon, Modal, Notice, Pill, Seg, useAction, useQuery, PageHero } from '../ui';

const blank = {
  name: '', kind: 'manual', baseUrl: '', allowCreate: false, usersTable: '', domainsTable: '', mailHostname: '', mxPort: '',
  smtpHost: '', smtpPort: '587', smtpSecurity: 'starttls', imapHost: '', imapPort: '993', connectTimeoutMs: '10000', authTimeoutMs: '10000',
  defaultDailyLimit: '30', domainDailyLimit: '', maxMailboxesPerDomain: '10', expectedMx: '', spfInclude: '', dkimSelectors: '',
};

export default function Providers() {
  const me = useMe();
  const ref = useRef<HTMLDivElement>(null);
  const list = useQuery<any[]>('/api/providers');
  const kinds = useQuery<any[]>('/api/provider-kinds');
  const cap = useQuery<any>('/api/capacity');
  const [form, setForm] = useState<any>(null);
  const [secretFor, setSecretFor] = useState<any>(null);
  const [secret, setSecret] = useState('');
  const [syncFor, setSyncFor] = useState<any>(null);
  const { run, busy } = useAction();
  usePageEnter(ref, [!!list.data]);

  const toForm = (p: any) => ({
    id: p.id, name: p.name, kind: p.kind, baseUrl: p.config?.baseUrl ?? '', allowCreate: !!p.config?.allowCreate, usersTable: p.config?.usersTable ?? '', domainsTable: p.config?.domainsTable ?? '',
    mailHostname: p.config?.mailHostname ?? '', mxPort: p.config?.mxPort != null ? String(p.config.mxPort) : '',
    smtpHost: p.smtp_host ?? '', smtpPort: String(p.smtp_port ?? ''), smtpSecurity: p.smtp_security ?? 'starttls', imapHost: p.imap_host ?? '', imapPort: String(p.imap_port ?? ''),
    connectTimeoutMs: String(p.connect_timeout_ms), authTimeoutMs: String(p.auth_timeout_ms), defaultDailyLimit: String(p.default_daily_limit), domainDailyLimit: p.domain_daily_limit != null ? String(p.domain_daily_limit) : '',
    maxMailboxesPerDomain: String(p.max_mailboxes_per_domain), expectedMx: (p.expected_mx ?? []).join(', '), spfInclude: p.spf_include ?? '', dkimSelectors: (p.dkim_selectors ?? []).join(', '),
  });
  const save = () => {
    const f = form;
    const num = (v: string) => (v === '' ? null : Number(v));
    const csv = (v: string) => v.split(/[\s,]+/).map((s: string) => s.trim()).filter(Boolean);
    const config = f.kind === 'maildoso' ? { baseUrl: f.baseUrl || null, allowCreate: f.allowCreate } : f.kind === 'dovecot_sql' ? { ...(f.usersTable && { usersTable: f.usersTable }), ...(f.domainsTable && { domainsTable: f.domainsTable }), ...(f.mailHostname && { mailHostname: f.mailHostname }), ...(f.mxPort && { mxPort: Number(f.mxPort) }) } : {};
    const body = {
      name: f.name, ...(f.id ? {} : { kind: f.kind }), config, smtpHost: f.smtpHost || null, smtpPort: num(f.smtpPort), smtpSecurity: f.smtpSecurity || null,
      imapHost: f.imapHost || null, imapPort: num(f.imapPort), connectTimeoutMs: num(f.connectTimeoutMs) ?? undefined, authTimeoutMs: num(f.authTimeoutMs) ?? undefined,
      defaultDailyLimit: num(f.defaultDailyLimit) ?? undefined, domainDailyLimit: num(f.domainDailyLimit), maxMailboxesPerDomain: num(f.maxMailboxesPerDomain) ?? undefined,
      expectedMx: csv(f.expectedMx), spfInclude: f.spfInclude || null, dkimSelectors: csv(f.dkimSelectors),
    };
    run(() => api(f.id ? `/api/providers/${f.id}` : '/api/providers', { method: f.id ? 'PATCH' : 'POST', body }), 'Provider saved').then((r) => { if (r) { setForm(null); list.reload(); } });
  };

  return (
    <div className="page stack" ref={ref} style={{ gap: 18 }}>
      <PageHero icon={<Icon.server size={20} />} title="Mail servers" text="The servers that host the mailboxes. Only the platform owner can see and change them." />
      <div className="row" data-stagger>
        <div className="muted small">Each provider is an adapter behind one interface. Business logic never calls a provider directly.</div>
        <span className="spacer" />
        {can(me, 'admin') && <button className="btn primary" onClick={() => setForm({ ...blank })}><Icon.plus />Add provider</button>}
      </div>
      {list.data?.length === 0 && <div className="card" data-stagger><Empty title="No providers configured">Start with a <b>Manual</b> provider for the existing Maildoso mailboxes, then add the Maildoso API once the base URL and token are confirmed.</Empty></div>}
      <div className="grid g-2">
        {list.data?.map((p) => {
          const c = cap.data?.providers.find((x: any) => x.id === p.id);
          return (
            <div className="card" key={p.id} data-stagger>
              <div className="card-h">
                <Icon.server /><h3>{p.name}</h3><span className="tag">{p.kind}</span>{!p.enabled && <Pill value="disabled" />}
                <span className="spacer" />
                {p.last_health_at && <Pill value={p.last_health_ok ? 'ok' : 'failed'} label={p.last_health_ok ? 'healthy' : 'unhealthy'} />}
              </div>
              <div className="card-b stack">
                <dl className="kv">
                  <dt>SMTP defaults</dt><dd className="mono">{p.smtp_host ? `${p.smtp_host}:${p.smtp_port} · ${p.smtp_security}` : '—'}</dd>
                  <dt>Limits</dt><dd>{p.default_daily_limit}/mailbox/day{p.domain_daily_limit ? ` · ${p.domain_daily_limit}/domain/day` : ''} · max {p.max_mailboxes_per_domain} mailboxes/domain</dd>
                  <dt>Timeouts</dt><dd>connect {p.connect_timeout_ms} ms · auth {p.auth_timeout_ms} ms</dd>
                  <dt>Expected DNS</dt><dd className="small">MX {p.expected_mx?.join(', ') || '—'} · SPF {p.spf_include ?? '—'} · DKIM {p.dkim_selectors?.join(', ') || '—'}</dd>
                  <dt>Inventory</dt><dd>{c ? `${c.domains} domains · ${c.mailboxes} mailboxes (${c.active} active) · ${c.daily_send_capacity}/day capacity` : `${p.domain_count} domains · ${p.mailbox_count} mailboxes`}</dd>
                  <dt>Secret</dt><dd>{p.kind === 'manual' ? 'not applicable' : p.has_secret ? <span className="row"><Icon.key size={14} />configured (write-only)</span> : <span style={{ color: 'var(--warn)' }}>not set</span>}</dd>
                  <dt>Capabilities</dt><dd className="row wrap">{Object.entries(p.capabilities).filter(([, v]) => v).map(([k]) => <span key={k} className="tag">{k}</span>)}</dd>
                </dl>
                {p.create_blocked_reason ? <Notice tone={p.kind === 'manual' ? 'plain' : 'warn'}><b>Provisioning:</b> {p.create_blocked_reason}</Notice> : <Notice tone="info">Provisioning through this provider is enabled.</Notice>}
                {p.last_health_message && <div className="muted small">Last health check {fmtAgo(p.last_health_at)}: {p.last_health_message}</div>}
                {p.kind === 'dovecot_sql' && <ServerCheck p={p} canRun={can(me, 'admin')} busy={busy} onRun={() => run(() => api(`/api/providers/${p.id}/server-check`, { method: 'POST' }),
                  (r: any) => r.ready ? 'Server check passed: no failing checks' : `Server check: ${r.checks.filter((c: any) => c.status === 'fail').length} failing check(s)`).then(list.reload)} />}
                <div className="row wrap">
                  {can(me, 'operator') && <button className="btn sm" disabled={busy} onClick={() => run(() => api(`/api/providers/${p.id}/health`, { method: 'POST' }), (r: any) => `${r.ok ? 'Healthy' : 'Unhealthy'}: ${r.message}`).then(list.reload)}><Icon.zap />Health check</button>}
                  {can(me, 'admin') && <button className="btn sm" onClick={() => setForm(toForm(p))}>Edit</button>}
                  {can(me, 'admin') && p.kind !== 'manual' && <button className="btn sm" onClick={() => { setSecret(''); setSecretFor(p); }}><Icon.key />{p.has_secret ? 'Rotate secret' : 'Set secret'}</button>}
                  {can(me, 'admin') && p.capabilities.listMailboxes && <button className="btn sm" disabled={busy || !p.has_secret} title={p.has_secret ? undefined : 'Set the API token first'} onClick={() => setSyncFor(p)}><Icon.download />Import inventory…</button>}
                </div>
              </div>
            </div>
          );
        })}
      </div>

      <Modal open={!!form} onClose={() => setForm(null)} wide title={form?.id ? `Edit ${form.name}` : 'Add provider'} footer={<><button className="btn" onClick={() => setForm(null)}>Cancel</button><button className="btn primary" disabled={busy || !form?.name} onClick={save}>Save</button></>}>
        {form && <>
          <div className="grid g-2">
            <Field label="Name"><input className="input" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="Maildoso (existing)" /></Field>
            <Field label="Adapter"><select className="select" value={form.kind} disabled={!!form.id} onChange={(e) => setForm({ ...form, kind: e.target.value })}>{kinds.data?.map((k) => <option key={k.kind} value={k.kind}>{k.label}</option>)}</select></Field>
          </div>
          <Notice tone="plain">{kinds.data?.find((k) => k.kind === form.kind)?.description}</Notice>
          {form.kind === 'maildoso' && <div className="grid g-2">
            <Field label="API base URL" hint={<>Maildoso's OpenAPI spec doesn't state it. <code>{MAILDOSO_API}</code> answers with Bearer auth. <b>Health check</b> confirms it once the token is set.{form.baseUrl !== MAILDOSO_API && <> <button type="button" className="link" onClick={() => setForm({ ...form, baseUrl: MAILDOSO_API })}>Use it</button></>}</>}><input className="input" value={form.baseUrl} onChange={(e) => setForm({ ...form, baseUrl: e.target.value })} placeholder={MAILDOSO_API} /></Field>
            <Field label="Mailbox creation" hint="Uses paid Maildoso plan quota. Off = lookup and sync only."><label className="check" style={{ height: 34 }}><input type="checkbox" checked={form.allowCreate} onChange={(e) => setForm({ ...form, allowCreate: e.target.checked })} />Allow creating mailboxes via API</label></Field>
          </div>}
          {form.kind === 'dovecot_sql' && <div className="grid g-2">
            <Field label="Users table" hint="Default mail_users"><input className="input" value={form.usersTable} onChange={(e) => setForm({ ...form, usersTable: e.target.value })} /></Field>
            <Field label="Domains table" hint="Default mail_domains"><input className="input" value={form.domainsTable} onChange={(e) => setForm({ ...form, domainsTable: e.target.value })} /></Field>
            <Field label="Server hostname" hint="FQDN in the SMTP banner and certificate; must match the IP's PTR"><input className="input" value={form.mailHostname} onChange={(e) => setForm({ ...form, mailHostname: e.target.value })} placeholder="mail1.example.com" /></Field>
            <Field label="Inbound MX port" hint="Default 25"><input className="input" type="number" value={form.mxPort} onChange={(e) => setForm({ ...form, mxPort: e.target.value })} placeholder="25" /></Field>
          </div>}
          <div className="section-title" style={{ margin: '4px 0 0' }}>SMTP / IMAP defaults</div>
          <div className="grid g-3">
            <Field label="SMTP host"><input className="input" value={form.smtpHost} onChange={(e) => setForm({ ...form, smtpHost: e.target.value })} /></Field>
            <Field label="SMTP port"><input className="input" type="number" value={form.smtpPort} onChange={(e) => setForm({ ...form, smtpPort: e.target.value })} /></Field>
            <Field label="Encryption"><select className="select" value={form.smtpSecurity} onChange={(e) => setForm({ ...form, smtpSecurity: e.target.value })}><option value="starttls">STARTTLS (587)</option><option value="ssl">SSL/TLS (465)</option></select></Field>
            <Field label="IMAP host"><input className="input" value={form.imapHost} onChange={(e) => setForm({ ...form, imapHost: e.target.value })} /></Field>
            <Field label="IMAP port"><input className="input" type="number" value={form.imapPort} onChange={(e) => setForm({ ...form, imapPort: e.target.value })} /></Field>
            <div className="grid g-2">
              <Field label="Connect ms"><input className="input" type="number" value={form.connectTimeoutMs} onChange={(e) => setForm({ ...form, connectTimeoutMs: e.target.value })} /></Field>
              <Field label="Auth ms"><input className="input" type="number" value={form.authTimeoutMs} onChange={(e) => setForm({ ...form, authTimeoutMs: e.target.value })} /></Field>
            </div>
          </div>
          <div className="section-title" style={{ margin: '4px 0 0' }}>Limits</div>
          <div className="grid g-3">
            <Field label="Daily limit per mailbox"><input className="input" type="number" value={form.defaultDailyLimit} onChange={(e) => setForm({ ...form, defaultDailyLimit: e.target.value })} /></Field>
            <Field label="Daily limit per domain" hint="Optional"><input className="input" type="number" value={form.domainDailyLimit} onChange={(e) => setForm({ ...form, domainDailyLimit: e.target.value })} /></Field>
            <Field label="Max mailboxes per domain"><input className="input" type="number" value={form.maxMailboxesPerDomain} onChange={(e) => setForm({ ...form, maxMailboxesPerDomain: e.target.value })} /></Field>
          </div>
          <div className="section-title" style={{ margin: '4px 0 0' }}>Expected DNS (drives checks and recommendations)</div>
          <div className="grid g-3">
            <Field label="MX hosts" hint="Comma separated"><input className="input" value={form.expectedMx} onChange={(e) => setForm({ ...form, expectedMx: e.target.value })} /></Field>
            <Field label="SPF include"><input className="input" value={form.spfInclude} onChange={(e) => setForm({ ...form, spfInclude: e.target.value })} placeholder="_spf.provider.net" /></Field>
            <Field label="DKIM selectors"><input className="input" value={form.dkimSelectors} onChange={(e) => setForm({ ...form, dkimSelectors: e.target.value })} /></Field>
          </div>
        </>}
      </Modal>

      <Modal open={!!secretFor} onClose={() => setSecretFor(null)} title={`${secretFor?.has_secret ? 'Rotate' : 'Set'} secret · ${secretFor?.name ?? ''}`}
        footer={<><button className="btn" onClick={() => setSecretFor(null)}>Cancel</button><button className="btn primary" disabled={busy || secret.length < 8} onClick={() => run(() => api(`/api/providers/${secretFor.id}/secret`, { method: 'PUT', body: { secret } }), 'Secret stored (encrypted)').then((r) => { if (r) { setSecret(''); setSecretFor(null); list.reload(); } })}>Store secret</button></>}>
        <Field label={secretFor?.kind === 'dovecot_sql' ? 'Mail-server database URL' : 'API token (Personal Access Token)'} hint="Write-only. Encrypted with AES-256-GCM and never returned by the API.">
          <input className="input" type="password" autoComplete="off" value={secret} onChange={(e) => setSecret(e.target.value)} placeholder={secretFor?.kind === 'dovecot_sql' ? 'postgres://provisioner:…@mail-db:5432/mailserver' : 'pat_…'} />
        </Field>
      </Modal>
      {syncFor && <SyncModal p={syncFor} onClose={() => setSyncFor(null)} onDone={() => { setSyncFor(null); list.reload(); cap.reload(); }} />}
    </div>
  );
}

/** Probed 2026-11-28: answers /v1/user/stats with 401 + `www-authenticate: Bearer`. Still confirmed only by a health check with a real token. */
const MAILDOSO_API = 'https://api.maildoso.com';

type SyncResult = {
  dryRun: boolean; remoteDomains: number; remoteMailboxes: number; domainsCreated: number; domainsExisting: number;
  mailboxesCreated: number; mailboxesExisting: number; mailboxesSkipped: number; namesFilled: number;
  mailboxes: Array<{ email: string; domain: string; remoteStatus: string | null; smtp: string | null; name: string | null; action: 'create' | 'existing' | 'skip'; reason: string | null }>;
  domains: Array<{ name: string; action: string; remoteStatus: string | null; mailboxes: number }>;
  verifyBatch: { id: string } | null;
};
const ACTION_PILL: Record<string, [string, string]> = { create: ['ok', 'import'], skip: ['warn', 'skip'], existing: ['unknown', 'existing'] };

/**
 * Preview → confirm import of a provider's existing inventory. The preview reads the provider and writes nothing;
 * the import is read-only at the provider and stores passwords encrypted. Passwords never reach the browser.
 */
function SyncModal({ p, onClose, onDone }: { p: any; onClose: () => void; onDone: () => void }) {
  const { run, busy } = useAction();
  const [includeNotActive, setIncludeNotActive] = useState(false);
  const [verify, setVerify] = useState(true);
  const [res, setRes] = useState<SyncResult | null>(null);
  const [tab, setTab] = useState('create');
  const preview = (inc = includeNotActive) => run(() => api<SyncResult>(`/api/providers/${p.id}/sync`, { method: 'POST', body: { dryRun: true, includeNotActive: inc } }))
    .then((r) => { if (r) { setRes(r); setTab(r.mailboxesCreated ? 'create' : r.mailboxesSkipped ? 'skip' : 'existing'); } });
  useEffect(() => { preview(); }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const apply = () => run(() => api<SyncResult>(`/api/providers/${p.id}/sync`, { method: 'POST', body: { dryRun: false, includeNotActive, verify } }),
    (r) => `Imported ${r.mailboxesCreated} mailboxes and ${r.domainsCreated} domains${r.verifyBatch ? '; verification queued' : ''}`)
    .then((r) => { if (r) onDone(); });
  const rows = res?.mailboxes.filter((m) => m.action === tab) ?? [];
  const reasons = res ? Object.entries(res.mailboxes.filter((m) => m.action === 'skip').reduce<Record<string, number>>((acc, m) => { acc[m.reason ?? ''] = (acc[m.reason ?? ''] ?? 0) + 1; return acc; }, {})) : [];
  return (
    <Modal open onClose={onClose} wide title={`Import inventory · ${p.name}`}
      footer={<><button className="btn" onClick={onClose}>Cancel</button>
        <button className="btn primary" disabled={busy || !res || res.mailboxesCreated + res.domainsCreated + (res.namesFilled ?? 0) === 0} onClick={apply}>
          <Icon.download />{res ? `Import ${res.mailboxesCreated} mailbox${res.mailboxesCreated === 1 ? '' : 'es'}` : 'Import'}</button></>}>
      <Notice tone="plain">Reads {p.name}'s domains and mailboxes. <b>Nothing is created or changed at the provider.</b> New mailboxes land as <i>pending</i> with their passwords encrypted in the vault, and become <i>active</i> only after the SMTP login test passes. Mailboxes already in the inventory are left as they are; only missing first and last names are filled in.</Notice>
      <div className="row wrap" style={{ gap: 18 }}>
        <label className="check"><input type="checkbox" checked={includeNotActive} disabled={busy} onChange={(e) => { setIncludeNotActive(e.target.checked); preview(e.target.checked); }} />Also import accounts that aren't active at the provider (setting up, failed, suspended)</label>
        <label className="check"><input type="checkbox" checked={verify} onChange={(e) => setVerify(e.target.checked)} />Test SMTP login after import</label>
      </div>
      {!res && <div className="muted small">{busy ? `Reading ${p.name}…` : 'Preview failed. Check the provider\'s health and try again.'}{!busy && <> <button className="link" onClick={() => preview()}>Retry</button></>}</div>}
      {res && <>
        <dl className="kv">
          <dt>At the provider</dt><dd>{res.remoteMailboxes} mailboxes on {res.remoteDomains} domains</dd>
          <dt>Will import</dt><dd><b>{res.mailboxesCreated}</b> mailboxes · <b>{res.domainsCreated}</b> new domains ({res.domainsExisting} already known)</dd>
          <dt>Skipped</dt><dd>{res.mailboxesSkipped ? reasons.map(([r, n]) => `${n} × ${r}`).join(' · ') : 'none'}</dd>
          <dt>Already here</dt><dd>{res.mailboxesExisting} mailboxes, left unchanged</dd>
        </dl>
        <Seg value={tab} onChange={setTab} options={[
          { id: 'create', label: `Import (${res.mailboxesCreated})` },
          { id: 'skip', label: `Skipped (${res.mailboxesSkipped})` },
          { id: 'existing', label: `Existing (${res.mailboxesExisting})` },
        ]} />
        {rows.length === 0 ? <div className="muted small">Nothing in this group.</div> : <div className="table-wrap" style={{ maxHeight: 320, overflow: 'auto' }}><table className="t"><thead><tr><th>Mailbox</th><th>Name</th><th>Provider status</th><th>SMTP</th><th>Result</th></tr></thead><tbody>
          {rows.slice(0, 500).map((m) => (
            <tr key={m.email}><td className="mono">{m.email}</td><td>{m.name ?? <span className="muted">—</span>}</td><td>{m.remoteStatus ?? '—'}</td><td className="mono small">{m.smtp ?? '—'}</td>
              <td><Pill value={ACTION_PILL[m.action][0]} label={ACTION_PILL[m.action][1]} />{m.reason && <div className="muted small">{m.reason}</div>}</td></tr>
          ))}
        </tbody></table>{rows.length > 500 && <div className="muted small" style={{ padding: 8 }}>Showing the first 500 of {rows.length}.</div>}</div>}
        {tab === 'create' && rows.some((m) => !m.name) && <Notice tone="warn">{rows.filter((m) => !m.name).length} mailbox(es) have no name at the provider. Add names before sending them to Instantly or Smartlead.</Notice>}
      </>}
    </Modal>
  );
}

const CHECK_LABEL: Record<string, string> = { pass: 'pass', warn: 'warning', fail: 'fail', skip: 'skipped' };

/** Deployment check for our own mail server: open relay, TLS, AUTH, PTR. Read-only; never sends a message. */
function ServerCheck({ p, canRun, busy, onRun }: { p: any; canRun: boolean; busy: boolean; onRun: () => void }) {
  const r = p.server_check;
  return (
    <div className="stack" style={{ gap: 8 }}>
      <div className="section-title" style={{ margin: 0 }}>Mail server check</div>
      <div className="row wrap">
        {r && <Pill value={r.ready ? 'ok' : 'failed'} label={r.ready ? 'ready' : 'not ready'} />}
        {r && <span className="muted small">{fmtAgo(p.server_checked_at)}{r.ip ? ` · IP ${r.ip}` : ' · no sending IP linked'}</span>}
        <span className="spacer" />
        {canRun && <button className="btn sm nowrap" disabled={busy || !p.smtp_host} onClick={onRun}><Icon.shield />{r ? 'Re-run check' : 'Run check'}</button>}
      </div>
      {!r && <div className="muted small">Checks the banner, STARTTLS and certificate, that the server is <b>not an open relay</b>, that AUTH needs TLS, that unauthenticated submission is refused, IMAP TLS, and reverse DNS of the linked sending IP. It never sends a message.</div>}
      {r && <div className="table-wrap"><table className="t"><tbody>{r.checks.map((c: any) => (
        <tr key={c.id}><td style={{ width: 92 }}><Pill value={c.status === 'skip' ? 'not_attempted' : c.status} label={CHECK_LABEL[c.status]} /></td>
          <td><div style={{ fontWeight: 600 }}>{c.label}</div><div className="muted small">{c.detail}</div></td></tr>
      ))}</tbody></table></div>}
    </div>
  );
}
