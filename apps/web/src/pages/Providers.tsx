import { useRef, useState } from 'react';
import { api } from '../api';
import { usePageEnter } from '../anim';
import { can, useMe } from '../App';
import { Empty, Field, fmtAgo, Icon, Modal, Notice, Pill, useAction, useQuery } from '../ui';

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
                  {can(me, 'admin') && p.capabilities.listMailboxes && <button className="btn sm" disabled={busy || !p.has_secret} onClick={() => confirm(`Import ${p.name}'s existing domains and mailboxes into the inventory? This is read-only at the provider.`) && run(() => api(`/api/providers/${p.id}/sync`, { method: 'POST', body: { verify: true } }), (r: any) => `Synced: ${r.domainsCreated} domains, ${r.mailboxesCreated} mailboxes added (${r.mailboxesExisting} existing, ${r.mailboxesSkipped} skipped)`).then(list.reload)}><Icon.download />Sync inventory</button>}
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
            <Field label="API base URL" hint="Not stated in Maildoso's OpenAPI spec. Confirm it with Maildoso before use."><input className="input" value={form.baseUrl} onChange={(e) => setForm({ ...form, baseUrl: e.target.value })} placeholder="https://…" /></Field>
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
    </div>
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
